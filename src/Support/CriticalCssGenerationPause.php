<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Support\Facades\Cache;

final class CriticalCssGenerationPause
{
    public const string CACHE_KEY = 'capell-frontend-optimizer:generation-pause';

    public const int MAX_SECONDS = 86400;

    public function isPaused(): bool
    {
        return is_string(Cache::get(self::CACHE_KEY));
    }
}
