<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * How long a URL may wait for its first render on the current release before
 * the wait counts as a failure. The clock starts at the release switch when the
 * deployment layout exposes it, otherwise at the first time the wait was seen.
 */
final class AwaitingFirstRenderGrace
{
    /**
     * A URL is overdue once a repair run has requested it and it is still
     * awaiting on a later run, or once the grace window has passed while repair
     * cannot run at all. A URL repair has not reached yet stays a warning.
     */
    public function isOverdue(string $url, bool $repairCanRun): bool
    {
        if (resolve(AwaitingFirstRenderRequestLog::class)->requestedInEarlierRun($url)) {
            return true;
        }

        return ! $repairCanRun && ! $this->withinGrace($url);
    }

    public function withinGrace(string $url): bool
    {
        return $this->startedAt($url)->addMinutes($this->minutes())->isFuture();
    }

    /**
     * Whether something that began at $startedAt (an artifact's creation, for
     * example) is still inside the same window a first render is allowed. A start
     * time in the future (after a clock correction) never opens the window.
     */
    public function windowOpenSince(CarbonInterface $startedAt): bool
    {
        return ! $startedAt->isFuture()
            && $startedAt->copy()->addMinutes($this->minutes())->isFuture();
    }

    private function minutes(): int
    {
        $minutes = config('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);

        return is_numeric($minutes) ? max(0, (int) $minutes) : 60;
    }

    private function startedAt(string $url): CarbonInterface
    {
        $switchedAt = $this->releaseSwitchedAt();

        if ($switchedAt instanceof CarbonInterface) {
            return $switchedAt;
        }

        $key = 'capell:frontend-optimizer:awaiting-first-render:' . hash('sha256', $url . '|' . (string) resolve(CriticalCssReleaseFence::class)->workerReleaseIdentity());

        try {
            Cache::add($key, now()->getTimestamp(), now()->addDays(7));
            $seen = Cache::get($key);
        } catch (Throwable) {
            return now();
        }

        // The Redis store, which Valkey uses, keeps numbers unserialised and
        // returns them as numeric strings.
        if (is_string($seen) && ctype_digit($seen)) {
            $seen = (int) $seen;
        }

        return is_int($seen) ? CarbonImmutable::createFromTimestamp($seen) : now();
    }

    private function releaseSwitchedAt(): ?CarbonInterface
    {
        $basePath = realpath(base_path()) ?: base_path();
        $releases = dirname($basePath);

        if (basename($releases) !== 'releases') {
            return null;
        }

        $stat = @lstat(dirname($releases) . '/current');

        return is_array($stat) ? CarbonImmutable::createFromTimestamp($stat['mtime']) : null;
    }
}
