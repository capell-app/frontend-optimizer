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
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;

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
            && ! str_contains(serialize($job), 'https://example.test/landing'),
    );
    expect($profile->status)->toBe(OptimizationStatus::Queued->value);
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
        Date::use(Carbon::class);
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
