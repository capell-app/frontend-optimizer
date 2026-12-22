<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Listeners;

use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Illuminate\Contracts\Foundation\Application;

/**
 * A generator worker that exits after its idle time stays defunct until PHP asks
 * after it. A queue worker loops (about every few seconds when idle), so asking
 * here reaps it without waiting for the next generation.
 */
final readonly class ReapCriticalCssGeneratorWorker
{
    public function __construct(private Application $app) {}

    public function handle(): void
    {
        // A queue that never generated has no worker, and must not build a generator to find that out.
        if (! $this->app->resolved(CriticalCssGenerator::class)) {
            return;
        }

        $generator = $this->app->make(CriticalCssGenerator::class);

        if ($generator instanceof PlaywrightCriticalCssGenerator) {
            $generator->reapIdleWorker();
        }
    }
}
