<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\View\Components;

use Capell\FrontendOptimizer\Actions\RenderRouteOptimizedAssetsAction;
use Closure;
use Illuminate\View\Component;

final class OptimizedAssets extends Component
{
    public function __construct(
        public readonly string $bundle,
        public readonly ?string $shape = null,
    ) {}

    public function render(): Closure
    {
        return fn (): string => RenderRouteOptimizedAssetsAction::run($this->bundle, $this->shape);
    }
}
