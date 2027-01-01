<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Unit\Providers;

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
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerSiteSchemaExtender;
use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CapellFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Capell\FrontendOptimizer\Tests\FrontendOptimizerTestCase;
use Capell\Tests\Support\Filament\RegisteredPanel;
use Filament\Events\ServingFilament;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\Test;
use Spatie\LaravelPackageTools\Package;

final class FrontendOptimizerServiceProviderTest extends FrontendOptimizerTestCase
{
    private ?AdminSurfaceContributionData $pageBlueprintBeforePanelConstruction = null;

    #[Test]
    public function registers_the_canonical_migration_filenames(): void
    {
        $package = new Package;

        new FrontendOptimizerServiceProvider(app())->configurePackage($package);

        expect($package->migrationFileNames)->toBe([
            '2026_05_10_190851_01_create_frontend_optimizer_tables',
            '2026_07_10_000002_encrypt_frontend_optimizer_run_messages',
            '2026_07_13_000001_create_frontend_critical_css_artifacts_table',
            '2026_07_22_000001_add_recovery_state_to_frontend_critical_css_artifacts',
            '2026_07_26_000001_add_recovery_generator_fingerprint_to_frontend_critical_css_artifacts',
            '2026_12_06_000001_shorten_prefixed_frontend_optimizer_index_names',
            '2026_12_30_000010_index_the_columns_frontend_optimizer_looks_up',
        ]);

        foreach ($package->migrationFileNames as $migrationFileName) {
            expect(dirname(__DIR__, 3) . "/database/migrations/{$migrationFileName}.php")->toBeFile();
        }
    }

    #[Test]
    public function binds_the_required_critical_css_generator(): void
    {
        expect(resolve(CriticalCssGenerator::class))->toBeInstanceOf(PlaywrightCriticalCssGenerator::class);
    }

    #[Test]
    public function binds_an_empty_route_render_shape_provider_by_default(): void
    {
        expect(resolve(RouteRenderShapeProvider::class)->shapes())->toBe([]);
    }

    #[Test]
    public function binds_the_capell_frontend_asset_manifest_renderer_when_installed(): void
    {
        expect(app()->get(FrontendResourcePlanRenderer::class))->toBeInstanceOf(CapellFrontendResourcePlanRenderer::class);
    }

    #[Test]
    public function exposes_frontend_optimizer_settings_defaults(): void
    {
        $settings = new FrontendOptimizerSettings;

        expect($settings->enable_critical_css)->toBeTrue()
            ->and($settings->automatic_generation)->toBeTrue()
            ->and($settings->profile_scope)->toBe('page_url')
            ->and($settings->viewports)->toBe(['390x844', '768x1024', '1440x900'])
            ->and(FrontendOptimizerSettings::group())->toBe('frontend_optimizer');
    }

    #[Test]
    public function registers_frontend_optimizer_settings_and_extension_settings_surface(): void
    {
        $settingsRegistry = resolve(SettingsSchemaRegistry::class);

        expect($settingsRegistry->getSettingsClass(FrontendOptimizerSettings::group()))
            ->toBe(FrontendOptimizerSettings::class)
            ->and($settingsRegistry->getSchemas(FrontendOptimizerSettings::group()))
            ->toContain(FrontendOptimizerSettingsSchema::class);

        $surfaces = resolve(ExtensionManagementSurfaceRegistry::class)
            ->surfacesForPackage(FrontendOptimizerServiceProvider::$packageName);

        expect($surfaces[0]->settingsGroup ?? null)->toBe(FrontendOptimizerSettings::group());
    }

    #[Test]
    public function registers_render_profiles_as_frontend_cache_invalidation_dependencies(): void
    {
        $plan = resolve(CacheInvalidationRegistry::class)->planForModel(FrontendRenderProfile::class);

        expect(collect($plan->rules)->contains(
            fn (CacheInvalidationRule $rule): bool => $rule->kind === CacheInvalidationRule::KIND_INVALIDATE_PATTERN
                && $rule->cacheKey === 'frontend-optimizer-*',
        ))->toBeTrue();
    }

    #[Test]
    public function registers_inherited_critical_css_controls_on_site_and_layout_editors_but_not_the_page_editor(): void
    {
        $pageExtenders = array_map(static fn (object $extender): string => $extender::class, iterator_to_array(app()->tagged(PageSchemaExtender::TAG), false));

        expect(array_filter($pageExtenders, static fn (string $class): bool => str_starts_with($class, 'Capell\\FrontendOptimizer\\')))->toBe([])
            ->and(iterator_to_array(app()->tagged(LayoutSchemaExtender::TAG)))
            ->toContainEqual(resolve(FrontendOptimizerLayoutSchemaExtender::class))
            ->and(iterator_to_array(app()->tagged(SiteSchemaExtender::TAG)))
            ->toContainEqual(resolve(FrontendOptimizerSiteSchemaExtender::class));
    }

    #[Test]
    public function defers_the_page_blueprint_replacement_until_the_admin_panel_is_serving(): void
    {
        $registry = CapellAdmin::getAdminSurfaceRegistry();
        app()->instance(AdminSurfaceContributionRegistry::class, $registry);

        $key = sprintf(
            'configurator:%s:%s',
            ConfiguratorTypeEnum::Blueprint->value,
            FrontendOptimizerPageTypeConfigurator::getKey(),
        );

        // The provider tolerates absence before bootstrap constructs the panel.
        expect($this->pageBlueprintBeforePanelConstruction)
            ->toBeNull();

        $panel = Filament::getDefaultPanel();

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
    }

    #[Test]
    public function does_not_replace_the_page_blueprint_for_a_non_capell_panel(): void
    {
        $registry = CapellAdmin::getAdminSurfaceRegistry();
        app()->instance(AdminSurfaceContributionRegistry::class, $registry);

        $key = sprintf(
            'configurator:%s:%s',
            ConfiguratorTypeEnum::Blueprint->value,
            FrontendOptimizerPageTypeConfigurator::getKey(),
        );

        $capellPanel = Filament::getDefaultPanel();

        Filament::setCurrentPanel($capellPanel);
        Filament::bootCurrentPanel();

        $canonical = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

        expect($canonical)
            ->toBeInstanceOf(AdminSurfaceContributionData::class);

        if (! $canonical instanceof AdminSurfaceContributionData) {
            throw new LogicException('Expected the canonical Page configurator contribution.');
        }

        expect($canonical->class)->toBe(PageBlueprintConfigurator::class);

        $nonCapellPanel = RegisteredPanel::get('non-capell-panel');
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
    }

    #[Test]
    public function keeps_the_page_blueprint_replacement_stable_across_repeated_admin_serving_events(): void
    {
        $registry = CapellAdmin::getAdminSurfaceRegistry();
        app()->instance(AdminSurfaceContributionRegistry::class, $registry);

        $key = sprintf(
            'configurator:%s:%s',
            ConfiguratorTypeEnum::Blueprint->value,
            FrontendOptimizerPageTypeConfigurator::getKey(),
        );

        $panel = Filament::getDefaultPanel();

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
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        $app->booting(function (): void {
            $registry = CapellAdmin::getAdminSurfaceRegistry();
            $registry->clear();

            $key = sprintf(
                'configurator:%s:%s',
                ConfiguratorTypeEnum::Blueprint->value,
                FrontendOptimizerPageTypeConfigurator::getKey(),
            );
            $this->pageBlueprintBeforePanelConstruction = $registry->all()[AdminSurfaceContributionType::Configurator->value][$key] ?? null;

            // Construct topology before boot; serving may subsequently replace configurators.
            $panels = resolve(PanelRegistry::class);
            $panels->register(new AdminPanelProvider(app())->panel(Panel::make()));
            $panels->register(Panel::make()->id('non-capell-panel'));
        });
    }
}
