<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Providers;

use Capell\Admin\Contracts\Extenders\LayoutSchemaExtender;
use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Enums\AdminSurfaceContributionType;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Events\FrontendContextResolved;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\FrontendOptimizer\Actions\RenderProfileAssetsAction;
use Capell\FrontendOptimizer\Console\Commands\GenerateCriticalCssArtifactsCommand;
use Capell\FrontendOptimizer\Console\Commands\PauseCriticalCssGenerationCommand;
use Capell\FrontendOptimizer\Console\Commands\PruneRenderProfilesCommand;
use Capell\FrontendOptimizer\Console\Commands\ResumeCriticalCssGenerationCommand;
use Capell\FrontendOptimizer\Console\Commands\StatusCriticalCssArtifactsCommand;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Filament\Configurators\Types\FrontendOptimizerPageTypeConfigurator;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerLayoutSchemaExtender;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerSiteSchemaExtender;
use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Capell\FrontendOptimizer\Listeners\CaptureCriticalCssPageTypeOptOut;
use Capell\FrontendOptimizer\Listeners\ReapCriticalCssGeneratorWorker;
use Capell\FrontendOptimizer\Listeners\RecaptureCriticalCssAfterEdit;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CapellFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\DeferredStylesheetScript;
use Capell\FrontendOptimizer\Support\EmptyRouteRenderShapeProvider;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Capell\FrontendOptimizer\Support\RetiredBuildAssetDetector;
use Capell\FrontendOptimizer\View\Components\OptimizedAssets;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Override;
use Spatie\LaravelPackageTools\Package;

final class FrontendOptimizerServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-frontend-optimizer';

    public static string $packageName = 'capell-app/frontend-optimizer';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasAssets()
            ->hasConfigFile('capell-frontend-optimizer')
            ->hasTranslations()
            ->hasCommand(GenerateCriticalCssArtifactsCommand::class)
            ->hasCommand(PauseCriticalCssGenerationCommand::class)
            ->hasCommand(PruneRenderProfilesCommand::class)
            ->hasCommand(ResumeCriticalCssGenerationCommand::class)
            ->hasCommand(StatusCriticalCssArtifactsCommand::class)
            ->hasMigrations([
                '2026_05_10_190851_01_create_frontend_optimizer_tables',
                '2026_07_10_000002_encrypt_frontend_optimizer_run_messages',
                '2026_07_13_000001_create_frontend_critical_css_artifacts_table',
                '2026_07_22_000001_add_recovery_state_to_frontend_critical_css_artifacts',
                '2026_07_26_000001_add_recovery_generator_fingerprint_to_frontend_critical_css_artifacts',
                '2026_12_06_000001_shorten_prefixed_frontend_optimizer_index_names',
                '2026_12_30_000010_index_the_columns_frontend_optimizer_looks_up',
            ]);
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->singleton(CriticalCssSettings::class);
        $this->app->singleton(CriticalCssGenerator::class, PlaywrightCriticalCssGenerator::class);
        // One scan of the build directory per command run or queued job.
        $this->app->scoped(RetiredBuildAssetDetector::class);
        $this->app->singletonIf(RouteRenderShapeProvider::class, EmptyRouteRenderShapeProvider::class);

        Blade::directive('frontendOptimizerAssets', fn (string $expression): string => sprintf('<?php echo ' . RenderProfileAssetsAction::class . '::run(%s); ?>', $expression));
        Blade::component(OptimizedAssets::class, 'frontend-optimizer::optimized-assets');

        Event::listen(FrontendContextResolved::class, CaptureCriticalCssPageTypeOptOut::class);
        Event::listen(Looping::class, ReapCriticalCssGeneratorWorker::class);
    }

    public function packageRegistered(): void {}

    protected function bootInstalledRuntime(): void
    {
        $this->app->singleton(FrontendResourcePlanRenderer::class, CapellFrontendResourcePlanRenderer::class);
        $this->app->tag(DeferredStylesheetScript::class, ProvidesCspHashSources::TAG);
        Event::listen('eloquent.updated: *', RecaptureCriticalCssAfterEdit::class);
        $this->registerSettings();
        $this->registerAdminSurface();
        $this->registerCacheInvalidationDependencies();
        $this->registerOptimizerSchedule();
    }

    /**
     * The retention prune and the critical CSS recovery run declared in capell.json.
     */
    private function registerOptimizerSchedule(): void
    {
        $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command(PruneRenderProfilesCommand::class)
                ->daily()
                ->withoutOverlapping()
                ->onOneServer();

            // Repair probes storage, so it runs only where real visitors depend on critical CSS.
            $schedule->command(StatusCriticalCssArtifactsCommand::class, ['--repair', '--probe-storage'])
                ->everyThirtyMinutes()
                ->environments(['production'])
                // A crashed run releases its lock before the next run, rather than after the default day.
                ->withoutOverlapping(25)
                ->onOneServer();
        });
    }

    private function registerSettings(): void
    {
        $this->surface()->settingsClass(FrontendOptimizerSettings::group(), FrontendOptimizerSettings::class);
        $this->surface()->settingsSchema(FrontendOptimizerSettings::group(), FrontendOptimizerSettingsSchema::class);
        CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: self::$packageName,
            label: 'capell-frontend-optimizer::settings.critical_css',
            settingsGroup: FrontendOptimizerSettings::group(),
            icon: 'heroicon-o-bolt',
        ));
    }

    private function registerAdminSurface(): void
    {
        $this->app->tag(FrontendOptimizerLayoutSchemaExtender::class, LayoutSchemaExtender::TAG);
        $this->app->tag(FrontendOptimizerSiteSchemaExtender::class, SiteSchemaExtender::TAG);

        // Frontend Optimiser intentionally extends the canonical Page blueprint
        // configurator with critical-CSS controls. The panel owns the point at
        // which the canonical configurator is materialised, so defer this
        // supported replacement until the panel is serving.
        CapellAdmin::serving(function (): void {
            if (! Filament::getCurrentPanel()?->hasPlugin(CapellAdminPlugin::ID)) {
                return;
            }

            $registry = $this->app->make(AdminSurfaceContributionRegistry::class);
            $key = 'configurator:' . ConfiguratorTypeEnum::Blueprint->value . ':' . FrontendOptimizerPageTypeConfigurator::getKey();
            $contributions = $registry->all()[AdminSurfaceContributionType::Configurator->value] ?? [];

            if (! isset($contributions[$key])) {
                return;
            }

            $registry->replace(AdminSurfaceContributionData::configurator(
                class: FrontendOptimizerPageTypeConfigurator::class,
                group: ConfiguratorTypeEnum::Blueprint->value,
                name: FrontendOptimizerPageTypeConfigurator::getKey(),
                owner: self::$packageName,
                source: self::class,
            ));
        });
    }

    private function registerCacheInvalidationDependencies(): void
    {
        if (! $this->app->bound(CacheInvalidationRegistry::class)) {
            return;
        }

        $registry = $this->app->make(CacheInvalidationRegistry::class);
        $registry->registerDependency(FrontendCriticalCssArtifact::class, 'frontend-optimizer-*');
        $registry->registerDependency(FrontendRenderProfile::class, 'frontend-optimizer-*');
    }
}
