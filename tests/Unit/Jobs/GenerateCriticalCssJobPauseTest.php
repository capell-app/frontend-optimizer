<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\ClaimCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\PauseCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Actions\ResumeCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Tests\Support\PausedCriticalCssTestGenerator;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->freezeTime();
    Storage::fake('local');
    config()->set('queue.connections.generation-pause-test', [
        'driver' => 'database',
        'table' => 'critical_css_pause_jobs',
        'queue' => 'default',
        'retry_after' => 900,
        'after_commit' => false,
    ]);
    config()->set('capell-frontend-optimizer.release.identity', 'current-release');
    config()->set('capell-frontend-optimizer.release.live_identity', 'current-release');
    config()->set('capell-frontend-optimizer.release.worker_identity', 'current-release');

    Schema::create('critical_css_pause_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    $generator = new PausedCriticalCssTestGenerator;
    app()->instance(CriticalCssGenerator::class, $generator);
    // Bound under its own class too, so tests get it typed without a runtime instanceof guard
    // that static analysis resolves against the production generator binding.
    app()->instance(PausedCriticalCssTestGenerator::class, $generator);
});

/** @return array{FrontendCriticalCssArtifact, FrontendRenderProfile} */
function pausedCriticalCssPlan(): array
{
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'hash' => 'paused-artifact',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/frontend.css',
            'slot' => 'above_fold',
        ]]],
        'status' => OptimizationStatus::Queued->value,
        'generation_attempts' => 1,
        'last_generation_attempt_at' => now(),
    ]);
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->id,
        'hash' => 'paused-profile',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Queued->value,
    ]);

    Bus::dispatch(new GenerateCriticalCssJob($artifact->id, $profile->id, 'current-release', $profile->hash, $artifact->hash)
        ->onConnection('generation-pause-test')
        ->onQueue('paused-critical-css'));

    return [$artifact, $profile];
}

function processPausedCriticalCssJob(): Job
{
    $job = Queue::connection('generation-pause-test')->pop('paused-critical-css');
    throw_unless($job instanceof Job, RuntimeException::class, 'Expected a queued critical CSS job.');
    $worker = app('queue.worker');
    throw_unless($worker instanceof Worker);
    $worker->process('generation-pause-test', $job, new WorkerOptions(sleep: 0));

    return $job;
}

it('defers beyond the retry limit with fresh delayed jobs and generates once after expiry', function (): void {
    [$artifact, $profile] = pausedCriticalCssPlan();
    $generator = app(PausedCriticalCssTestGenerator::class);
    PauseCriticalCssGenerationAction::run(60, 'deploy-one');
    $logger = Log::spy();

    for ($iteration = 0; $iteration < 4; $iteration++) {
        $job = processPausedCriticalCssJob();

        expect($generator->calls)->toBe(0)
            ->and($job->hasFailed())->toBeFalse()
            ->and($job->isDeleted())->toBeTrue()
            ->and($job->isReleased())->toBeFalse()
            ->and($job->attempts())->toBe(1)
            ->and(DB::table('critical_css_pause_jobs')->count())->toBe(1)
            ->and(DB::table('critical_css_pause_jobs')->value('attempts'))->toBe(0)
            ->and(DB::table('critical_css_pause_jobs')->value('available_at'))->toBe(now()->getTimestamp() + 15)
            ->and($artifact->refresh()->generation_attempts)->toBe(1)
            ->and($artifact->status)->toBe(OptimizationStatus::Queued->value)
            ->and($profile->runs()->count())->toBe(0);

        $this->travel(15)->seconds();
    }

    $logger->shouldHaveReceived('info')->with('Deferred critical CSS generation while generation is paused or another generator is running.', [
        'critical_css_artifact_id' => $artifact->id,
        'render_profile_id' => $profile->id,
        'delay_seconds' => 15,
    ])->times(4);

    processPausedCriticalCssJob();

    expect($generator->calls)->toBe(1)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value)
        ->and($profile->refresh()->status)->toBe(OptimizationStatus::Generated->value)
        ->and($profile->runs()->count())->toBe(1);
});

it('blocks new and stale generation claims throughout a pause', function (string $status): void {
    config()->set('queue.default', 'generation-pause-test');
    config()->set('capell-frontend-optimizer.generation_claim_timeout_seconds', 5);
    [$artifact, $profile] = pausedCriticalCssPlan();
    $artifact->forceFill(['status' => $status])->save();
    PauseCriticalCssGenerationAction::run(600, 'deploy-one');
    $this->travel(10)->seconds();

    expect(ClaimCriticalCssGenerationAction::run($artifact, $profile))->toBeFalse()
        ->and($artifact->refresh()->generation_attempts)->toBe(1)
        ->and($artifact->status)->toBe($status)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(1);
})->with([
    'new' => OptimizationStatus::Pending->value,
    'queued' => OptimizationStatus::Queued->value,
    'running' => OptimizationStatus::Running->value,
    'failed' => OptimizationStatus::Failed->value,
]);

it('keeps the deferred claim fresh when the owner resumes generation', function (): void {
    config()->set('queue.default', 'generation-pause-test');
    [$artifact, $profile] = pausedCriticalCssPlan();
    PauseCriticalCssGenerationAction::run(3600, 'deploy-one');
    $this->travel(901)->seconds();
    processPausedCriticalCssJob();
    ResumeCriticalCssGenerationAction::run('deploy-one');

    expect(ClaimCriticalCssGenerationAction::run($artifact->refresh(), $profile))->toBeFalse()
        ->and($artifact->generation_attempts)->toBe(1);

    $this->travel(15)->seconds();
    processPausedCriticalCssJob();

    expect($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(0);
});

it('does not replenish attempts already spent on capture failures before a pause', function (): void {
    [$artifact, $profile] = pausedCriticalCssPlan();
    $generator = app(PausedCriticalCssTestGenerator::class);
    $generator->fail = true;

    foreach ([30, 120] as $backoff) {
        expect(fn (): Job => processPausedCriticalCssJob())->toThrow(RuntimeException::class, 'Critical CSS capture failed.');
        $this->travel($backoff)->seconds();
    }

    PauseCriticalCssGenerationAction::run(600, 'deploy-one');
    processPausedCriticalCssJob();
    expect($generator->calls)->toBe(2)
        ->and(DB::table('critical_css_pause_jobs')->value('attempts'))->toBe(0);

    ResumeCriticalCssGenerationAction::run('deploy-one');
    $this->travel(15)->seconds();
    $job = processPausedCriticalCssJob();

    expect($job->hasFailed())->toBeTrue()
        ->and($generator->calls)->toBe(3)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Failed->value)
        ->and($profile->runs()->count())->toBe(3);
});

it('still forces synchronous generation while paused and drops the now-deliverable queued copy', function (): void {
    [$artifact, $profile] = pausedCriticalCssPlan();
    $generator = app(PausedCriticalCssTestGenerator::class);
    GenerateCriticalCssAction::run($artifact, $profile);
    PauseCriticalCssGenerationAction::run(600, 'deploy-one');

    $path = GenerateCriticalCssAction::run($artifact, $profile, force: true);
    processPausedCriticalCssJob();

    expect($generator->calls)->toBe(2)
        ->and(Storage::disk('local')->exists($path))->toBeTrue()
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value)
        ->and($profile->runs()->count())->toBe(2)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(0)
        ->and(Cache::get('capell-frontend-optimizer:generation-pause'))->toBe('deploy-one');
});

it('still fences superseded jobs during a pause instead of requeuing them', function (): void {
    [$artifact, $profile] = pausedCriticalCssPlan();
    PauseCriticalCssGenerationAction::run(600, 'deploy-one');
    config()->set('capell-frontend-optimizer.release.live_identity', 'new-release');
    processPausedCriticalCssJob();

    expect($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(0)
        ->and($profile->runs()->count())->toBe(0);
});

it('does not abort when the artifact is pruned between claiming it and reloading it', function (): void {
    config()->set('queue.default', 'generation-pause-test');
    [$artifact, $profile] = pausedCriticalCssPlan();
    $artifact->forceFill(['status' => OptimizationStatus::Failed->value, 'generation_attempts' => 0, 'last_generation_attempt_at' => null])->save();

    // The pruning happens right after the claim's UPDATE, before the reload.
    DB::listen(static function ($query) use ($artifact): void {
        if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'frontend_critical_css_artifacts') && str_contains($query->sql, 'generation_attempts')) {
            DB::table('frontend_critical_css_artifacts')->where('id', $artifact->id)->delete();
        }
    });

    expect(ClaimCriticalCssGenerationAction::run($artifact, $profile))->toBeFalse()
        ->and(FrontendCriticalCssArtifact::query()->whereKey($artifact->id)->exists())->toBeFalse();
});

it('waits without spending an attempt while another generator holds the browser, then generates', function (): void {
    // A warm and a queued job capturing at once on a two-CPU host each pushed the other's
    // navigation past its timeout, and the exhausted job failed the release's failed-jobs gate.
    [$artifact, $profile] = pausedCriticalCssPlan();
    $generator = app(PausedCriticalCssTestGenerator::class);
    $browser = Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK, 600);
    expect($browser->get())->toBeTrue();

    $job = processPausedCriticalCssJob();

    expect($generator->calls)->toBe(0)
        ->and($job->hasFailed())->toBeFalse()
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(1)
        ->and(DB::table('critical_css_pause_jobs')->value('attempts'))->toBe(0)
        ->and($artifact->refresh()->generation_attempts)->toBe(1)
        ->and($artifact->status)->toBe(OptimizationStatus::Queued->value)
        ->and($profile->runs()->count())->toBe(0);

    $browser->release();
    $this->travel(15)->seconds();
    processPausedCriticalCssJob();

    expect($generator->calls)->toBe(1)
        ->and(DB::table('critical_css_pause_jobs')->count())->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value)
        ->and(Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK)->get())->toBeTrue();
});
