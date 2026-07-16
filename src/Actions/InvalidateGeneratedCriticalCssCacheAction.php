<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

class InvalidateGeneratedCriticalCssCacheAction
{
    use AsFake;
    use AsObject;

    public function handle(FrontendCriticalCssArtifact $artifact): void
    {
        try {
            if (app()->bound(CacheInvalidationRegistry::class)) {
                $registry = resolve(CacheInvalidationRegistry::class);

                if ($registry instanceof CacheInvalidationRegistry) {
                    $registry->invalidateChangedModel($artifact);
                }
            }

            if (app()->bound(FrontendOutputCacheInvalidator::class)) {
                resolve(FrontendOutputCacheInvalidator::class)->invalidateAll();
            }
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
