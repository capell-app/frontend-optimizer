<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static OptimizationScope run(?OptimizationScope $layoutScope = null, ?OptimizationScope $siteScope = null, ?OptimizationScope $pageScope = null)
 */
class ResolveOptimizationScopeAction
{
    use AsFake;
    use AsObject;

    public function handle(
        ?OptimizationScope $layoutScope = null,
        ?OptimizationScope $siteScope = null,
        ?OptimizationScope $pageScope = null,
    ): OptimizationScope {
        if ($pageScope instanceof OptimizationScope) {
            return $pageScope;
        }

        if ($layoutScope instanceof OptimizationScope) {
            return $layoutScope;
        }

        if ($siteScope instanceof OptimizationScope) {
            return $siteScope;
        }

        $configuredScope = config('capell-frontend-optimizer.scope', OptimizationScope::PageUrl->value);

        return is_string($configuredScope)
            ? OptimizationScope::tryFrom($configuredScope) ?? OptimizationScope::PageUrl
            : OptimizationScope::PageUrl;
    }
}
