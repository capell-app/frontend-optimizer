<?php

declare(strict_types=1);

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\InvalidateFrontendOutputAfterCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Tests\Support\CountingFrontendOutputCacheInvalidator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;

function countingFrontendOutputInvalidator(?Closure $during = null): CountingFrontendOutputCacheInvalidator
{
    $invalidator = new CountingFrontendOutputCacheInvalidator($during);
    app()->instance(FrontendOutputCacheInvalidator::class, $invalidator);

    return $invalidator;
}

function invalidationBatchArtifact(string $hash, OptimizationStatus $status): FrontendCriticalCssArtifact
{
    return FrontendCriticalCssArtifact::query()->create([
        'hash' => $hash,
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['assets' => []],
        'status' => $status->value,
    ]);
}

/** The job as a queue worker receives it, with its release and failure calls recorded. */
function queuedInvalidationJob(): InvalidateFrontendOutputAfterCriticalCssJob
{
    return new InvalidateFrontendOutputAfterCriticalCssJob(now()->getTimestamp())->withFakeQueueInteractions();
}

beforeEach(function (): void {
    $this->freezeTime();
    config()->set('capell-frontend-optimizer.critical_css_invalidation.max_wait_seconds', 900);
    config()->set('capell-frontend-optimizer.critical_css_invalidation.poll_seconds', 60);
});

it('waits without invalidating while a sibling artefact is still being generated', function (OptimizationStatus $status): void {
    $invalidator = countingFrontendOutputInvalidator();
    invalidationBatchArtifact('promoted', OptimizationStatus::Generated);
    invalidationBatchArtifact('sibling', $status);
    $job = queuedInvalidationJob();

    $this->travel(10)->minutes();
    $job->handle();

    expect($invalidator->invalidations)->toBe(0);
    $job->assertReleased(60);
})->with([
    'queued' => OptimizationStatus::Queued,
    'running' => OptimizationStatus::Running,
]);

it('invalidates once when no generation is in flight', function (?OptimizationStatus $siblingStatus): void {
    $invalidator = countingFrontendOutputInvalidator();
    invalidationBatchArtifact('promoted', OptimizationStatus::Generated);

    if ($siblingStatus instanceof OptimizationStatus) {
        invalidationBatchArtifact('sibling', $siblingStatus);
    }

    $job = queuedInvalidationJob();
    $job->handle();

    expect($invalidator->invalidations)->toBe(1);
    $job->assertNotReleased();
})->with([
    'nothing else generating' => [null],
    'a sibling that failed' => [OptimizationStatus::Failed],
    'a sibling still pending its first visit' => [OptimizationStatus::Pending],
]);

it('invalidates once the maximum wait has passed even while generation is still queued', function (): void {
    $invalidator = countingFrontendOutputInvalidator();
    invalidationBatchArtifact('promoted', OptimizationStatus::Generated);
    $job = queuedInvalidationJob();

    $this->travel(900)->seconds();
    invalidationBatchArtifact('still-queued', OptimizationStatus::Queued);
    $job->handle();

    expect($invalidator->invalidations)->toBe(1);
    $job->assertNotReleased();
});

it('lets a promotion during the invalidation queue its own, while one during the wait adds nothing', function (): void {
    Queue::fake([InvalidateFrontendOutputAfterCriticalCssJob::class]);
    invalidationBatchArtifact('sibling', OptimizationStatus::Running);
    InvalidateFrontendOutputAfterCriticalCssJob::dispatch(now()->getTimestamp());
    $queue = Queue::getFacadeRoot();
    throw_unless($queue instanceof QueueFake, LogicException::class, 'The invalidation test requires a fake queue.');
    $job = $queue->pushed(InvalidateFrontendOutputAfterCriticalCssJob::class)->sole();
    throw_unless($job instanceof InvalidateFrontendOutputAfterCriticalCssJob, LogicException::class, 'Expected the queued invalidation job.');

    // Promoted while the first job waits: covered by it, so nothing new is queued.
    InvalidateFrontendOutputAfterCriticalCssJob::dispatch(now()->getTimestamp());
    Queue::assertPushed(InvalidateFrontendOutputAfterCriticalCssJob::class, 1);

    FrontendCriticalCssArtifact::query()->update(['status' => OptimizationStatus::Generated->value]);
    // Promoted while the site-wide invalidation runs, which may already have read its pages.
    countingFrontendOutputInvalidator(static fn (): mixed => InvalidateFrontendOutputAfterCriticalCssJob::dispatch(now()->getTimestamp()));
    $job->withFakeQueueInteractions()->handle();

    Queue::assertPushed(InvalidateFrontendOutputAfterCriticalCssJob::class, 2);
});
