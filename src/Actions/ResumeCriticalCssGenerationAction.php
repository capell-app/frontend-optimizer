<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResumeCriticalCssGenerationAction
{
    use AsFake;
    use AsObject;

    public function handle(string $token): bool
    {
        if (trim($token) === '') {
            throw new InvalidArgumentException('Resuming generation requires a non-empty owner token.');
        }

        // Serialise ownership checks with pause/renewal, so an old deploy
        // cannot clear a newer owner's pause between reading and deleting it.
        return Cache::lock(CriticalCssGenerationPause::CACHE_KEY . ':mutation', 10)
            ->block(5, static function () use ($token): bool {
                if (Cache::get(CriticalCssGenerationPause::CACHE_KEY) !== $token) {
                    return false;
                }

                return Cache::forget(CriticalCssGenerationPause::CACHE_KEY);
            }) === true;
    }
}
