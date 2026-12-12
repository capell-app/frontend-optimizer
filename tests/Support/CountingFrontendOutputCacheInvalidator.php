<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Support;

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Closure;
use Override;

/** Counts site-wide output invalidations; the HTML cache behind the contract is not under test here. */
final class CountingFrontendOutputCacheInvalidator implements FrontendOutputCacheInvalidator
{
    public int $invalidations = 0;

    /** @param  (Closure(): mixed)|null  $during  Runs inside each invalidation, as a concurrent promotion would. */
    public function __construct(private readonly ?Closure $during = null) {}

    #[Override]
    public function invalidateAll(): void
    {
        $this->invalidations++;

        if ($this->during instanceof Closure) {
            ($this->during)();
        }
    }
}
