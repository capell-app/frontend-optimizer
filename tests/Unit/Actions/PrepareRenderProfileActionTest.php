<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\PersistRenderProfileAction;
use Capell\FrontendOptimizer\Actions\PrepareRenderProfileAction;
use Capell\FrontendOptimizer\Actions\ResolveRenderProfileAction;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Capell\FrontendOptimizer\Support\RenderProfileAssetRenderer;
use Capell\FrontendOptimizer\Tests\Fixtures\PreparesFailedJobsTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(PreparesFailedJobsTable::class);

function frontendOptimizerManifestPath(FrontendRenderProfile $profile): string
{
    $manifest = $profile->manifest;
    $path = is_array($manifest) ? ($manifest['path'] ?? null) : null;

    throw_unless(is_string($path) && $path !== '', RuntimeException::class, 'Expected frontend optimizer profile manifest path.');

    return $path;
}

it('prepares a render profile and dispatches critical css generation when missing', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    config()->set('capell-frontend-optimizer.release.identity', 'test-release');

    $profile = PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()
                ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        url: 'https://example.test/landing',
        label: 'Landing',
    );

    Storage::disk('local')->assertExists(frontendOptimizerManifestPath($profile));
    Bus::assertDispatched(
        GenerateCriticalCssJob::class,
        fn (GenerateCriticalCssJob $job): bool => $job->renderProfileId === $profile->id
            && $job->releaseIdentity === 'test-release'
            && $job->renderProfileHash === $profile->hash
            && $job->criticalCssArtifactHash === $profile->criticalCssArtifact?->hash
            && ! str_contains(serialize($job), 'https://example.test/landing'),
    );
    expect($profile->status)->toBe(OptimizationStatus::Queued->value);
    expect($profile->criticalCssArtifact?->generation_attempts)->toBe(1);
});

it('prepares a render profile when the application uses immutable dates', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    Date::use(CarbonImmutable::class);

    try {
        $profile = PrepareRenderProfileAction::run(
            scope: OptimizationScope::Layout,
            context: ['layout' => 'landing'],
            assetSets: [
                FrontendAssetSet::make()
                    ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
            ],
            url: 'https://example.test/landing',
        );

        expect($profile->status)->toBe(OptimizationStatus::Queued->value);
        Bus::assertDispatched(GenerateCriticalCssJob::class);
    } finally {
        Date::useDefault();
    }
});

it('does not dispatch duplicate critical css jobs while a profile is already queued', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $arguments = [
        'scope' => OptimizationScope::Layout,
        'context' => ['layout' => 'landing'],
        'assetSets' => [
            FrontendAssetSet::make()
                ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        'url' => 'https://example.test/landing',
        'label' => 'Landing',
    ];

    $profile = PrepareRenderProfileAction::run(...$arguments);
    $manifestPath = frontendOptimizerManifestPath($profile);
    Storage::disk('local')->delete($manifestPath);

    PrepareRenderProfileAction::run(...$arguments);

    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
    Storage::disk('local')->assertMissing($manifestPath);
});

it('does not update selection recency inside the refresh window when the current profile is prepared again', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    $arguments = [
        'scope' => OptimizationScope::Layout,
        'context' => ['layout' => 'landing'],
        'assetSets' => [
            FrontendAssetSet::make()
                ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        'url' => 'https://example.test/landing',
    ];
    $profile = PrepareRenderProfileAction::run(...$arguments);
    $selectedAt = now()->subMinutes(2);
    $profile->forceFill(['last_selected_at' => $selectedAt])->saveQuietly();
    $persistedSelectedAt = $profile->refresh()->last_selected_at;

    PrepareRenderProfileAction::run(...$arguments);

    expect($profile->refresh()->last_selected_at?->getTimestamp())
        ->toBe($persistedSelectedAt?->getTimestamp());
});

it('releases a generation claim when queue dispatch fails', function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'database');
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Queue unavailable.'));

    expect(fn (): FrontendRenderProfile => PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()
                ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        url: 'https://example.test/landing',
    ))->toThrow(RuntimeException::class, 'Queue unavailable.');

    expect(FrontendCriticalCssArtifact::query()->sole()->status)->toBe(OptimizationStatus::Failed->value)
        ->and(FrontendCriticalCssArtifact::query()->sole()->generation_attempts)->toBe(1)
        ->and(FrontendCriticalCssArtifact::query()->sole()->next_generation_attempt_at)->not->toBeNull()
        ->and(FrontendRenderProfile::query()->sole()->status)->toBe(OptimizationStatus::Failed->value);
});

it('reclaims an abandoned queued generation claim', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    config()->set('capell-frontend-optimizer.generation_claim_timeout_seconds', 60);

    $arguments = [
        'scope' => OptimizationScope::Layout,
        'context' => ['layout' => 'landing'],
        'assetSets' => [
            FrontendAssetSet::make()
                ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        'url' => 'https://example.test/landing',
    ];
    $profile = PrepareRenderProfileAction::run(...$arguments);
    $artifact = $profile->criticalCssArtifact;
    throw_unless($artifact instanceof FrontendCriticalCssArtifact, RuntimeException::class);
    $artifact->forceFill(['updated_at' => now()->subMinutes(2)])->saveQuietly();

    PrepareRenderProfileAction::run(...$arguments);

    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 2);
});

it('does not dispatch generation from public rendering when the queue is synchronous', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'sync');

    $profile = PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()
                ->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        url: 'https://example.test/landing',
        label: 'Landing',
    );

    expect($profile->manifest)->toBeNull();
    Storage::disk('local')->assertMissing('capell/frontend-optimizer/manifests/' . $profile->hash . '.json');
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('keeps blocking stylesheets without claiming generation on unsafe queue drivers', function (mixed $driver): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'critical-css-local');
    config()->set('queue.connections.critical-css-local', [
        'driver' => $driver,
        'connections' => ['database', 'deferred'],
    ]);

    $profile = PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
        url: 'https://example.test/landing',
    );

    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
    expect($profile->status)->toBe(OptimizationStatus::Pending->value)
        ->and($profile->criticalCssArtifact?->refresh()->generation_attempts)->toBe(0)
        ->and($profile->manifest)->toBeNull()
        ->and(resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml())
        ->toContain('<link rel="stylesheet" href="/build/hero.css">')
        ->not->toContain('data-critical-css')
        ->not->toContain($profile->hash);
})->with(['sync', 'deferred', 'background', 'failover', 'custom', null]);

it('dispatches generation through each durable driver regardless of the connection name', function (string $driver): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'critical-css-worker');
    config()->set('queue.connections.critical-css-worker.driver', $driver);

    $profile = PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
        url: 'https://example.test/landing',
    );

    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
    expect($profile->status)->toBe(OptimizationStatus::Queued->value)
        ->and($profile->criticalCssArtifact?->generation_attempts)->toBe(1);
})->with(['database', 'redis', 'sqs', 'beanstalkd']);

it('does not dispatch generation when the optimizer is disabled', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend-optimizer.enabled', false);

    PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
        url: 'https://example.test/landing',
    );

    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('does not dispatch generation when the page type disables critical css', function (): void {
    Storage::fake('local');
    Bus::fake();

    PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: [
            'layout' => 'landing',
            'page_type_meta' => [
                'frontend_optimizer' => ['disable_critical_css' => true],
            ],
        ],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
        url: 'https://example.test/landing',
    );

    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('dispatches generation again when the stored critical css file is missing', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
    );
    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/missing.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    PrepareRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
        url: 'https://example.test/landing',
    );

    Bus::assertDispatched(GenerateCriticalCssJob::class);
});

it('shares one critical css artifact between the pages of a layout only when styles are grouped per layout', function (OptimizationScope $scope, bool $shared): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    [$first, $second] = array_map(static fn (string $url): FrontendRenderProfile => PrepareRenderProfileAction::run(
        scope: $scope,
        context: ['layout' => ['id' => 7, 'key' => 'article']],
        assetSets: [
            FrontendAssetSet::make()->css('site', '/build/site.css', AssetLoadingStrategy::Critical, criticalEligible: true),
        ],
        url: $url,
    ), ['https://example.test/first-article', 'https://example.test/second-article']);

    expect($first->critical_css_artifact_id === $second->critical_css_artifact_id)->toBe($shared);
})->with([
    'per layout' => [OptimizationScope::Layout, true],
    'per page address' => [OptimizationScope::PageUrl, false],
]);

it('shares a site critical css artifact across render profiles with different javascript assets', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $commonArguments = [
        'scope' => OptimizationScope::Site,
        'context' => ['site' => ['id' => 42, 'updated_at' => '2026-07-13T18:00:00Z']],
        'url' => 'https://example.test/',
        'criticalCssUrls' => ['https://example.test/', 'https://example.test/pricing'],
    ];

    $firstProfile = PrepareRenderProfileAction::run(
        ...$commonArguments,
        assetSets: [
            FrontendAssetSet::make()
                ->css('site', '/build/site.css', AssetLoadingStrategy::Critical, criticalEligible: true)
                ->js('homepage', '/build/homepage.js'),
        ],
    );
    $secondProfile = PrepareRenderProfileAction::run(
        ...$commonArguments,
        assetSets: [
            FrontendAssetSet::make()
                ->css('site', '/build/site.css', AssetLoadingStrategy::Critical, criticalEligible: true)
                ->js('pricing', '/build/pricing.js'),
        ],
    );

    expect($firstProfile->hash)->not->toBe($secondProfile->hash)
        ->and($firstProfile->critical_css_artifact_id)->toBe($secondProfile->critical_css_artifact_id)
        ->and(FrontendCriticalCssArtifact::query()->count())->toBe(1)
        ->and(FrontendRenderProfile::query()->count())->toBe(2);

    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('backs off failed artifacts and stops automatic retries after the configured maximum', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    config()->set('capell-frontend-optimizer.generation_retry.max_attempts', 2);

    $arguments = [
        'scope' => OptimizationScope::PageUrl,
        'context' => ['page' => ['id' => 10]],
        'assetSets' => [FrontendAssetSet::make()->css('theme', '/build/theme.css', AssetLoadingStrategy::Critical, criticalEligible: true)],
        'url' => 'https://example.test/backoff',
    ];

    $profile = PrepareRenderProfileAction::run(...$arguments);
    $artifact = $profile->criticalCssArtifact;
    throw_unless($artifact instanceof FrontendCriticalCssArtifact, RuntimeException::class);
    $artifact->forceFill([
        'status' => OptimizationStatus::Failed->value,
        'next_generation_attempt_at' => now()->addHour(),
    ])->save();

    PrepareRenderProfileAction::run(...$arguments);
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);

    $artifact->forceFill([
        'generation_attempts' => 2,
        'next_generation_attempt_at' => now()->subMinute(),
        'status' => OptimizationStatus::Failed->value,
    ])->save();
    PrepareRenderProfileAction::run(...$arguments);

    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('keys artifacts from content inputs so timestamp churn is stable and a theme asset change is isolated', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $prepare = static fn (string $theme, string $asset, string $updatedAt): FrontendRenderProfile => PrepareRenderProfileAction::run(
        scope: OptimizationScope::PageUrl,
        context: [
            'theme' => ['key' => $theme, 'updated_at' => $updatedAt],
            'frontend_resource_plan' => hash('sha256', $asset),
        ],
        assetSets: [FrontendAssetSet::make()->css($theme, $asset, AssetLoadingStrategy::Critical, criticalEligible: true)],
        url: 'https://example.test/' . $theme,
    );

    $themeA = $prepare('theme-a', '/build/theme-a.111.css', '2026-07-22T10:00:00Z');
    $themeB = $prepare('theme-b', '/build/theme-b.111.css', '2026-07-22T10:00:00Z');
    $themeAAfterTimestampChurn = $prepare('theme-a', '/build/theme-a.111.css', '2026-07-22T11:00:00Z');
    $themeAAfterAssetChange = $prepare('theme-a', '/build/theme-a.222.css', '2026-07-22T11:00:00Z');
    $themeBAfterThemeAChange = $prepare('theme-b', '/build/theme-b.111.css', '2026-07-22T11:00:00Z');

    expect($themeAAfterTimestampChurn->critical_css_artifact_id)->toBe($themeA->critical_css_artifact_id)
        ->and($themeAAfterAssetChange->critical_css_artifact_id)->not->toBe($themeA->critical_css_artifact_id)
        ->and($themeBAfterThemeAChange->critical_css_artifact_id)->toBe($themeB->critical_css_artifact_id)
        ->and(FrontendCriticalCssArtifact::query()->count())->toBe(3);
});

it('retains a stale sibling failed job until the fresh artifact is delivered', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $prepareForUrl = static fn (string $asset): FrontendRenderProfile => PrepareRenderProfileAction::run(
        scope: OptimizationScope::PageUrl,
        context: ['page' => ['id' => 99]],
        assetSets: [FrontendAssetSet::make()->css('theme', $asset, AssetLoadingStrategy::Critical, criticalEligible: true)],
        url: 'https://example.test/superseded',
    );

    $firstProfile = $prepareForUrl('/build/theme.111.css');
    $staleArtifact = $firstProfile->criticalCssArtifact;
    throw_unless($staleArtifact instanceof FrontendCriticalCssArtifact, RuntimeException::class);

    $staleUuid = (string) Str::uuid();
    DB::table('failed_jobs')->insert([
        'connection' => 'database',
        'exception' => 'unreachable',
        'failed_at' => now(),
        'payload' => json_encode([
            'data' => [
                'command' => serialize(new GenerateCriticalCssJob($staleArtifact->id, $firstProfile->id)),
            ],
            'displayName' => GenerateCriticalCssJob::class,
        ], JSON_THROW_ON_ERROR),
        'queue' => 'default',
        'uuid' => $staleUuid,
    ]);

    // Content changed for the same URL, so this creates a fresh sibling
    // artifact rather than reusing the stale one.
    $secondProfile = $prepareForUrl('/build/theme.222.css');

    expect($secondProfile->critical_css_artifact_id)->not->toBe($staleArtifact->id)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeTrue();
});

it('does not update an unchanged render profile on each render', function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'sync');
    $arguments = [
        'scope' => OptimizationScope::Layout,
        'context' => ['layout' => 'stable'],
        'assetSets' => [FrontendAssetSet::make()->css('site', '/build/site.css', AssetLoadingStrategy::Critical)],
        'url' => 'https://example.test/stable',
    ];

    $profile = PrepareRenderProfileAction::run(...$arguments);
    $updatedAt = $profile->getAttribute('updated_at');
    $this->travel(1)->second();
    $writeQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$writeQueries): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'frontend_render_profiles') && (str_starts_with($sql, 'insert ') || str_starts_with($sql, 'update '))) {
            $writeQueries[] = $query->sql;
        }
    });

    $sameProfile = PrepareRenderProfileAction::run(...$arguments);

    expect($sameProfile->getKey())->toBe($profile->getKey())
        ->and($sameProfile->getAttribute('updated_at'))->toEqual($updatedAt)
        ->and($writeQueries)->toBe([]);
});

it('reuses generated critical css without scanning site coverage or failed jobs during rendering', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    $arguments = [
        'scope' => OptimizationScope::PageUrl,
        'context' => ['page' => ['id' => 99]],
        'assetSets' => [FrontendAssetSet::make()->css('site', '/build/site.css', AssetLoadingStrategy::Critical, criticalEligible: true)],
        'url' => 'https://example.test/generated',
    ];
    $profile = PrepareRenderProfileAction::run(...$arguments);
    $artifact = $profile->criticalCssArtifact;
    throw_unless($artifact instanceof FrontendCriticalCssArtifact, RuntimeException::class);

    $path = 'frontend-optimizer/critical-css/generated.css';
    $css = 'body{color:#111}' . str_repeat('/* validated capture */', 16);
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/site.css'],
        'activated_stylesheet_paths' => ['/build/site.css'],
        'readable_stylesheet_paths' => ['/build/site.css'],
        'stylesheet_rule_count' => 30,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
    $artifact->forceFill([
        'critical_css_path' => $path,
        'generated_at' => now(),
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    $maintenanceQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$maintenanceQueries): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'failed_jobs')
            || str_contains($sql, 'page_urls')
            || str_contains($sql, 'site_domains')
            || (str_contains($sql, 'frontend_render_profiles') && ! str_contains($sql, 'where'))) {
            $maintenanceQueries[] = $query->sql;
        }
    });

    foreach (range(1, 2) as $attempt) {
        $prepared = PrepareRenderProfileAction::run(...$arguments);

        expect($prepared->getKey())->toBe($profile->getKey())
            ->and($prepared->critical_css_artifact_id)->toBe($artifact->id)
            ->and($prepared->critical_css_path)->toBe($path)
            ->and($prepared->status)->toBe(OptimizationStatus::Generated->value);
    }

    expect($maintenanceQueries)->toBe([]);
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});
