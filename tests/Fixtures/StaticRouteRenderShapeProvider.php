<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Fixtures;

use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Data\RouteRenderShapeData;

final readonly class StaticRouteRenderShapeProvider implements RouteRenderShapeProvider
{
    /** @param list<RouteRenderShapeData> $routeShapes */
    public function __construct(private array $routeShapes) {}

    public function shapes(): array
    {
        return $this->routeShapes;
    }
}
