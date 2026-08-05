<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Data\RouteRenderShapeData;

final readonly class RouteRenderShapeMatcher
{
    public function __construct(private RouteRenderShapeProvider $provider) {}

    public function match(string $routeName, string $cssBundle, ?string $shapeKey = null): ?RouteRenderShapeData
    {
        foreach ($this->provider->shapes() as $shape) {
            if ($shape->routeName !== $routeName || $shape->cssBundle !== $cssBundle) {
                continue;
            }

            if ($shapeKey === null || $shape->key === $shapeKey) {
                return $shape;
            }
        }

        return null;
    }
}
