<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\FrontendResourceContextData;
use Capell\Frontend\Data\FrontendRuntimeManifestData;
use Capell\Frontend\Enums\RenderingStrategyEnum;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssCoverageAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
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
