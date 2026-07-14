<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Data\FrontendResourceContextData;
use Capell\Frontend\Data\FrontendRuntimeManifestData;
use Capell\Frontend\Enums\FrontendResourceKind;
use Capell\Frontend\Enums\FrontendResourcePlacement;
use Capell\Frontend\Enums\FrontendResourceSourceKind;
use Capell\Frontend\Enums\RenderingStrategyEnum;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CapellFrontendResourcePlanRenderer;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

it('builds an optimizer profile directly from the typed resource plan', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $plan = optimizerResourcePlan();
    $rendered = resolve(CapellFrontendResourcePlanRenderer::class)->render($plan, optimizerResourceContext());
    $profile = FrontendRenderProfile::query()->sole();

    expect($rendered->headHtml)->toContain('critical-css-navigation.js')
        ->and($rendered->bodyEndHtml)->toContain('runtime.js')
        ->and($rendered->headHtml . $rendered->bodyEndHtml)->not->toContain('capell-app/theme-foundation', ':runtime', ':style')
        ->and(data_get($profile->signature, 'context.frontend_resource_plan'))->toBe($plan->fingerprint)
        ->and(collect($profile->signature['assets'])->firstWhere('handle', 'capell-app/theme-foundation:style')['package_name'])
        ->toBe('capell-app/theme-foundation');
});

function optimizerResourceContext(): FrontendResourceContextData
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

function optimizerResourcePlan(): FrontendResourcePlanData
{
    $style = new ResolvedFrontendResourceData(
        token: str_repeat('a', 24),
        handle: 'capell-app/theme-foundation:style',
        package: 'capell-app/theme-foundation',
        kind: FrontendResourceKind::Style,
        url: 'https://example.test/theme.css',
        content: null,
        placement: FrontendResourcePlacement::Head,
        dependsOn: [],
        criticalCssEligible: true,
        executionMode: null,
        defer: false,
        async: false,
        sourceKind: FrontendResourceSourceKind::PublicPath,
    );
    $script = new ResolvedFrontendResourceData(
        token: str_repeat('b', 24),
        handle: 'capell-app/theme-foundation:runtime',
        package: 'capell-app/theme-foundation',
        kind: FrontendResourceKind::ModuleScript,
        url: 'https://example.test/runtime.js',
        content: null,
        placement: FrontendResourcePlacement::BodyEnd,
        dependsOn: [],
        criticalCssEligible: false,
        executionMode: null,
        defer: false,
        async: false,
        sourceKind: FrontendResourceSourceKind::PublicPath,
    );

    return new FrontendResourcePlanData([$style], [$script], [], [], [], [], [], hash('sha256', 'optimizer-test'));
}
