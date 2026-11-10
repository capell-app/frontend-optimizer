<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Support\AwaitingFirstRenderRequestLog;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Capell\FrontendOptimizer\Support\PrivateRequestOrigin;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Renders URLs that only have retired-bundle profiles, one at a time within a
 * time budget, so the live profile and its artifact exist for the status run to
 * judge. URLs not yet requested go first.
 *
 * Targets go through the critical CSS generator's safe-target rules (enabled
 * registered site domains, no private addresses) and its private-origin
 * routing, so the request reaches this host's loopback origin. The HTML cache
 * bypass secret is only ever sent to that loopback origin, never follows a
 * redirect, and without both a private origin and a secret nothing is
 * requested, because a cached copy would not render anything.
 *
 * @method static int run(list<string> $urls)
 */
final class RequestAwaitingFirstRenderUrlsAction
{
    use AsFake;
    use AsObject;

    /** @param list<string> $urls */
    public function handle(array $urls): int
    {
        if (! $this->bypassConfigured()) {
            return 0;
        }

        $header = config('capell-html-cache.internal_bypass.header');
        $secret = config('capell-html-cache.internal_bypass.secret');

        if (! is_string($header) || ! is_string($secret)) {
            return 0;
        }

        $log = resolve(AwaitingFirstRenderRequestLog::class);
        $budget = config('capell-frontend-optimizer.awaiting_first_render.repair_time_budget_seconds', 900);
        $deadline = now()->getTimestamp() + (is_numeric($budget) ? max(0, (int) $budget) : 900);
        $timeout = config('capell-frontend-optimizer.awaiting_first_render.request_timeout_seconds', 10);
        $generator = resolve(PlaywrightCriticalCssGenerator::class);
        $requested = 0;

        usort($urls, static fn (string $left, string $right): int => (int) $log->requested($left) <=> (int) $log->requested($right));

        foreach ($urls as $url) {
            if (now()->getTimestamp() >= $deadline) {
                break;
            }

            try {
                $target = $generator->resolveSafeTarget($url);

                if (! isset($target['request_url'])) {
                    continue;
                }

                $log->record($url);
                $response = Http::timeout(is_numeric($timeout) ? max(1, (int) $timeout) : 10)
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders([...($target['headers'] ?? []), $header => $secret])
                    ->get($target['request_url']);

                if ($response->successful()) {
                    $requested++;
                }
            } catch (InvalidArgumentException) {
                // Not an enabled registered site domain or an allowed address: never request it.
                continue;
            } catch (Throwable $throwable) {
                report($throwable);
            }
        }

        return $requested;
    }

    public function bypassConfigured(): bool
    {
        $header = config('capell-html-cache.internal_bypass.header');
        $secret = config('capell-html-cache.internal_bypass.secret');

        return is_string($header) && $header !== '' && is_string($secret) && $secret !== ''
            && resolve(PrivateRequestOrigin::class)->value() !== null;
    }
}
