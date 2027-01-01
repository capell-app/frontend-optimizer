<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\ForgetSupersededCriticalCssFailedJobsAction;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\InvalidateGeneratedCriticalCssCacheAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Tests\Fixtures\PreparesFailedJobsTable;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(PreparesFailedJobsTable::class);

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

it('does not go through every page of the site after a capture when no job has failed', function (): void {
    Storage::fake('local');
    $fresh = forgetSupersededDeliverableArtifact('fresh-artifact', ['https://example.test/route'], now());
    $profile = forgetSupersededProfile($fresh, 'route', now());
    $profileReads = 0;
    DB::listen(static function (QueryExecuted $query) use ($profile, &$profileReads): void {
        $profileReads += (int) str_contains($query->sql, $profile->getTable());
    });

    ForgetSupersededCriticalCssFailedJobsAction::run($fresh);

    expect($profileReads)->toBe(0);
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

it('preserves failures without later deliverable replacement evidence', function (string $condition): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-' . $condition, ['https://example.test/route']);
    $profile = forgetSupersededProfile($stale, 'route', now()->subMinute());
    $uuid = forgetSupersededInsertFailedJob($stale->id, $profile->id);
    $fresh = forgetSupersededDeliverableArtifact('fresh-' . $condition, ['https://example.test/route'], now()->addMinute());
    $selected = forgetSupersededProfile($fresh, 'route', now());
    $freshPath = $fresh->critical_css_path;
    throw_unless(is_string($freshPath), RuntimeException::class, 'Expected fixture path.');

    match ($condition) {
        'missing bytes' => Storage::disk('local')->delete($freshPath),
        'invalid receipt' => Storage::disk('local')->put($freshPath . '.json', '{}'),
        'older generation' => $fresh->update(['generated_at' => now()->subDay()]),
        'same generation time' => $fresh->update(['generated_at' => DB::table('failed_jobs')->where('uuid', $uuid)->value('failed_at')]),
        'unknown generation time' => $fresh->update(['generated_at' => null]),
        'unknown selection' => $selected->update(['last_selected_at' => null]),
        'unknown profile' => $profile->delete(),
        'unknown artifact' => $stale->delete(),
        'malformed urls' => $stale->update(['signature' => ['urls' => ['https://example.test/route', 123]]]),
        default => throw new InvalidArgumentException('Unexpected replacement evidence condition.'),
    };

    expect(ForgetSupersededCriticalCssFailedJobsAction::run($fresh))->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $uuid)->exists())->toBeTrue();
})->with([
    'missing bytes', 'invalid receipt', 'older generation', 'same generation time',
    'unknown generation time', 'unknown selection', 'unknown profile', 'unknown artifact',
    'malformed urls',
]);

it('preserves malformed and unknown failed job commands', function (string $condition): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-command-' . $condition, ['https://example.test/route']);
    $profile = forgetSupersededProfile($stale, 'route', now()->subMinute());
    $uuid = forgetSupersededInsertFailedJob($stale->id, $profile->id);
    $fresh = forgetSupersededDeliverableArtifact('fresh-command-' . $condition, ['https://example.test/route'], now()->addMinute());
    forgetSupersededProfile($fresh, 'route', now());
    $rawPayload = DB::table('failed_jobs')->where('uuid', $uuid)->value('payload');
    throw_unless(is_string($rawPayload), RuntimeException::class, 'Expected failed job payload.');
    $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
    throw_unless(is_array($payload), RuntimeException::class, 'Expected decoded failed job payload.');
    $payloadData = $payload['data'] ?? null;
    throw_unless(is_array($payloadData), RuntimeException::class, 'Expected failed job data.');
    $command = $payloadData['command'] ?? null;
    throw_unless(is_string($command), RuntimeException::class, 'Expected serialized failed job command.');
    $payloadData['command'] = match ($condition) {
        'truncated' => substr($command, 0, -1),
        'unknown class' => serialize((object) ['criticalCssArtifactId' => $stale->id, 'renderProfileId' => $profile->id]),
        'missing profile' => serialize((object) ['criticalCssArtifactId' => $stale->id]),
        default => throw new InvalidArgumentException('Unexpected failed job command condition.'),
    };
    $payload['data'] = $payloadData;
    DB::table('failed_jobs')->where('uuid', $uuid)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

    expect(ForgetSupersededCriticalCssFailedJobsAction::run($fresh))->toBe(0)
        ->and(DB::table('failed_jobs')->where('uuid', $uuid)->exists())->toBeTrue();
})->with(['truncated', 'unknown class', 'missing profile']);

it('does not delete a failed row changed after it was resolved', function (string $column): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-race-' . $column, ['https://example.test/route']);
    $profile = forgetSupersededProfile($stale, 'route', now()->subMinute());
    $uuid = forgetSupersededInsertFailedJob($stale->id, $profile->id);
    $fresh = forgetSupersededDeliverableArtifact('fresh-race-' . $column, ['https://example.test/route'], now()->addMinute());
    forgetSupersededProfile($fresh, 'route', now());
    $id = DB::table('failed_jobs')->where('uuid', $uuid)->value('id');
    $changed = false;

    DB::connection()->beforeExecuting(static function (string $query) use ($column, $id, &$changed): void {
        if ($changed || ! str_starts_with(strtolower($query), 'delete') || ! str_contains($query, 'failed_jobs')) {
            return;
        }

        $changed = true;
        DB::table('failed_jobs')->where('id', $id)->update([$column => match ($column) {
            'uuid' => (string) Str::uuid(),
            'payload' => '{}',
            'failed_at' => now()->addMinute()->toDateTimeString(),
            default => throw new InvalidArgumentException('Unexpected race column.'),
        }]);
    });

    expect(ForgetSupersededCriticalCssFailedJobsAction::run($fresh))->toBe(0)
        ->and($changed)->toBeTrue()
        ->and(DB::table('failed_jobs')->where('id', $id)->exists())->toBeTrue();
})->with(['uuid', 'payload', 'failed_at']);

it('reconciles replacement failures only after successful generation and cache invalidation', function (bool $invalidationFails): void {
    Storage::fake('local');
    $stale = forgetSupersededArtifact('stale-generation-' . (int) $invalidationFails, ['https://example.test/route']);
    $profile = forgetSupersededProfile($stale, 'route', now()->subMinute());
    $uuid = forgetSupersededInsertFailedJob($stale->id, $profile->id);
    $fresh = forgetSupersededArtifact('fresh-generation-' . (int) $invalidationFails, ['https://example.test/route'], OptimizationStatus::Pending->value);
    $fresh->update([
        'critical_css_path' => 'frontend-optimizer/critical-css/fresh-generation-' . (int) $invalidationFails . '.css',
        'signature' => [
            'assets' => [[
                'critical_eligible' => true,
                'kind' => 'css',
                'loading_strategy' => 'deferred',
                'path' => '/build/frontend.css',
                'slot' => 'above_fold',
            ]],
            'urls' => ['https://example.test/route'],
        ],
    ]);
    $selected = forgetSupersededProfile($fresh, 'route', now());
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = (string) $artifact->critical_css_path;
            $css = 'body{color:#111}' . str_repeat('/* validated capture */', 16);
            Storage::disk('local')->put($path, $css);
            Storage::disk('local')->put($path . '.json', json_encode([
                'expected_stylesheet_paths' => ['/build/frontend.css'],
                'activated_stylesheet_paths' => ['/build/frontend.css'],
                'readable_stylesheet_paths' => ['/build/frontend.css'],
                'stylesheet_rule_count' => 30,
                'output_bytes' => strlen($css),
                'output_sha256' => hash('sha256', $css),
            ], JSON_THROW_ON_ERROR));

            return $path;
        }
    };
    app()->instance(InvalidateGeneratedCriticalCssCacheAction::class, new class($uuid, $invalidationFails) extends InvalidateGeneratedCriticalCssCacheAction
    {
        public function __construct(private readonly string $uuid, private readonly bool $fails) {}

        public function handle(FrontendCriticalCssArtifact $artifact): void
        {
            expect(DB::table('failed_jobs')->where('uuid', $this->uuid)->exists())->toBeTrue();

            if ($this->fails) {
                throw new RuntimeException('Cache invalidation failed.');
            }
        }
    });
    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    if ($invalidationFails) {
        expect(fn (): string => GenerateCriticalCssAction::run($fresh, $selected))
            ->toThrow(RuntimeException::class, 'Cache invalidation failed.');
    } else {
        expect(GenerateCriticalCssAction::run($fresh, $selected))->toBe($fresh->critical_css_path);
    }

    expect(DB::table('failed_jobs')->where('uuid', $uuid)->exists())->toBe($invalidationFails)
        ->and($fresh->refresh()->status)->toBe($invalidationFails ? OptimizationStatus::Failed->value : OptimizationStatus::Generated->value);
})->with(['delivered' => false, 'cache failure' => true]);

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
        'failed_at' => now()->subMinute(),
        'payload' => json_encode([
            'data' => [
                'command' => serialize(new GenerateCriticalCssJob($artifactId, $profileId)),
            ],
            'displayName' => GenerateCriticalCssJob::class,
        ], JSON_THROW_ON_ERROR),
        'queue' => 'default',
        'uuid' => $uuid,
    ]);

    return $uuid;
}
