<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;

final class EmptyRouteRenderShapeProvider implements RouteRenderShapeProvider
{
    public function shapes(): array
    {
        return [];
    }
}
