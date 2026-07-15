<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Data\FrontendContext;
use Capell\Frontend\Data\FrontendRuntimeManifestData;
use Capell\Frontend\Enums\FrontendResourceKind;
use Capell\Frontend\Enums\FrontendResourcePlacement;
use Capell\Frontend\Enums\RenderingStrategyEnum;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\CapellFrontendContext;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

it('keeps optimized public head output safe for anonymous and non-admin visitors', function (bool $signedIn): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('capell-frontend.asset_build_tool', 'public');
    config()->set('queue.default', 'database');

    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $runtimeManifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $assetManifest = frontendOptimizerPublicHeadAssetManifest($runtimeManifest);

    frontendOptimizerSetPublicHeadContext($runtimeManifest, $assetManifest);

    Blade::render('<x-capell::app.head :livewire-enabled="false" />');

    $profile = FrontendRenderProfile::query()->sole();
    $artifact = $profile->criticalCssArtifact()->firstOrFail();
    $artifact->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/public-head.css',
        'generated_at' => now(),
        'status' => 'generated',
    ])->save();
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/public-head.css',
        'generated_at' => now(),
        'status' => 'generated',
    ])->save();

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/public-head.css', '.hero { display: grid; }');

    $html = Blade::render('<x-capell::app.head :livewire-enabled="false" />');

    expect($html)
        ->toContain('data-critical-css')
        ->toContain('/vendor/capell-frontend-optimizer/critical-css-navigation.js')
        ->toContain('theme.css')
        ->toContain('critical-css-navigation.js')
        ->not->toContain($profile->hash)
        ->not->toContain('frontend_render_profiles')
        ->not->toContain('profile_hash')
        ->not->toContain('render_profile_id')
        ->not->toContain('frontend_optimizer')
        ->not->toContain('capell-app/theme-foundation')
        ->not->toContain('/admin')
        ->not->toContain('signed')
        ->not->toContain('editor')
        ->not->toContain('wire:snapshot')
        ->not->toContain('documentable_id')
        ->not->toContain('model_id')
        ->not->toContain('field_path');
})->with([
    'anonymous visitor' => [false],
    'signed in non-admin visitor' => [true],
]);

function frontendOptimizerPublicHeadAssetManifest(FrontendRuntimeManifestData $runtimeManifest): FrontendResourcePlanData
{
    return new FrontendResourcePlanData(
        headResources: [
            frontendOptimizerPublicResource('theme-foundation:css', FrontendResourceKind::Style, 'http://localhost/theme.css', true),
            frontendOptimizerPublicResource('theme-foundation:runtime', FrontendResourceKind::ClassicScript, 'http://localhost/runtime.js'),
        ],
        bodyEndResources: [],
        lazyActivationGraphs: [],
        hints: [],
        aliases: [],
        diagnostics: [],
        cspOrigins: [],
        fingerprint: hash('sha256', $runtimeManifest->renderingStrategy->value),
    );
}

function frontendOptimizerSetPublicHeadContext(
    FrontendRuntimeManifestData $runtimeManifest,
    FrontendResourcePlanData $assetManifest,
): void {
    $language = Language::factory()->createOne();
    $theme = Theme::factory()->create(['key' => 'default']);
    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations($language, ['title' => 'Public Site'])
        ->create();
    $layout = Layout::factory()->site($site)->create(['key' => 'public-layout']);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Public Page'])
        ->create();

    $site->load(['language', 'siteDomains', 'translation']);
    $site->setRelation('siteDomain', $site->siteDomains->firstWhere('default', true));
    $page->load(['pageUrls.language', 'translation']);
    $page->pageUrls->each(function (PageUrl $pageUrl) use ($site): void {
        $pageUrl->setRelation(
            'siteDomain',
            $site->siteDomains->firstWhere('language_id', $pageUrl->language_id),
        );
    });
    $page->setRelation('pageUrl', $page->pageUrls->first());

    app()->instance(CapellFrontendContext::class, new CapellFrontendContext(new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $layout,
        theme: $theme,
        params: [
            'resourcePlan' => $assetManifest,
            'runtimeManifest' => $runtimeManifest,
        ],
        slug: null,
    )));
    Frontend::clearResolvedInstance(CapellFrontendContext::class);
}

function frontendOptimizerPublicResource(
    string $handle,
    FrontendResourceKind $kind,
    string $url,
    bool $criticalCssEligible = false,
): ResolvedFrontendResourceData {
    return new ResolvedFrontendResourceData(
        token: $handle,
        handle: $handle,
        package: 'capell-app/theme-foundation',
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
