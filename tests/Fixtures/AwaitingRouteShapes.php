<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Fixtures;

use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Data\RouteRenderShapeData;
use Override;

final class AwaitingRouteShapes implements RouteRenderShapeProvider
{
    /** @var list<string> */
    private array $urls = [];

    public function declare(string $url): void
    {
        $this->urls[] = $url;
    }

    #[Override]
    public function shapes(): array
    {
        return $this->urls === [] ? [] : [new RouteRenderShapeData('route:declared', 'declared', $this->urls, 'resources/css/app.css')];
    }
}
