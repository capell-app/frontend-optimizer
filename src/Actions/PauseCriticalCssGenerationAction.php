<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class PauseCriticalCssGenerationAction
{
    use AsFake;
    use AsObject;

    public function handle(int $seconds, string $token): bool
    {
        if ($seconds < 1 || $seconds > CriticalCssGenerationPause::MAX_SECONDS || trim($token) === '') {
            throw new InvalidArgumentException('A generation pause requires a non-empty token and a TTL between 1 and 86400 seconds.');
        }

        return Cache::lock(CriticalCssGenerationPause::CACHE_KEY . ':mutation', 10)
            ->block(5, function () use ($seconds, $token): bool {
                $owner = Cache::get(CriticalCssGenerationPause::CACHE_KEY);

                if ($owner !== null && $owner !== $token) {
                    return false;
                }

                return Cache::put(CriticalCssGenerationPause::CACHE_KEY, $token, $seconds);
            }) === true;
    }
}
