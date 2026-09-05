<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\FrontendOptimizer\Actions\PruneRenderProfilesAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/FailedJobsFixture.php';

beforeEach(function (): void {
    frontendOptimizerEnsureFailedJobsTable();
});

it('reports stale render profiles without deleting rows or files during dry runs', function (): void {
    Storage::fake('local');
    $profile = frontendOptimizerPruneProfile('stale-dry-run', now()->subDays(45));
    Storage::disk('local')->put('capell/frontend-optimizer/manifests/stale-dry-run.json', '{}');
    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/stale-dry-run.css', 'body{}');

    $result = PruneRenderProfilesAction::run(retentionDays: 30, dryRun: true);

    expect($result->matchedProfiles)->toBe(1)
        ->and($result->deletedProfiles)->toBe(0)
        ->and($result->deletedFiles)->toBe(0)
        ->and(FrontendRenderProfile::query()->whereKey($profile->getKey())->exists())->toBeTrue();

    Storage::disk('local')->assertExists('capell/frontend-optimizer/manifests/stale-dry-run.json');
    Storage::disk('local')->assertExists('capell/frontend-optimizer/critical-css/stale-dry-run.css');
});

it('deletes stale render profiles and generated files', function (): void {
    Storage::fake('local');
    $staleProfile = frontendOptimizerPruneProfile('stale-delete', now()->subDays(45));
    $freshProfile = frontendOptimizerPruneProfile('fresh-keep', now()->subDays(5));
    FrontendOptimizationRun::query()->create([
        'render_profile_id' => $staleProfile->getKey(),
        'status' => OptimizationStatus::Generated->value,
    ]);
    Storage::disk('local')->put('capell/frontend-optimizer/manifests/stale-delete.json', '{}');
    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/stale-delete.css', 'body{}');
    Storage::disk('local')->put('capell/frontend-optimizer/manifests/fresh-keep.json', '{}');

    $result = PruneRenderProfilesAction::run(retentionDays: 30);

    expect($result->matchedProfiles)->toBe(1)
        ->and($result->deletedProfiles)->toBe(1)
        ->and($result->deletedFiles)->toBe(2)
        ->and(FrontendRenderProfile::query()->whereKey($staleProfile->getKey())->exists())->toBeFalse()
        ->and(FrontendRenderProfile::query()->whereKey($freshProfile->getKey())->exists())->toBeTrue()
        ->and(FrontendOptimizationRun::query()->where('render_profile_id', $staleProfile->getKey())->exists())->toBeFalse();

    Storage::disk('local')->assertMissing('capell/frontend-optimizer/manifests/stale-delete.json');
    Storage::disk('local')->assertMissing('capell/frontend-optimizer/critical-css/stale-delete.css');
    Storage::disk('local')->assertExists('capell/frontend-optimizer/manifests/fresh-keep.json');
});

it('limits stale render profile pruning', function (): void {
    frontendOptimizerPruneProfile('stale-limit-one', now()->subDays(45));
    frontendOptimizerPruneProfile('stale-limit-two', now()->subDays(45));

    $result = PruneRenderProfilesAction::run(retentionDays: 30, limit: 1);

    expect($result->matchedProfiles)->toBe(1)
        ->and($result->deletedProfiles)->toBe(1)
        ->and(FrontendRenderProfile::query()->count())->toBe(1);
});

it('immediately prunes fresh noncanonical page URL profiles and their orphaned artifacts', function (): void {
    Storage::fake('local');
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->site($site)->language($language)->create([
        'default' => true,
        'domain' => 'example.test',
        'path' => null,
        'scheme' => 'https',
        'status' => true,
    ]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/canonical']);
    $artifactPath = 'capell/frontend-optimizer/critical-css/scanner-probe.css';
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => $artifactPath,
        'hash' => hash('sha256', 'scanner-probe-artifact'),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => ['https://example.test/scanner-probe']],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $canonicalProfile = frontendOptimizerPruneProfile(
        'canonical-profile',
        now(),
        signature: [
            'context' => [
                'page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()],
                'url' => 'HTTPS://EXAMPLE.TEST:443/canonical/',
            ],
        ],
    );
    $nonCanonicalProfile = frontendOptimizerPruneProfile(
        'scanner-probe-profile',
        now(),
        signature: [
            'context' => [
                'page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()],
                'url' => 'https://example.test/scanner-probe',
            ],
        ],
        artifact: $artifact,
    );
    Storage::disk('local')->put('capell/frontend-optimizer/manifests/scanner-probe-profile.json', '{}');
    Storage::disk('local')->put($artifactPath, 'body{}');
    Storage::disk('local')->put($artifactPath . '.json', '{}');

    $result = PruneRenderProfilesAction::run(retentionDays: 30);

    expect($result->matchedProfiles)->toBe(1)
        ->and($result->matchedNonCanonicalProfiles)->toBe(1)
        ->and($result->deletedProfiles)->toBe(1)
        ->and($result->deletedNonCanonicalProfiles)->toBe(1)
        ->and($result->deletedFiles)->toBe(3)
        ->and(FrontendRenderProfile::query()->whereKey($canonicalProfile->getKey())->exists())->toBeTrue()
        ->and(FrontendRenderProfile::query()->whereKey($nonCanonicalProfile->getKey())->exists())->toBeFalse()
        ->and(FrontendCriticalCssArtifact::query()->whereKey($artifact->getKey())->exists())->toBeFalse();

    Storage::disk('local')->assertMissing('capell/frontend-optimizer/manifests/scanner-probe-profile.json');
    Storage::disk('local')->assertMissing($artifactPath);
    Storage::disk('local')->assertMissing($artifactPath . '.json');
});

it('preserves page URL profiles when an active canonical URL cannot be resolved', function (): void {
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create([
        'status' => true,
        'type' => null,
        'url' => '/unresolvable',
    ]);
    $profile = frontendOptimizerPruneProfile(
        'unresolvable-canonical-profile',
        now(),
        signature: [
            'context' => [
                'page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()],
                'url' => 'https://example.test/unresolvable',
            ],
        ],
    );

    $result = PruneRenderProfilesAction::run(retentionDays: 30);

    expect($result->matchedProfiles)->toBe(0)
        ->and($result->matchedNonCanonicalProfiles)->toBe(0)
        ->and($result->deletedProfiles)->toBe(0)
        ->and(FrontendRenderProfile::query()->whereKey($profile->getKey())->exists())->toBeTrue();
});

it('immediately prunes profiles for explicitly inaccessible pages', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->create();
    $page->getBlueprint()->forceFill([
        'meta' => ['accessible' => false],
    ])->save();
    PageUrl::factory()->site($site)->language($language)->page($page)->create([
        'url' => '/not-found',
    ]);
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'hash' => hash('sha256', 'not-found-artifact'),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => ['http://localhost/not-found']],
        'status' => OptimizationStatus::Failed->value,
    ]);
    $profile = frontendOptimizerPruneProfile(
        'not-found-profile',
        now(),
        signature: [
            'context' => [
                'page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()],
                'url' => 'http://localhost/not-found',
            ],
        ],
        artifact: $artifact,
    );

    $result = PruneRenderProfilesAction::run(retentionDays: 30);

    expect($result->matchedNonCanonicalProfiles)->toBe(1)
        ->and($result->deletedNonCanonicalProfiles)->toBe(1)
        ->and(FrontendRenderProfile::query()->whereKey($profile->getKey())->exists())->toBeFalse()
        ->and(FrontendCriticalCssArtifact::query()->whereKey($artifact->getKey())->exists())->toBeFalse();
});

it('does not prune an orphaned artifact still referenced by a failed job', function (): void {
    Storage::fake('local');
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'hash' => hash('sha256', 'orphan-referenced'),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => ['https://example.test/orphan-referenced']],
        'status' => OptimizationStatus::Failed->value,
    ]);
    $artifact->forceFill(['updated_at' => now()->subDays(45)])->saveQuietly();
    DB::table('failed_jobs')->insert([
        'connection' => 'database',
        'exception' => 'unreachable',
        'failed_at' => now(),
        'payload' => json_encode([
            'data' => [
                'command' => sprintf(
                    'O:1:"x":2:{s:21:"criticalCssArtifactId";i:%d;s:15:"renderProfileId";i:1;}',
                    $artifact->id,
                ),
            ],
            'displayName' => GenerateCriticalCssJob::class,
        ], JSON_THROW_ON_ERROR),
        'queue' => 'default',
        'uuid' => (string) Str::uuid(),
    ]);

    $result = PruneRenderProfilesAction::run(retentionDays: 30);

    expect($result->deletedFiles)->toBe(0)
        ->and(FrontendCriticalCssArtifact::query()->whereKey($artifact->getKey())->exists())->toBeTrue();
});

it('prunes an orphaned artifact once its failed job is gone', function (): void {
    Storage::fake('local');
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'hash' => hash('sha256', 'orphan-unreferenced'),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => ['https://example.test/orphan-unreferenced']],
        'status' => OptimizationStatus::Failed->value,
    ]);
    $artifact->forceFill(['updated_at' => now()->subDays(45)])->saveQuietly();

    PruneRenderProfilesAction::run(retentionDays: 30);

    expect(FrontendCriticalCssArtifact::query()->whereKey($artifact->getKey())->exists())->toBeFalse();
});

/** @param null|array<string, mixed> $signature */
function frontendOptimizerPruneProfile(
    string $hash,
    DateTimeInterface $updatedAt,
    ?array $signature = null,
    ?FrontendCriticalCssArtifact $artifact = null,
): FrontendRenderProfile {
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact?->getKey(),
        'critical_css_path' => $artifact === null
            ? 'capell/frontend-optimizer/critical-css/' . $hash . '.css'
            : $artifact->critical_css_path,
        'hash' => hash('sha256', $hash),
        'label' => $hash,
        'manifest' => ['path' => 'capell/frontend-optimizer/manifests/' . $hash . '.json'],
        'scope' => $signature === null ? OptimizationScope::Layout->value : OptimizationScope::PageUrl->value,
        'signature' => $signature ?? ['assets' => []],
        'status' => OptimizationStatus::Generated->value,
    ]);

    $profile->forceFill([
        'created_at' => $updatedAt,
        'updated_at' => $updatedAt,
    ])->save();

    return $profile;
}
