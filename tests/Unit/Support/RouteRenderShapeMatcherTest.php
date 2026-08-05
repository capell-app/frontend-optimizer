<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Data\RouteRenderShapeData;
use Capell\FrontendOptimizer\Support\RouteRenderShapeMatcher;
use Capell\FrontendOptimizer\Tests\Fixtures\StaticRouteRenderShapeProvider;

it('matches route profiles by route name and optional shape key', function (): void {
    $browse = new RouteRenderShapeData(
        key: 'route:marketplace.browse',
        routeName: 'marketplace.browse',
        representativeUrls: ['https://example.test/marketplace/browse'],
        cssBundle: 'resources/css/marketplace.css',
    );
    $theme = new RouteRenderShapeData(
        key: 'route:marketplace.extensions.show:theme',
        routeName: 'marketplace.extensions.show',
        representativeUrls: ['https://example.test/marketplace/themes/foundation'],
        cssBundle: 'resources/css/marketplace.css',
        variants: ['theme_updated_at' => '2026-08-04T10:00:00Z'],
    );
    $matcher = new RouteRenderShapeMatcher(new StaticRouteRenderShapeProvider([$browse, $theme]));

    expect($matcher->match('marketplace.browse', 'resources/css/marketplace.css'))->toBe($browse)
        ->and($matcher->match(
            'marketplace.extensions.show',
            'resources/css/marketplace.css',
            'route:marketplace.extensions.show:theme',
        ))->toBe($theme)
        ->and($matcher->match('marketplace.browse', 'resources/css/app.css'))->toBeNull();
});
