<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\PruneStaleRouteRenderProfilesAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/FailedJobsFixture.php';

beforeEach(function (): void {
    frontendOptimizerEnsureFailedJobsTable();
});

it('deletes stale route profiles and their now-orphaned artifact', function (): void {
    Storage::fake('local');
    $staleArtifact = staleRouteArtifact('stale-plain', ['https://example.test/route']);
    $staleProfile = staleRouteProfile('stale-plain-profile', 'route-plain', now()->subMinute(), $staleArtifact);
    $currentProfile = staleRouteProfile('current-plain-profile', 'route-plain', now());

    $deleted = PruneStaleRouteRenderProfilesAction::run($currentProfile);

    expect($deleted)->toBe(1)
        ->and(FrontendRenderProfile::query()->whereKey($staleProfile->getKey())->exists())->toBeFalse()
        ->and(FrontendCriticalCssArtifact::query()->whereKey($staleArtifact->getKey())->exists())->toBeFalse();
});

it('hydrates only the current route profiles, never other routes', function (): void {
    Storage::fake('local');
    foreach (range(1, 25) as $index) {
        staleRouteProfile('other-route-profile-' . $index, 'route-other-' . $index, now()->subMinutes($index));
    }
    $staleProfile = staleRouteProfile('same-route-stale', 'route-target', now()->subMinute());
    $currentProfile = staleRouteProfile('same-route-current', 'route-target', now());
    $hydrated = 0;
    FrontendRenderProfile::retrieved(function () use (&$hydrated): void {
        $hydrated++;
    });

    $deleted = PruneStaleRouteRenderProfilesAction::run($currentProfile);

    expect($deleted)->toBe(1)
        ->and($hydrated)->toBe(1)
        ->and(FrontendRenderProfile::query()->whereKey($staleProfile->getKey())->exists())->toBeFalse()
        ->and(FrontendRenderProfile::query()->where('id', '!=', $currentProfile->getKey())->where('id', '!=', $staleProfile->getKey())->count())->toBe(25);
});

it('deletes the stale route profile but keeps its artifact while a failed job still references it', function (): void {
    Storage::fake('local');
    $staleArtifact = staleRouteArtifact('stale-referenced', ['https://example.test/route']);
    $staleProfile = staleRouteProfile('stale-referenced-profile', 'route-referenced', now()->subMinute(), $staleArtifact);
    DB::table('failed_jobs')->insert([
        'connection' => 'database',
        'exception' => 'unreachable',
        'failed_at' => now(),
        'payload' => json_encode([
            'data' => [
                'command' => sprintf(
                    'O:1:"x":2:{s:21:"criticalCssArtifactId";i:%d;s:15:"renderProfileId";i:%d;}',
                    $staleArtifact->id,
                    $staleProfile->id,
                ),
            ],
            'displayName' => GenerateCriticalCssJob::class,
        ], JSON_THROW_ON_ERROR),
        'queue' => 'default',
        'uuid' => (string) Str::uuid(),
    ]);
    $currentProfile = staleRouteProfile('current-referenced-profile', 'route-referenced', now());

    $deleted = PruneStaleRouteRenderProfilesAction::run($currentProfile);

    expect($deleted)->toBe(1)
        ->and(FrontendRenderProfile::query()->whereKey($staleProfile->getKey())->exists())->toBeFalse()
        ->and(FrontendCriticalCssArtifact::query()->whereKey($staleArtifact->getKey())->exists())->toBeTrue();
});

/** @param  list<string>  $urls */
function staleRouteArtifact(string $hashSeed, array $urls, string $status = OptimizationStatus::Failed->value): FrontendCriticalCssArtifact
{
    return FrontendCriticalCssArtifact::query()->create([
        'hash' => hash('sha256', $hashSeed),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => $urls],
        'status' => $status,
    ]);
}

function staleRouteProfile(
    string $hashSeed,
    string $selectionIdentity,
    DateTimeInterface $lastSelectedAt,
    ?FrontendCriticalCssArtifact $artifact = null,
): FrontendRenderProfile {
    return FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact?->getKey(),
        'hash' => hash('sha256', $hashSeed),
        'last_selected_at' => $lastSelectedAt,
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => [
            'context' => ['route' => ['selection_identity' => $selectionIdentity]],
        ],
        'status' => OptimizationStatus::Generated->value,
    ]);
}
