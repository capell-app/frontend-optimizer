<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\FrontendOptimizer\Jobs\InvalidateFrontendOutputAfterCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class InvalidateGeneratedCriticalCssCacheAction
{
    use AsFake;
    use AsObject;

    public function handle(FrontendCriticalCssArtifact $artifact): void
    {
        if (app()->bound(CacheInvalidationRegistry::class)) {
            $registry = resolve(CacheInvalidationRegistry::class);

            if ($registry instanceof CacheInvalidationRegistry) {
                $registry->invalidateChangedModel($artifact);
            }
        }

        // Site-wide output changes once per batch of promotions, not once per artefact:
        // the job waits until generation is no longer in flight and invalidates once.
        if (app()->bound(FrontendOutputCacheInvalidator::class)) {
            InvalidateFrontendOutputAfterCriticalCssJob::dispatch(now()->getTimestamp());
        }
    }
}
