<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssCoverageAction;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Data\RouteRenderShapeData;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Support\ViteCssBundle;
use Capell\FrontendOptimizer\Tests\Fixtures\StaticRouteRenderShapeProvider;
use Capell\FrontendOptimizer\Tests\Fixtures\StaticViteCssBundle;
use Capell\Tests\Support\LaravelDefaultCache;
use Illuminate\Support\Facades\Cache;

it('selects one canonical public URL per render shape plus explicitly unique pages', function (): void {
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->site($site)->language($language)->create([
        'default' => true,
        'domain' => 'example.test',
        'path' => null,
        'scheme' => 'https',
        'status' => true,
    ]);
    $marketingLayout = Layout::factory()->site($site)->create();
    $articleLayout = Layout::factory()->site($site)->create([
        'containers' => [
            ['key' => 'main', 'widgets' => [['type' => 'article-body']]],
        ],
    ]);
    $home = Page::factory()->site($site)->layout($marketingLayout)->create();
    $pricing = Page::factory()->site($site)->layout($marketingLayout)->create([
        'meta' => ['frontend_optimizer' => ['canonical_critical_css' => true]],
    ]);
    $article = Page::factory()->site($site)->layout($articleLayout)->create();
    $unique = Page::factory()->site($site)->layout($marketingLayout)->create([
        'meta' => ['frontend_optimizer' => ['unique_critical_css' => true]],
    ]);
    $disabled = Page::factory()->site($site)->layout($articleLayout)->create([
        'meta' => ['frontend_optimizer' => ['disable_critical_css' => true]],
    ]);

    foreach ([
        [$home, '/'],
        [$pricing, '/pricing'],
        [$article, '/articles/first'],
        [$unique, '/campaign'],
        [$disabled, '/private'],
    ] as [$page, $url]) {
        PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => $url]);
    }

    $coverage = ResolveCriticalCssCoverageAction::run(
        new FrontendResourceContextData(
            page: $home,
            site: $site,
            language: $language,
            layout: $marketingLayout,
            theme: $theme,
            runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        ),
        OptimizationScope::Site,
        'https://example.test',
    );

    expect($coverage->urls)->toBe([
        'https://example.test/articles/first',
        'https://example.test/campaign',
        'https://example.test/pricing',
    ])->and($coverage->fingerprint)->toHaveCount(3);
});

it('covers a site that still has addresses of an uninstalled extension', function (): void {
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create(['domain' => 'example.test', 'scheme' => 'https']);
    $layout = Layout::factory()->site($site)->create();
    $home = Page::factory()->site($site)->layout($layout)->create();
    $leftBehind = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($home)->create(['url' => '/welcome']);
    $address = PageUrl::factory()->site($site)->language($language)->page($leftBehind)->create(['url' => '/blog/hello']);
    PageUrl::query()->whereKey($address->getKey())->update(['pageable_type' => 'record_of_an_uninstalled_extension']);

    $coverage = ResolveCriticalCssCoverageAction::run(
        new FrontendResourceContextData(
            page: $home,
            site: $site,
            language: $language,
            layout: $layout,
            theme: $theme,
            runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        ),
        OptimizationScope::Site,
        'https://example.test/welcome',
    );

    expect($coverage->urls)->toBe(['https://example.test/welcome']);
});

it('uses only the current URL outside site scope', function (): void {
    $context = new FrontendResourceContextData(
        page: null,
        site: null,
        language: null,
        layout: null,
        theme: null,
        runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );

    $coverage = ResolveCriticalCssCoverageAction::run($context, OptimizationScope::Layout, 'https://example.test/landing');

    expect($coverage->urls)->toBe(['https://example.test/landing'])
        ->and($coverage->fingerprint)->toBe([]);
});

it('merges registered route shapes into site coverage', function (): void {
    Cache::flush();
    config()->set('capell-frontend-optimizer.route_critical_css', true);
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create([
        'domain' => 'example.test',
        'scheme' => 'https',
    ]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/']);
    app()->instance(RouteRenderShapeProvider::class, new StaticRouteRenderShapeProvider([
        new RouteRenderShapeData(
            key: 'route:marketplace.browse',
            routeName: 'marketplace.browse',
            representativeUrls: ['https://example.test/marketplace/browse?kind=theme'],
            cssBundle: 'resources/css/marketplace.css',
        ),
    ]));

    $coverage = ResolveCriticalCssCoverageAction::run(
        new FrontendResourceContextData(
            page: $page,
            site: $site,
            language: $language,
            layout: $layout,
            theme: $theme,
            runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        ),
        OptimizationScope::Site,
        'https://example.test',
    );

    $routeFingerprint = collect($coverage->fingerprint)->firstWhere('render_shape', 'route:marketplace.browse');

    expect($coverage->urls)->toContain('https://example.test/marketplace/browse')
        ->and($routeFingerprint)->toMatchArray([
            'layout_id' => null,
            'pageable_id' => null,
            'pageable_type' => 'route',
            'render_shape' => 'route:marketplace.browse',
            'url' => 'https://example.test/marketplace/browse',
        ])
        ->and($routeFingerprint['route_signature'] ?? null)->toBeString();
});

it('invalidates a route signature when the built css bundle digest changes', function (): void {
    config()->set('capell-frontend-optimizer.route_critical_css', true);
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create([
        'domain' => 'example.test',
        'scheme' => 'https',
    ]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/']);
    app()->instance(RouteRenderShapeProvider::class, new StaticRouteRenderShapeProvider([
        new RouteRenderShapeData(
            key: 'route:marketplace.browse',
            routeName: 'marketplace.browse',
            representativeUrls: ['https://example.test/marketplace/browse'],
            cssBundle: 'resources/css/marketplace.css',
        ),
    ]));

    $signatureFor = function (string $digest) use ($page, $site, $language, $layout, $theme): ?string {
        Cache::flush();
        app()->instance(ViteCssBundle::class, new StaticViteCssBundle($digest));

        $coverage = ResolveCriticalCssCoverageAction::run(
            new FrontendResourceContextData(
                page: $page,
                site: $site,
                language: $language,
                layout: $layout,
                theme: $theme,
                runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
            ),
            OptimizationScope::Site,
            'https://example.test',
        );

        $fingerprint = collect($coverage->fingerprint)->firstWhere('render_shape', 'route:marketplace.browse');

        return is_array($fingerprint) && is_string($fingerprint['route_signature'] ?? null)
            ? $fingerprint['route_signature']
            : null;
    };

    $before = $signatureFor('aaaaaaaaaaaaaaaa');
    $after = $signatureFor('bbbbbbbbbbbbbbbb');
    $repeat = $signatureFor('aaaaaaaaaaaaaaaa');

    expect($before)->toBeString();
    expect($after)->toBeString();
    expect($after)->not->toBe($before);
    expect($repeat)->toBe($before);
});

it('does not resolve or fingerprint route coverage while route critical css is disabled', function (): void {
    Cache::flush();
    config()->set('capell-frontend-optimizer.route_critical_css', false);
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create([
        'domain' => 'example.test',
        'scheme' => 'https',
    ]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/']);
    app()->instance(RouteRenderShapeProvider::class, new StaticRouteRenderShapeProvider([
        new RouteRenderShapeData(
            key: 'route:marketplace.browse',
            routeName: 'marketplace.browse',
            representativeUrls: ['https://example.test/marketplace/browse'],
            cssBundle: 'resources/css/marketplace.css',
        ),
    ]));
    $context = new FrontendResourceContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: $layout,
        theme: $theme,
        runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );

    $withProvider = ResolveCriticalCssCoverageAction::run($context, OptimizationScope::Site, 'https://example.test');
    app()->instance(RouteRenderShapeProvider::class, new StaticRouteRenderShapeProvider([]));
    $withoutProvider = ResolveCriticalCssCoverageAction::run($context, OptimizationScope::Site, 'https://example.test');

    expect($withProvider->toArray())->toBe($withoutProvider->toArray())
        ->and($withProvider->urls)->not->toContain('https://example.test/marketplace/browse');
});

it('limits route coverage to active domains and paths owned by the current site', function (): void {
    Cache::flush();
    config()->set('capell-frontend-optimizer.route_critical_css', true);
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create([
        'domain' => 'shared.test',
        'path' => 'first-site',
        'scheme' => 'https',
        'status' => true,
    ]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/']);
    app()->instance(RouteRenderShapeProvider::class, new StaticRouteRenderShapeProvider([
        new RouteRenderShapeData(
            key: 'route:marketplace.browse',
            routeName: 'marketplace.browse',
            representativeUrls: [
                'https://shared.test/first-site/marketplace/browse',
                'https://shared.test/second-site/marketplace/browse',
                'https://other.test/marketplace/browse',
            ],
            cssBundle: 'resources/css/marketplace.css',
        ),
    ]));

    $coverage = ResolveCriticalCssCoverageAction::run(
        new FrontendResourceContextData(
            page: $page,
            site: $site,
            language: $language,
            layout: $layout,
            theme: $theme,
            runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        ),
        OptimizationScope::Site,
        'https://shared.test/first-site',
    );

    expect($coverage->urls)->toContain('https://shared.test/first-site/marketplace/browse')
        ->and($coverage->urls)->not->toContain('https://shared.test/second-site/marketplace/browse')
        ->not->toContain('https://other.test/marketplace/browse');
});

it('uses each page URL registered domain and caches site coverage', function (): void {
    Cache::flush();
    $english = Language::factory()->create();
    $french = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($english)->theme($theme)->create();
    SiteDomain::factory()->site($site)->language($english)->create([
        'default' => true,
        'domain' => 'example.test',
        'path' => 'en',
        'scheme' => 'https',
        'status' => true,
    ]);
    SiteDomain::factory()->site($site)->language($french)->create([
        'default' => false,
        'domain' => 'example.fr',
        'path' => null,
        'scheme' => 'https',
        'status' => true,
    ]);
    $layout = Layout::factory()->site($site)->create();
    $englishPage = Page::factory()->site($site)->layout($layout)->create();
    $frenchPage = Page::factory()->site($site)->layout($layout)->create([
        'meta' => ['frontend_optimizer' => ['unique_critical_css' => true]],
    ]);
    PageUrl::factory()->site($site)->language($english)->page($englishPage)->create(['url' => '/about']);
    PageUrl::factory()->site($site)->language($french)->page($frenchPage)->create(['url' => '/a-propos']);
    $context = new FrontendResourceContextData(
        page: $englishPage,
        site: $site,
        language: $english,
        layout: $layout,
        theme: $theme,
        runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );

    $first = ResolveCriticalCssCoverageAction::run($context, OptimizationScope::Site, 'https://example.test/en/about');
    PageUrl::query()->delete();
    $cached = ResolveCriticalCssCoverageAction::run($context, OptimizationScope::Site, 'https://example.test/en/about');

    expect($first->urls)->toBe([
        'https://example.fr/a-propos',
        'https://example.test/en/about',
    ])->and($cached->toArray())->toBe($first->toArray());
});

it('resolves site coverage again from a cache that keeps no objects', function (): void {
    LaravelDefaultCache::use();
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->site($site)->language($language)->create([
        'default' => true, 'domain' => 'example.test', 'path' => null, 'scheme' => 'https', 'status' => true,
    ]);
    $layout = Layout::factory()->site($site)->create();
    $home = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($home)->create(['url' => '/']);
    $resolve = fn (): mixed => ResolveCriticalCssCoverageAction::run(
        new FrontendResourceContextData(
            page: $home,
            site: $site,
            language: $language,
            layout: $layout,
            theme: null,
            runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        ),
        OptimizationScope::Site,
        'https://example.test',
    );

    $first = $resolve();

    expect($first->urls)->not->toBeEmpty()
        ->and($resolve())->toEqual($first);
});
