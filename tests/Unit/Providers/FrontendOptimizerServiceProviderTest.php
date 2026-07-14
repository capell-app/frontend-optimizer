<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\LayoutSchemaExtender;
use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Frontend\Contracts\FrontendAssetManifestRenderer;
use Capell\Frontend\Data\CacheInvalidationRule;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerLayoutSchemaExtender;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerPageSchemaExtender;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerSiteSchemaExtender;
use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CapellFrontendAssetManifestRenderer;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;

it('binds the required playwright generator', function (): void {
    expect(resolve(CriticalCssGenerator::class))->toBeInstanceOf(PlaywrightCriticalCssGenerator::class);
});

it('binds the Capell frontend asset manifest renderer when installed', function (): void {
    expect(resolve(FrontendAssetManifestRenderer::class))->toBeInstanceOf(CapellFrontendAssetManifestRenderer::class);
});

it('exposes frontend optimizer settings defaults', function (): void {
    $settings = new FrontendOptimizerSettings;

    expect($settings->enable_critical_css)->toBeTrue()
        ->and($settings->automatic_generation)->toBeTrue()
        ->and($settings->profile_scope)->toBe('page_url')
        ->and($settings->viewports)->toBe(['390x844', '768x1024', '1440x900'])
        ->and(FrontendOptimizerSettings::group())->toBe('frontend_optimizer');
});

it('registers frontend optimizer settings and extension settings surface', function (): void {
    $settingsRegistry = resolve(SettingsSchemaRegistry::class);

    expect($settingsRegistry->getSettingsClass(FrontendOptimizerSettings::group()))
        ->toBe(FrontendOptimizerSettings::class)
        ->and($settingsRegistry->getSchemas(FrontendOptimizerSettings::group()))
        ->toContain(FrontendOptimizerSettingsSchema::class);

    $surfaces = resolve(ExtensionManagementSurfaceRegistry::class)
        ->surfacesForPackage(FrontendOptimizerServiceProvider::$packageName);

    expect($surfaces[0]->settingsGroup ?? null)->toBe(FrontendOptimizerSettings::group());
});

it('registers render profiles as frontend cache invalidation dependencies', function (): void {
    $plan = resolve(CacheInvalidationRegistry::class)->planForModel(FrontendRenderProfile::class);

    expect(collect($plan->rules)->contains(
        fn (CacheInvalidationRule $rule): bool => $rule->kind === CacheInvalidationRule::KIND_FLUSH_FRONTEND_TAG,
    ))->toBeTrue();
});

it('registers inherited critical css controls on site, layout, and page editors', function (): void {
    expect(iterator_to_array(app()->tagged(PageSchemaExtender::TAG)))
        ->toContainEqual(resolve(FrontendOptimizerPageSchemaExtender::class))
        ->and(iterator_to_array(app()->tagged(LayoutSchemaExtender::TAG)))
        ->toContainEqual(resolve(FrontendOptimizerLayoutSchemaExtender::class))
        ->and(iterator_to_array(app()->tagged(SiteSchemaExtender::TAG)))
        ->toContainEqual(resolve(FrontendOptimizerSiteSchemaExtender::class));
});
