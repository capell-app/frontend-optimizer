<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

class InvalidateGeneratedCriticalCssCacheAction
{
    use AsAction;

    public function handle(FrontendCriticalCssArtifact $artifact): void
    {
        try {
            if (! app()->bound(CacheInvalidationRegistry::class)) {
                return;
            }

            $registry = resolve(CacheInvalidationRegistry::class);

            if (! $registry instanceof CacheInvalidationRegistry) {
                return;
            }

            $registry->invalidateChangedModel($artifact);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
