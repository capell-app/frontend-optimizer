<?php

declare(strict_types=1);

use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Support\Security\CspHashSource;
use Capell\FrontendOptimizer\Actions\RenderRouteOptimizedAssetsAction;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Data\RouteRenderShapeData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\ViteCssBundle;
use Capell\FrontendOptimizer\Tests\Fixtures\FakeViteCssBundle;
use Capell\FrontendOptimizer\Tests\Fixtures\StaticRouteRenderShapeProvider;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend-optimizer.route_critical_css', true);
    config()->set('app.url', 'https://example.test');
    config()->set('queue.default', 'database');

    app()->instance(RouteRenderShapeProvider::class, new StaticRouteRenderShapeProvider([
        new RouteRenderShapeData(
            key: 'route:marketplace.browse',
            routeName: 'marketplace.browse',
            representativeUrls: ['https://example.test/marketplace/browse'],
            cssBundle: 'resources/css/marketplace.css',
            variants: ['theme_updated_at' => '2026-08-04T10:00:00Z'],
        ),
    ]));
    app()->instance(ViteCssBundle::class, new FakeViteCssBundle);
    routeOptimizerRequest('https://example.test/marketplace/browse?kind=theme');
});

it('returns byte-equivalent blocking Vite output when route optimization is disabled', function (): void {
    config()->set('capell-frontend-optimizer.route_critical_css', false);

    expect(RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css'))
        ->toBe('<link rel="stylesheet" href="https://example.test/build/assets/marketplace-abc123.css">')
        ->and(FrontendRenderProfile::query()->count())->toBe(0);
});

it('returns exact Vite output while the matched route artifact is unavailable', function (): void {
    $viteHtml = '<link rel="preload" as="style" href="https://example.test/build/assets/vendor.css" nonce="nonce-value">' . PHP_EOL
        . '<link rel="stylesheet" href="https://example.test/build/assets/marketplace.css" integrity="sha384-test" crossorigin="anonymous" data-turbo-track="reload">';
    app()->instance(ViteCssBundle::class, new FakeViteCssBundle(fallback: $viteHtml));

    expect(RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css'))->toBe($viteHtml)
        ->and(FrontendRenderProfile::query()->count())->toBe(1);
});

it('bypasses route profiles and preserves the Vite client output while Vite is hot', function (): void {
    $viteHtml = '<script type="module" src="http://localhost:5173/@vite/client"></script>' . PHP_EOL
        . '<link rel="stylesheet" href="http://localhost:5173/resources/css/marketplace.css">';
    app()->instance(ViteCssBundle::class, new FakeViteCssBundle(fallback: $viteHtml, hot: true));

    expect(RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css'))->toBe($viteHtml)
        ->and(FrontendRenderProfile::query()->count())->toBe(0);
});

it('falls back for authenticated requests without selecting or inlining a route profile', function (): void {
    $this->actingAs(User::factory()->create());

    $html = RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');

    expect($html)->toBe('<link rel="stylesheet" href="https://example.test/build/assets/marketplace-abc123.css">')
        ->and($html)->not->toContain('data-critical-css')->not->toContain('data-deferred-stylesheet')
        ->and(FrontendRenderProfile::query()->count())->toBe(0);
});

it('uses one route-name profile across query strings and fingerprints bundle host budget and variants', function (): void {
    RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');
    $first = FrontendRenderProfile::query()->sole();

    routeOptimizerRequest('https://example.test/marketplace/browse?kind=widget');
    RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');

    expect(FrontendRenderProfile::query()->count())->toBe(1)
        ->and(data_get($first->signature, 'context.route.bundle_digest'))->toBe('bundle-digest')
        ->and(data_get($first->signature, 'context.route.host'))->toBe('example.test')
        ->and(data_get($first->signature, 'context.route.variants.theme_updated_at'))->toBe('2026-08-04T10:00:00Z')
        ->and(data_get($first->signature, 'critical_css.max_inline_css_bytes'))->toBeInt();
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('renders inline critical css and defers the route stylesheet after artifact generation', function (): void {
    RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');
    $profile = FrontendRenderProfile::query()->sole();
    $artifact = FrontendCriticalCssArtifact::query()->sole();
    $path = 'capell/frontend-optimizer/critical-css/route-marketplace.css';
    $css = '.marketplace-hero { display: grid; }' . str_repeat('/* validated capture */', 16);
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/assets/marketplace-abc123.css'],
        'activated_stylesheet_paths' => ['/build/assets/marketplace-abc123.css'],
        'readable_stylesheet_paths' => ['/build/assets/marketplace-abc123.css'],
        'stylesheet_rule_count' => 10,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
    $artifact->forceFill([
        'critical_css_path' => $path,
        'generated_at' => now(),
        'status' => OptimizationStatus::Generated->value,
    ])->save();
    $profile->forceFill([
        'critical_css_path' => $path,
        'generated_at' => now(),
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    $html = RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');

    expect($html)->toContain('<style data-critical-css data-critical-css-digest=')
        ->and($html)->toContain('data-deferred-stylesheet')
        ->and($html)->toContain('<noscript><link rel="stylesheet"')
        // A hash-based CSP refuses inline event handlers, so the deferred stylesheet is applied by
        // one fixed inline script whose hash the CSP hash registry offers.
        ->and($html)->not->toContain('onload=')
        ->and(ResolveCspHashSourcesAction::run()->script)->toContain(CspHashSource::forContent(deferredStylesheetScriptBody((string) $html)))
        ->and($html)->not->toContain(PHP_EOL . '<link rel="stylesheet" href="https://example.test/build/assets/marketplace-abc123.css">');
});

it('retires stale route profiles by route and host without affecting another host', function (): void {
    RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');
    $staleProfile = FrontendRenderProfile::query()->sole();
    $staleArtifactId = $staleProfile->critical_css_artifact_id;

    routeOptimizerRequest('https://another.test/marketplace/browse');
    RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');
    $otherHostProfile = FrontendRenderProfile::query()
        ->where('id', '!=', $staleProfile->getKey())
        ->sole();

    routeOptimizerRequest('https://example.test/marketplace/browse');
    app()->instance(ViteCssBundle::class, new FakeViteCssBundle(assetDigest: 'changed-bundle-digest'));
    RenderRouteOptimizedAssetsAction::run('resources/css/marketplace.css');

    expect(FrontendRenderProfile::query()->whereKey($staleProfile->getKey())->exists())->toBeFalse()
        ->and(FrontendCriticalCssArtifact::query()->whereKey($staleArtifactId)->exists())->toBeFalse()
        ->and(FrontendRenderProfile::query()->whereKey($otherHostProfile->getKey())->exists())->toBeTrue()
        ->and(FrontendRenderProfile::query()->count())->toBe(2)
        ->and(FrontendCriticalCssArtifact::query()->count())->toBe(2);
});

function routeOptimizerRequest(string $url): void
{
    $request = Request::create($url);
    app()->instance('request', $request);
    app()->instance(Request::class, $request);

    $router = Mockery::mock(Router::class);
    $router->shouldReceive('currentRouteName')->andReturn('marketplace.browse');
    app()->instance(Router::class, $router);
}

function deferredStylesheetScriptBody(string $html): string
{
    preg_match('/<script data-deferred-stylesheets-runtime>(.*?)<\/script>/s', $html, $matches);

    return $matches[1] ?? '';
}
