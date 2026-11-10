<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Remembers which awaiting URLs a repair run has already requested on the
 * current release, and in which run, so a URL that is still awaiting on a later
 * run can be reported as a failure rather than a wait.
 */
final class AwaitingFirstRenderRequestLog
{
    private static ?string $runId = null;

    public static function startNewRun(): void
    {
        self::$runId = null;
    }

    public function record(string $url): void
    {
        try {
            Cache::put($this->key($url), self::runId(), now()->addDays(7));
        } catch (Throwable) {
            // The log only sharpens a status message; losing it must not fail repair.
        }
    }

    public function requestedInEarlierRun(string $url): bool
    {
        try {
            $run = Cache::get($this->key($url));
        } catch (Throwable) {
            return false;
        }

        return is_string($run) && $run !== self::runId();
    }

    public function requested(string $url): bool
    {
        try {
            return Cache::has($this->key($url));
        } catch (Throwable) {
            return false;
        }
    }

    private static function runId(): string
    {
        return self::$runId ??= (string) Str::uuid();
    }

    private function key(string $url): string
    {
        return 'capell:frontend-optimizer:awaiting-requested:'
            . hash('sha256', $url . '|' . (string) resolve(CriticalCssReleaseFence::class)->workerReleaseIdentity());
    }
}
