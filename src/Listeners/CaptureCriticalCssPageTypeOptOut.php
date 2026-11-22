<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Listeners;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Frontend\Events\FrontendContextResolved;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Illuminate\Database\Eloquent\Model;

final class CaptureCriticalCssPageTypeOptOut
{
    public function handle(FrontendContextResolved $event): void
    {
        // Kept on the cached check, not Core package admission: this runs on every public
        // request, and a locked lifecycle read per page view would cost every visitor.
        if (! CapellCore::isPackageEnabled(FrontendOptimizerServiceProvider::$packageName)) {
            return;
        }

        $page = $event->context->page();

        if (! $page instanceof Model) {
            return;
        }

        if (! method_exists($page, 'blueprint')) {
            return;
        }

        $page->loadMissing('blueprint');

        $blueprint = $page->getRelation('blueprint');

        if (! $blueprint instanceof Blueprint) {
            return;
        }

        $event->context->setFrontendData(
            'frontend_optimizer.disable_critical_css',
            $blueprint->getMeta('frontend_optimizer.disable_critical_css') === true,
        );
    }
}
