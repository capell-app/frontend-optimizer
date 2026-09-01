<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\LayoutSchemaExtender;
use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Enums\AdminSurfaceContributionType;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Configurators\Blueprints\PageBlueprintConfigurator;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Data\CacheInvalidationRule;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Filament\Configurators\Types\FrontendOptimizerPageTypeConfigurator;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerLayoutSchemaExtender;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerPageSchemaExtender;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerSiteSchemaExtender;
use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CapellFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Filament\Events\ServingFilament;
use Filament\Facades\Filament;
use Filament\Panel;
use Spatie\LaravelPackageTools\Package;

it('registers the canonical migration filenames', function (): void {
    $package = new Package;

    new FrontendOptimizerServiceProvider(app())->configurePackage($package);

    expect($package->migrationFileNames)->toBe([
        '2026_05_10_190851_01_create_frontend_optimizer_tables',
        '2026_07_10_000002_encrypt_frontend_optimizer_run_messages',
        '2026_07_13_000001_create_frontend_critical_css_artifacts_table',
        '2026_07_22_000001_add_recovery_state_to_frontend_critical_css_artifacts',
        '2026_07_26_000001_add_recovery_generator_fingerprint_to_frontend_critical_css_artifacts',
    ]);

    foreach ($package->migrationFileNames as $migrationFileName) {
        expect(dirname(__DIR__, 3) . "/database/migrations/{$migrationFileName}.php")->toBeFile();
    }
});

it('binds the required playwright generator', function (): void {
    expect(resolve(CriticalCssGenerator::class))->toBeInstanceOf(PlaywrightCriticalCssGenerator::class);
});

it('binds an empty route render shape provider by default', function (): void {
    expect(resolve(RouteRenderShapeProvider::class)->shapes())->toBe([]);
});

it('binds the Capell frontend asset manifest renderer when installed', function (): void {
    expect(app()->get(FrontendResourcePlanRenderer::class))->toBeInstanceOf(CapellFrontendResourcePlanRenderer::class);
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
        fn (CacheInvalidationRule $rule): bool => $rule->kind === CacheInvalidationRule::KIND_INVALIDATE_PATTERN
            && $rule->cacheKey === 'frontend-optimizer-*',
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

it('defers the page blueprint replacement until the admin panel is serving', function (): void {
    $registry = CapellAdmin::getAdminSurfaceRegistry();
    app()->instance(AdminSurfaceContributionRegistry::class, $registry);
    $registry->clear();

    $key = sprintf(
        'configurator:%s:%s',
        ConfiguratorTypeEnum::Blueprint->value,
        FrontendOptimizerPageTypeConfigurator::getKey(),
    );

    // Application boot completes before the panel is materialised. The
    // provider must therefore not require the canonical contribution here.
    expect($registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null)
        ->toBeNull();

    $panel = new AdminPanelProvider(app())->panel(Panel::make());

    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();
    expect(Filament::getCurrentPanel())->toBe($panel)
        ->and($panel->hasPlugin(CapellAdminPlugin::ID))->toBeTrue();

    $canonical = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

    expect($canonical)
        ->toBeInstanceOf(AdminSurfaceContributionData::class);

    if (! $canonical instanceof AdminSurfaceContributionData) {
        throw new LogicException('Expected the canonical Page configurator contribution.');
    }

    expect($canonical->class)->toBe(PageBlueprintConfigurator::class);
    event(new ServingFilament);

    $contribution = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

    expect($contribution)
        ->toBeInstanceOf(AdminSurfaceContributionData::class);

    if (! $contribution instanceof AdminSurfaceContributionData) {
        throw new LogicException('Expected the Frontend Optimizer configurator contribution.');
    }

    expect($contribution->class)->toBe(FrontendOptimizerPageTypeConfigurator::class)
        ->and($contribution->owner)->toBe(FrontendOptimizerServiceProvider::$packageName)
        ->and($contribution->source)->toBe(FrontendOptimizerServiceProvider::class);

    expect($registry->configuratorsForGroup(ConfiguratorTypeEnum::Blueprint->value))
        ->toHaveKey(PageBlueprintConfigurator::getKey(), FrontendOptimizerPageTypeConfigurator::class);
});

it('does not replace the page blueprint for a non-Capell panel', function (): void {
    $registry = CapellAdmin::getAdminSurfaceRegistry();
    app()->instance(AdminSurfaceContributionRegistry::class, $registry);
    $registry->clear();

    $key = sprintf(
        'configurator:%s:%s',
        ConfiguratorTypeEnum::Blueprint->value,
        FrontendOptimizerPageTypeConfigurator::getKey(),
    );

    $capellPanel = new AdminPanelProvider(app())->panel(Panel::make());

    Filament::registerPanel($capellPanel);
    Filament::setCurrentPanel($capellPanel);
    Filament::bootCurrentPanel();

    $canonical = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

    expect($canonical)
        ->toBeInstanceOf(AdminSurfaceContributionData::class);

    if (! $canonical instanceof AdminSurfaceContributionData) {
        throw new LogicException('Expected the canonical Page configurator contribution.');
    }

    expect($canonical->class)->toBe(PageBlueprintConfigurator::class);

    $nonCapellPanel = Panel::make()->id('non-capell-panel');
    Filament::registerPanel($nonCapellPanel);
    Filament::setCurrentPanel($nonCapellPanel);

    expect($nonCapellPanel->hasPlugin(CapellAdminPlugin::ID))->toBeFalse();
    event(new ServingFilament);

    $afterServing = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

    expect($afterServing)
        ->toBeInstanceOf(AdminSurfaceContributionData::class);

    if (! $afterServing instanceof AdminSurfaceContributionData) {
        throw new LogicException('Expected the canonical Page configurator contribution to remain registered.');
    }

    expect($afterServing->class)->toBe($canonical->class)
        ->and($afterServing->owner)->toBe($canonical->owner)
        ->and($afterServing->source)->toBe($canonical->source);
});

it('keeps the page blueprint replacement stable across repeated admin serving events', function (): void {
    $registry = CapellAdmin::getAdminSurfaceRegistry();
    app()->instance(AdminSurfaceContributionRegistry::class, $registry);
    $registry->clear();

    $key = sprintf(
        'configurator:%s:%s',
        ConfiguratorTypeEnum::Blueprint->value,
        FrontendOptimizerPageTypeConfigurator::getKey(),
    );

    $panel = new AdminPanelProvider(app())->panel(Panel::make());

    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();

    event(new ServingFilament);
    $first = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

    event(new ServingFilament);
    $second = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

    expect($first)
        ->toBeInstanceOf(AdminSurfaceContributionData::class)
        ->and($second)
        ->toBeInstanceOf(AdminSurfaceContributionData::class);

    if (! $first instanceof AdminSurfaceContributionData || ! $second instanceof AdminSurfaceContributionData) {
        throw new LogicException('Expected the Frontend Optimizer configurator replacement after both serving events.');
    }

    expect($first->class)->toBe(FrontendOptimizerPageTypeConfigurator::class)
        ->and($first->owner)->toBe(FrontendOptimizerServiceProvider::$packageName)
        ->and($first->source)->toBe(FrontendOptimizerServiceProvider::class)
        ->and($second->class)->toBe($first->class)
        ->and($second->owner)->toBe($first->owner)
        ->and($second->source)->toBe($first->source);
});
