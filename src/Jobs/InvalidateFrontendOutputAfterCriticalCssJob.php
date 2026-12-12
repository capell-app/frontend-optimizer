<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Jobs;

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One site-wide output invalidation for a batch of critical CSS promotions.
 *
 * Every promotion changes the head of every page whose shape shares the artefact, and
 * artefacts are shared across pages, so the output cache is invalidated site-wide. After a
 * deployment many artefacts are generated one after another; invalidating after each one
 * marks every cached page stale again each time, so the stale queue never drains. This job
 * waits while generation is still queued or running, then invalidates once. A very long
 * batch, or an artefact stuck in the queue, stops the wait at the maximum wait.
 *
 * Unique while it waits: a promotion meanwhile adds nothing, because the wait ends only
 * once no generation is in flight, which covers that promotion too. The uniqueness is given
 * up just before invalidating, so a promotion from then on queues its own job.
 */
final class InvalidateFrontendOutputAfterCriticalCssJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Waiting releases the job, so attempts are bounded by time (`retryUntil`), not by count. */
    public int $tries = 0;

    /** Failures of the invalidation itself (an unavailable HTML cache) are retried a few times. */
    public int $maxExceptions = 3;

    public int $timeout = 300;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param  int  $firstRequestedAt  Unix time of the first promotion this invalidation covers. */
    public function __construct(public int $firstRequestedAt)
    {
        $queue = config('capell-frontend-optimizer.queue', 'default');
        $this->onQueue(is_string($queue) && $queue !== '' ? $queue : 'default');
    }

    public function handle(): void
    {
        if ($this->shouldWait()) {
            $this->release(self::pollSeconds());

            return;
        }

        // From here a new promotion queues its own invalidation: this one may already have
        // read the pages that promotion changes.
        new UniqueLock(resolve(Cache::class))->release($this);

        if (app()->bound(FrontendOutputCacheInvalidator::class)) {
            resolve(FrontendOutputCacheInvalidator::class)->invalidateAll();
        }
    }

    public function failed(?Throwable $throwable): void
    {
        Log::warning('Invalidating cached frontend output after critical CSS generation exhausted its retries.', [
            'first_requested_at' => $this->firstRequestedAt,
            'exception_class' => $throwable instanceof Throwable ? $throwable::class : null,
        ]);
    }

    /**
     * A waiting job lives until `retryUntil`, so its uniqueness must too, or a second job
     * would be queued behind it while it sits behind a long generation backlog.
     */
    public function uniqueFor(): int
    {
        return self::retryWindowSeconds();
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->firstRequestedAt)->addSeconds(self::retryWindowSeconds());
    }

    /** The longest wait, then an hour for a released job to be picked up behind a backlog and retried. */
    private static function retryWindowSeconds(): int
    {
        return self::maxWaitSeconds() + (self::pollSeconds() * 2) + 3600;
    }

    private static function maxWaitSeconds(): int
    {
        return self::positiveSeconds('capell-frontend-optimizer.critical_css_invalidation.max_wait_seconds', 900);
    }

    private static function pollSeconds(): int
    {
        return self::positiveSeconds('capell-frontend-optimizer.critical_css_invalidation.poll_seconds', 60);
    }

    private static function positiveSeconds(string $key, int $default): int
    {
        $configured = config($key, $default);

        return is_numeric($configured) ? max(1, (int) $configured) : $default;
    }

    private function shouldWait(): bool
    {
        // Without a real queue there is nothing to wait in: a release would drop the job.
        if ($this->job === null || $this->job instanceof SyncJob) {
            return false;
        }

        if (CarbonImmutable::now()->getTimestamp() >= $this->firstRequestedAt + self::maxWaitSeconds()) {
            return false;
        }

        // A deployment queues every artefact at once and they are generated one at a time, so
        // a queued artefact may wait far longer than a claim lasts; only the maximum wait bounds it.
        return FrontendCriticalCssArtifact::query()
            ->whereIn('status', [OptimizationStatus::Queued->value, OptimizationStatus::Running->value])
            ->exists();
    }
}
