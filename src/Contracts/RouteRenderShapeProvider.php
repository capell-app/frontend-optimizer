<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Contracts;

use Capell\FrontendOptimizer\Data\RouteRenderShapeData;

interface RouteRenderShapeProvider
{
    /** @return list<RouteRenderShapeData> */
    public function shapes(): array;
}
