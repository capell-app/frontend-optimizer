<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\ForgetSupersededCriticalCssFailedJobsAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/FailedJobsFixture.php';

beforeEach(function (): void {
    frontendOptimizerEnsureFailedJobsTable();
});

it('retains a stale sibling artifact failed job while the replacement is pending', function (): void {
    $stale = forgetSupersededArtifact('stale-referenced', ['https://example.test/route']);
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, 1);
    $fresh = forgetSupersededArtifact('fresh-artifact', ['https://example.test/route'], OptimizationStatus::Pending->value);

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($forgotten)->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeTrue();
});

it('forgets a stale sibling only after the current selection delivers complete coverage', function (): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-referenced', ['https://example.test/route']);
    $staleProfile = forgetSupersededProfile($stale, 'route', now()->subMinute());
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, $staleProfile->id);
    $fresh = forgetSupersededDeliverableArtifact('fresh-artifact', ['https://example.test/route'], now()->addMinute());
    forgetSupersededProfile($fresh, 'route', now());

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($forgotten)->toBe(1)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeFalse();
});

it('leaves a failed job alone when the fresh artifact targets a different url', function (): void {
    $stale = forgetSupersededArtifact('stale-route-a', ['https://example.test/route-a']);
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, 1);
    $fresh = forgetSupersededArtifact('fresh-route-b', ['https://example.test/route-b'], OptimizationStatus::Pending->value);

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($forgotten)->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeTrue();
});

it("does not forget an artifact's own failed job", function (): void {
    $artifact = forgetSupersededArtifact('self-referenced', ['https://example.test/route']);
    $uuid = forgetSupersededInsertFailedJob($artifact->id, 1);

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($artifact);

    expect($forgotten)->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $uuid)->exists())->toBeTrue();
});

it('returns zero when the fresh artifact has no urls in its signature', function (): void {
    $stale = forgetSupersededArtifact('stale-no-urls', ['https://example.test/route']);
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, 1);
    $fresh = forgetSupersededArtifact('fresh-no-urls', [], OptimizationStatus::Pending->value);

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($forgotten)->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeTrue();
});

it('retains a stale sibling when the fresh artifact is not the current selection', function (): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-unselected', ['https://example.test/route']);
    $staleProfile = forgetSupersededProfile($stale, 'route', now());
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, $staleProfile->id);
    $fresh = forgetSupersededDeliverableArtifact('fresh-unselected', ['https://example.test/route'], now()->addMinute());
    forgetSupersededProfile($fresh, 'different-route', now()->subMinute());

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($forgotten)->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeTrue();
});

it('retains a stale sibling when the fresh artifact covers only part of its urls', function (): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-partial', ['https://example.test/route', 'https://example.test/alternate']);
    $staleProfile = forgetSupersededProfile($stale, 'route', now()->subMinute());
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, $staleProfile->id);
    $fresh = forgetSupersededDeliverableArtifact('fresh-partial', ['https://example.test/route'], now()->addMinute());
    forgetSupersededProfile($fresh, 'route', now());

    $forgotten = ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($forgotten)->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $staleUuid)->exists())->toBeTrue();
});

/** @param  list<string>  $urls */
function forgetSupersededArtifact(string $hashSeed, array $urls, string $status = OptimizationStatus::Failed->value): FrontendCriticalCssArtifact
{
    return FrontendCriticalCssArtifact::query()->create([
        'hash' => hash('sha256', $hashSeed),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => $urls],
        'status' => $status,
    ]);
}

/** @param list<string> $urls */
function forgetSupersededDeliverableArtifact(
    string $hashSeed,
    array $urls,
    ?CarbonInterface $generatedAt = null,
): FrontendCriticalCssArtifact {
    $path = 'frontend-optimizer/critical-css/' . $hashSeed . '.css';
    $css = ':root{color-scheme:light}' . str_repeat('/* validated capture */', 16);
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/frontend.css'],
        'activated_stylesheet_paths' => ['/build/frontend.css'],
        'readable_stylesheet_paths' => ['/build/frontend.css'],
        'stylesheet_rule_count' => 100,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));

    return FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => $path,
        'generated_at' => $generatedAt ?? now(),
        'hash' => hash('sha256', $hashSeed),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => [
            'assets' => [[
                'critical_eligible' => true,
                'kind' => 'css',
                'loading_strategy' => 'deferred',
                'path' => '/build/frontend.css',
                'slot' => 'above_fold',
            ]],
            'urls' => $urls,
        ],
        'status' => OptimizationStatus::Generated->value,
    ]);
}

function forgetSupersededProfile(
    FrontendCriticalCssArtifact $artifact,
    string $selectionIdentity,
    DateTimeInterface $lastSelectedAt,
): FrontendRenderProfile {
    return FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->id,
        'hash' => fake()->sha256(),
        'last_selected_at' => $lastSelectedAt,
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['context' => ['route' => ['selection_identity' => $selectionIdentity]]],
        'status' => OptimizationStatus::Generated->value,
    ]);
}

function forgetSupersededInsertFailedJob(int $artifactId, int $profileId): string
{
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'connection' => 'database',
        'exception' => 'test failure',
        'failed_at' => now(),
        'payload' => json_encode([
            'data' => [
                'command' => sprintf(
                    'O:1:"x":2:{s:21:"criticalCssArtifactId";i:%d;s:15:"renderProfileId";i:%d;}',
                    $artifactId,
                    $profileId,
                ),
            ],
            'displayName' => GenerateCriticalCssJob::class,
        ], JSON_THROW_ON_ERROR),
        'queue' => 'default',
        'uuid' => $uuid,
    ]);

    return $uuid;
}
