<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\ForgetSupersededCriticalCssFailedJobsAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/FailedJobsFixture.php';

beforeEach(function (): void {
    frontendOptimizerEnsureFailedJobsTable();
});

it('forgets a stale sibling artifact failed job when a fresh artifact supersedes its url', function (): void {
    $stale = forgetSupersededArtifact('stale-referenced', ['https://example.test/route']);
    $staleUuid = forgetSupersededInsertFailedJob($stale->id, 1);
    $fresh = forgetSupersededArtifact('fresh-artifact', ['https://example.test/route'], OptimizationStatus::Pending->value);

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

it('does not forget an artifact\'s own failed job', function (): void {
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
