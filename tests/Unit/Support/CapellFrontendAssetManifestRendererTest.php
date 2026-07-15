<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\Assets\FrontendResourceHintData;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Data\FrontendResourceContextData;
use Capell\Frontend\Data\FrontendRuntimeManifestData;
use Capell\Frontend\Enums\CrossOrigin;
use Capell\Frontend\Enums\FetchPriority;
use Capell\Frontend\Enums\FrontendResourceHintAs;
use Capell\Frontend\Enums\FrontendResourceHintKind;
use Capell\Frontend\Enums\FrontendResourceKind;
use Capell\Frontend\Enums\FrontendResourcePlacement;
use Capell\Frontend\Enums\RenderingStrategyEnum;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CapellFrontendAssetManifestRenderer;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

it('converts a Capell manifest into a page URL scoped optimizer profile', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');
    config()->set('queue.default', 'database');

    $context = optimizerRendererContext();
    $manifest = optimizerRendererManifest();

    $html = resolve(CapellFrontendAssetManifestRenderer::class)->render($manifest, $context)->headHtml;

    $profile = FrontendRenderProfile::query()->sole();
    /** @var list<array{handle: string, critical_eligible?: bool, loading_strategy?: string, slot?: string}> $assets */
    $assets = $profile->signature['assets'];
    $runtimeAsset = collect($assets)->firstWhere('handle', 'theme-foundation:runtime');
    $firstAsset = collect($assets)->firstWhere('handle', 'theme-foundation:css');
    $signature = $profile->signature;
    throw_unless(is_array($signature), RuntimeException::class, 'Expected render profile signature.');
    $signatureContext = $signature['context'] ?? null;
    throw_unless(is_array($signatureContext), RuntimeException::class, 'Expected render profile context signature.');
    $signatureLayout = $signatureContext['layout'] ?? null;
    $signaturePage = $signatureContext['page'] ?? null;
    $signatureSite = $signatureContext['site'] ?? null;
    $signatureTheme = $signatureContext['theme'] ?? null;
    throw_unless(is_array($signatureLayout), RuntimeException::class, 'Expected render profile layout signature.');
    throw_unless(is_array($signaturePage), RuntimeException::class, 'Expected render profile page signature.');
    throw_unless(is_array($signatureSite), RuntimeException::class, 'Expected render profile site signature.');
    throw_unless(is_array($signatureTheme), RuntimeException::class, 'Expected render profile theme signature.');

    expect($firstAsset)->toBeArray()->toHaveKeys(['critical_eligible', 'loading_strategy', 'slot']);
    expect($runtimeAsset)->not->toBeNull();

    assert(is_array($firstAsset) && isset($firstAsset['critical_eligible'], $firstAsset['loading_strategy'], $firstAsset['slot']));
    assert(is_array($runtimeAsset) && isset($runtimeAsset['loading_strategy']));

    expect($html)
        ->toContain('<link rel="stylesheet" href="http://localhost/build/resources/css/capell/frontend.css">')
        ->toContain('<link rel="stylesheet" href="http://localhost/vendor/capell/themes/static.css">')
        ->toContain('critical-css-navigation.js')
        ->toContain('capell-theme-foundation')
        ->toContain('capell-frontend.js')
        ->not->toContain('capell-app/theme-foundation')
        ->and($profile->scope)->toBe('page_url')
        ->and($profile->label)->toBe($context->layout?->key . ' / ' . $context->theme?->key)
        ->and($signatureContext)->toHaveKeys(['page', 'layout', 'url'])
        ->and($signatureLayout['id'])->toBe($context->layout?->getKey())
        ->and($signaturePage['id'])->toBe($context->page?->getKey())
        ->and($signatureSite['id'])->toBe($context->site?->getKey())
        ->and($signatureTheme['id'])->toBe($context->theme?->getKey())
        ->and($firstAsset['handle'])->toBe('theme-foundation:css')
        ->and($firstAsset['critical_eligible'])->toBeTrue()
        ->and($firstAsset['loading_strategy'])->toBe('deferred')
        ->and($firstAsset['slot'])->toBe('above_fold')
        ->and($runtimeAsset['loading_strategy'])->toBe('deferred');

    Bus::assertDispatched(GenerateCriticalCssJob::class);
});

it('inlines generated critical css and defers the full Foundation stylesheet', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');

    $context = optimizerRendererContext();
    $manifest = optimizerRendererManifest();

    resolve(CapellFrontendAssetManifestRenderer::class)->render($manifest, $context);

    $profile = FrontendRenderProfile::query()->sole();
    $artifact = $profile->criticalCssArtifact;
    throw_unless($artifact instanceof FrontendCriticalCssArtifact, RuntimeException::class, 'Expected critical CSS artifact.');
    $artifact->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/foundation.css',
        'status' => 'generated',
    ])->save();

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/foundation.css', '.hero { display: grid; }');

    $html = resolve(CapellFrontendAssetManifestRenderer::class)->render($manifest, $context)->headHtml;

    expect($html)
        ->toContain('<style data-critical-css="' . $artifact->hash . '">body { margin: 0; }' . PHP_EOL . '.hero { display: grid; }</style>')
        ->toContain('<link rel="stylesheet" href="http://localhost/build/resources/css/capell/frontend.css" media="print" data-deferred-stylesheet onload="this.media=\'all\'">')
        ->toContain('<noscript><link rel="stylesheet" href="http://localhost/build/resources/css/capell/frontend.css"></noscript>')
        ->not->toContain('editor')
        ->not->toContain('signed');
});

it('uses typed resource metadata for critical eligibility and javascript loading', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');
    config()->set('queue.default', 'database');

    $context = optimizerRendererContext();
    $manifest = optimizerResourcePlan([
        optimizerResolvedResource('theme-liquid-glass:css', 'capell-app/theme-liquid-glass', FrontendResourceKind::Style, 'http://localhost/vendor/theme-liquid-glass/frontend.css', criticalCssEligible: true),
        optimizerResolvedResource('theme-liquid-glass:runtime', 'capell-app/theme-liquid-glass', FrontendResourceKind::ClassicScript, 'http://localhost/vendor/theme-liquid-glass/runtime.js'),
    ]);

    $html = resolve(CapellFrontendAssetManifestRenderer::class)->render($manifest, $context)->headHtml;

    $profile = FrontendRenderProfile::query()->sole();
    /** @var list<array{handle: string, critical_eligible?: bool, loading_strategy?: string, package_name?: string}> $assets */
    $assets = $profile->signature['assets'];
    $stylesheet = collect($assets)->firstWhere('handle', 'theme-liquid-glass:css');
    $runtime = collect($assets)->firstWhere('handle', 'theme-liquid-glass:runtime');

    expect($stylesheet)
        ->toBeArray()
        ->and($stylesheet['critical_eligible'] ?? null)->toBeTrue()
        ->and($stylesheet['loading_strategy'] ?? null)->toBe('deferred')
        ->and($stylesheet['package_name'] ?? null)->toBe('capell-app/theme-liquid-glass')
        ->and($runtime)->toBeArray()
        ->and($runtime['loading_strategy'] ?? null)->toBe('deferred')
        ->and($runtime['package_name'] ?? null)->toBe('capell-app/theme-liquid-glass')
        ->and($html)->toContain('critical-css-navigation.js');

    Bus::assertDispatched(GenerateCriticalCssJob::class);
});

it('renders manifest preload resource hints through the optimizer profile', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');
    config()->set('queue.default', 'database');

    $context = optimizerRendererContext();
    $manifest = optimizerResourcePlan(
        [optimizerResolvedResource('theme-foundation:css', 'capell-app/theme-foundation', FrontendResourceKind::Style, 'http://localhost/build/resources/css/capell/frontend.css', criticalCssEligible: true)],
        [
            new FrontendResourceHintData(FrontendResourceHintKind::Preload, 'http://localhost/vendor/fonts/inter.woff2', FrontendResourceHintAs::Font, 'font/woff2', CrossOrigin::Anonymous),
            new FrontendResourceHintData(FrontendResourceHintKind::Preload, 'http://localhost/images/hero.webp', FrontendResourceHintAs::Image, fetchPriority: FetchPriority::High),
        ],
    );

    $html = resolve(CapellFrontendAssetManifestRenderer::class)->render($manifest, $context)->headHtml;
    $profile = FrontendRenderProfile::query()->sole();

    expect($profile->signature['resource_hints'])->toBe([
        [
            'as' => 'font',
            'crossorigin' => 'anonymous',
            'href' => 'http://localhost/vendor/fonts/inter.woff2',
            'rel' => 'preload',
            'type' => 'font/woff2',
        ],
        [
            'as' => 'image',
            'fetchpriority' => 'high',
            'href' => 'http://localhost/images/hero.webp',
            'rel' => 'preload',
        ],
    ])
        ->and($html)->toContain('<link rel="preload" href="http://localhost/vendor/fonts/inter.woff2" as="font" type="font/woff2" crossorigin="anonymous">')
        ->and($html)->toContain('<link rel="preload" href="http://localhost/images/hero.webp" as="image" fetchpriority="high">');
});

it('reuses the profile hash for equivalent layout and theme asset graphs', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');

    $context = optimizerRendererContext();
    $manifest = optimizerRendererManifest();
    $renderer = resolve(CapellFrontendAssetManifestRenderer::class);

    $renderer->render($manifest, $context);

    $firstHash = FrontendRenderProfile::query()->sole()->hash;

    $renderer->render($manifest, $context);
    $secondHash = FrontendRenderProfile::query()->sole()->hash;

    expect($secondHash)->toBe($firstHash)
        ->and(FrontendRenderProfile::query()->count())->toBe(1);
});

it('preserves inline head resources and body-end resources without duplication', function (): void {
    Storage::fake('local');
    Bus::fake();

    $plan = new FrontendResourcePlanData(
        headResources: [
            optimizerResolvedResource('theme-foundation:css', 'capell-app/theme-foundation', FrontendResourceKind::Style, 'http://localhost/theme.css', criticalCssEligible: true),
            new ResolvedFrontendResourceData(
                token: 'capell-app/test:inline',
                handle: 'capell-app/test:inline',
                package: 'capell-app/theme-foundation',
                kind: FrontendResourceKind::InlineStyle,
                url: null,
                content: '.inline-safe { display: block; }',
                placement: FrontendResourcePlacement::Head,
                dependsOn: [],
                criticalCssEligible: false,
                executionMode: null,
                defer: false,
                async: false,
            ),
        ],
        bodyEndResources: [
            new ResolvedFrontendResourceData(
                token: 'capell-app/test:body',
                handle: 'capell-app/test:body',
                package: 'capell-app/theme-foundation',
                kind: FrontendResourceKind::ClassicScript,
                url: 'http://localhost/body.js',
                content: null,
                placement: FrontendResourcePlacement::BodyEnd,
                dependsOn: [],
                criticalCssEligible: false,
                executionMode: null,
                defer: true,
                async: false,
            ),
        ],
        lazyActivationGraphs: [],
        hints: [],
        aliases: [],
        diagnostics: [],
        cspOrigins: [],
        fingerprint: hash('sha256', 'preserve-plan'),
    );

    $rendered = resolve(CapellFrontendAssetManifestRenderer::class)->render($plan, optimizerRendererContext());

    expect($rendered->headHtml)->toContain('.inline-safe { display: block; }')
        ->not->toContain('body.js')
        ->and($rendered->bodyEndHtml)->toContain('body.js')
        ->and(substr_count($rendered->bodyEndHtml, 'body.js'))->toBe(1);
});

it('resolves page layout and site scope overrides from model metadata', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');
    config()->set('queue.default', 'database');
    config()->set('capell-frontend-optimizer.scope', OptimizationScope::RenderProfile->value);

    $context = optimizerRendererContext();
    $context->site?->forceFill([
        'meta' => ['frontend_optimizer' => ['profile_scope' => OptimizationScope::Site->value]],
    ])->save();
    $context->layout?->forceFill([
        'meta' => ['frontend_optimizer' => ['profile_scope' => OptimizationScope::Layout->value]],
    ])->save();
    $context->page?->forceFill([
        'meta' => ['frontend_optimizer' => ['profile_scope' => OptimizationScope::PageUrl->value]],
    ])->save();

    resolve(CapellFrontendAssetManifestRenderer::class)->render(optimizerRendererManifest(), $context);

    $profile = FrontendRenderProfile::query()->sole();

    expect($profile->scope)->toBe(OptimizationScope::PageUrl->value)
        ->and(data_get($profile->signature, 'context.url'))->toBe('http://localhost');
});

function optimizerRendererContext(): FrontendResourceContextData
{
    $language = Language::factory()->create();
    $theme = Theme::factory()->create(['key' => 'default']);
    $site = Site::factory()->language($language)->theme($theme)->create();
    $layout = Layout::factory()->site($site)->create(['key' => 'standard']);
    $page = Page::factory()->site($site)->layout($layout)->create();

    return new FrontendResourceContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: $layout,
        theme: $theme,
        runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
}

function optimizerRendererManifest(): FrontendResourcePlanData
{
    return optimizerResourcePlan([
        optimizerResolvedResource('theme-foundation:css', 'capell-app/theme-foundation', FrontendResourceKind::Style, 'http://localhost/build/resources/css/capell/frontend.css', criticalCssEligible: true),
        optimizerResolvedResource('theme-meta:static', 'capell-app/theme-foundation', FrontendResourceKind::Style, 'http://localhost/vendor/capell/themes/static.css'),
        optimizerResolvedResource('theme-foundation:runtime', 'capell-app/theme-foundation', FrontendResourceKind::ClassicScript, 'http://localhost/vendor/capell-theme-foundation/resources/js/capell-frontend.js'),
    ]);
}

/**
 * @param  array<int, ResolvedFrontendResourceData>  $headResources
 * @param  array<int, FrontendResourceHintData>  $hints
 */
function optimizerResourcePlan(array $headResources, array $hints = []): FrontendResourcePlanData
{
    return new FrontendResourcePlanData($headResources, [], [], $hints, [], [], [], hash('sha256', serialize([$headResources, $hints])));
}

function optimizerResolvedResource(
    string $handle,
    string $package,
    FrontendResourceKind $kind,
    string $url,
    bool $criticalCssEligible = false,
): ResolvedFrontendResourceData {
    return new ResolvedFrontendResourceData(
        token: $handle,
        handle: $handle,
        package: $package,
        kind: $kind,
        url: $url,
        content: null,
        placement: FrontendResourcePlacement::Head,
        dependsOn: [],
        criticalCssEligible: $criticalCssEligible,
        executionMode: null,
        defer: $kind->isScript(),
        async: false,
    );
}
