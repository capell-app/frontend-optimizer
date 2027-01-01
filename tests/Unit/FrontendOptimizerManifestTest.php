<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionSetting;
use Capell\Core\Contracts\Extensions\RunsExtensionMigration;
use Capell\Core\Contracts\Extensions\RunsScheduledExtensionJob;
use Capell\FrontendOptimizer\Console\Commands\GenerateCriticalCssArtifactsCommand;
use Capell\FrontendOptimizer\Console\Commands\PauseCriticalCssGenerationCommand;
use Capell\FrontendOptimizer\Console\Commands\PruneRenderProfilesCommand;
use Capell\FrontendOptimizer\Console\Commands\ResumeCriticalCssGenerationCommand;
use Capell\FrontendOptimizer\Console\Commands\StatusCriticalCssArtifactsCommand;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Filament\Configurators\Types\FrontendOptimizerPageTypeConfigurator;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerLayoutSchemaExtender;
use Capell\FrontendOptimizer\Filament\Extenders\FrontendOptimizerSiteSchemaExtender;
use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerConfiguratorContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerConsoleCommandsContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerHealthContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerMigrationsContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerModelsContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerRecoveryScheduleContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerRetentionScheduleContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerSchemaExtendersContribution;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerSettingsContribution;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;

it('describes page URL coverage as the marketplace default', function (): void {
    $manifest = frontendOptimizerPackageManifest();
    assertCapellPackageDescription('frontend-optimizer', $manifest);
    $config = require dirname(__DIR__, 2) . '/config/capell-frontend-optimizer.php';

    expect($config['scope'])->toBe(OptimizationScope::PageUrl->value);

    $description = $manifest['description'] ?? null;

    expect($description)
        ->toBeString()
        ->not->toContain('Site-wide coverage is the safe default');
});

it('keeps marketplace screenshots aligned with the committed runner captures', function (): void {
    $manifest = frontendOptimizerPackageManifest();
    $screenshotContract = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2) . '/docs/screenshots.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    throw_unless(is_array($screenshotContract), RuntimeException::class, 'Expected screenshot contract array.');

    $marketplace = $manifest['marketplace'] ?? [];
    $contractEntries = $screenshotContract['entries'] ?? [];

    throw_unless(is_array($marketplace), RuntimeException::class, 'Expected marketplace manifest array.');
    throw_unless(is_array($contractEntries), RuntimeException::class, 'Expected screenshot contract entries array.');

    $marketplaceScreenshotEntries = $marketplace['screenshots'] ?? [];

    throw_unless(is_array($marketplaceScreenshotEntries), RuntimeException::class, 'Expected marketplace screenshot entries array.');

    $marketplaceScreenshotPaths = [];

    foreach ($marketplaceScreenshotEntries as $marketplaceScreenshotEntry) {
        if (! is_array($marketplaceScreenshotEntry)) {
            continue;
        }

        $path = $marketplaceScreenshotEntry['path'] ?? null;

        if (is_string($path)) {
            $marketplaceScreenshotPaths[] = $path;
        }
    }

    $contractPaths = collect($contractEntries)
        ->filter(fn (mixed $contractEntry): bool => is_array($contractEntry) && ($contractEntry['required'] ?? false) === true)
        ->pluck('screenshotPath')
        ->filter(fn (mixed $screenshotPath): bool => is_string($screenshotPath))
        ->map(fn (string $screenshotPath): string => str_replace('packages/frontend-optimizer/', '', $screenshotPath))
        ->values();

    expect($marketplaceScreenshotPaths)->toBe([
        'docs/screenshots/frontend-optimizer-close-up.webp',
        'docs/screenshots/frontend-optimizer-critical-css-page-settings.png',
    ]);

    expect($contractPaths->all())->toBe([
        'docs/screenshots/frontend-optimizer-critical-css-page-settings.png',
        'docs/screenshots/frontend-optimizer-profile-assets.png',
        'docs/screenshots/frontend-optimizer-critical-css-output.png',
        'docs/screenshots/frontend-optimizer-close-up.webp',
    ]);

    foreach ($marketplaceScreenshotPaths as $marketplaceScreenshotPath) {
        expect(file_exists(dirname(__DIR__, 2) . '/' . $marketplaceScreenshotPath))->toBeTrue();
    }
});

it('declares render profile cache invalidation metadata for generated critical css', function (): void {
    $cacheSafety = frontendOptimizerPackageManifest()['performance']['cacheSafety'] ?? null;

    throw_unless(is_array($cacheSafety), RuntimeException::class, 'Expected cache safety metadata array.');

    $invalidationSources = $cacheSafety['invalidationSources'] ?? null;

    throw_unless(is_array($invalidationSources), RuntimeException::class, 'Expected invalidation source metadata array.');

    expect($invalidationSources)->toContain([
        'model' => FrontendRenderProfile::class,
        'events' => ['updated'],
    ])->toContain([
        'model' => FrontendCriticalCssArtifact::class,
        'events' => ['updated'],
    ]);
});

it('declares image optimization and media library pairings', function (): void {
    $manifest = frontendOptimizerPackageManifest();
    $dependencies = frontendOptimizerManifestArray($manifest, 'dependencies');

    expect($dependencies['supports'] ?? [])->toContain('capell-app/media-library');
});

it('declares the optimizer tables surfaced by the runtime provider', function (): void {
    $manifest = frontendOptimizerPackageManifest();

    expect(data_get($manifest, 'database.migrations'))->toBeTrue()
        ->and(data_get($manifest, 'database.settings'))->toBeTrue()
        ->and(data_get($manifest, 'database.requiredTables'))->toBe([
            'frontend_critical_css_artifacts',
            'frontend_render_profiles',
            'frontend_optimization_runs',
        ]);
});

it('declares shipped admin configurator and operational contribution metadata', function (): void {
    $manifest = frontendOptimizerPackageManifest();
    $contributes = frontendOptimizerManifestArray($manifest, 'contributes');

    expect($contributes)->toContain([
        'type' => 'configurator',
        'class' => FrontendOptimizerConfiguratorContribution::class,
        'configuratorClass' => FrontendOptimizerPageTypeConfigurator::class,
        'group' => 'blueprint',
    ])
        ->and($contributes)->toContain([
            'type' => 'model',
            'class' => FrontendOptimizerModelsContribution::class,
            'modelClasses' => [
                FrontendCriticalCssArtifact::class,
                FrontendRenderProfile::class,
                FrontendOptimizationRun::class,
            ],
        ])
        ->and($contributes)->toContain([
            'type' => 'schema-extender',
            'class' => FrontendOptimizerSchemaExtendersContribution::class,
            'extenderClasses' => [
                FrontendOptimizerLayoutSchemaExtender::class,
                FrontendOptimizerSiteSchemaExtender::class,
            ],
        ])
        ->and($contributes)->toContain([
            'type' => 'console-command',
            'class' => FrontendOptimizerConsoleCommandsContribution::class,
            'commands' => [
                'capell:frontend-optimizer:generate-critical-css',
                'capell:frontend-optimizer:pause-generation',
                'capell:frontend-optimizer:prune-profiles',
                'capell:frontend-optimizer:resume-generation',
                'capell:frontend-optimizer:status',
            ],
            'commandClasses' => [
                GenerateCriticalCssArtifactsCommand::class,
                PauseCriticalCssGenerationCommand::class,
                PruneRenderProfilesCommand::class,
                ResumeCriticalCssGenerationCommand::class,
                StatusCriticalCssArtifactsCommand::class,
            ],
        ])
        ->and($contributes)->toContain([
            'type' => 'scheduled-job',
            'class' => FrontendOptimizerRetentionScheduleContribution::class,
            'command' => 'capell:frontend-optimizer:prune-profiles',
            'frequency' => 'daily',
        ])
        ->and($contributes)->toContain([
            'type' => 'scheduled-job',
            'class' => FrontendOptimizerRecoveryScheduleContribution::class,
            'command' => 'capell:frontend-optimizer:status --repair --probe-storage',
            'frequency' => 'everyThirtyMinutes',
        ])
        ->and($contributes)->toContain([
            'type' => 'setting',
            'class' => FrontendOptimizerSettingsContribution::class,
            'settingsClass' => FrontendOptimizerSettings::class,
            'settingsGroup' => 'frontend_optimizer',
        ])
        ->and($contributes)->toContain([
            'type' => 'health-check',
            'class' => FrontendOptimizerHealthContribution::class,
            'checkClass' => FrontendOptimizerHealthCheck::class,
        ])
        ->and($contributes)->toContain([
            'type' => 'migration',
            'class' => FrontendOptimizerMigrationsContribution::class,
            'tables' => [
                'frontend_critical_css_artifacts',
                'frontend_render_profiles',
                'frontend_optimization_runs',
            ],
            'migrationFiles' => [
                '2026_05_10_190851_01_create_frontend_optimizer_tables',
                '2026_07_10_000002_encrypt_frontend_optimizer_run_messages',
                '2026_07_13_000001_create_frontend_critical_css_artifacts_table',
                '2026_07_22_000001_add_recovery_state_to_frontend_critical_css_artifacts',
                '2026_07_26_000001_add_recovery_generator_fingerprint_to_frontend_critical_css_artifacts',
                '2026_12_06_000001_shorten_prefixed_frontend_optimizer_index_names',
                '2026_12_30_000010_index_the_columns_frontend_optimizer_looks_up',
            ],
        ])
        ->and(data_get($manifest, 'commands.pauseGeneration'))->toBe('capell:frontend-optimizer:pause-generation')
        ->and(data_get($manifest, 'commands.resumeGeneration'))->toBe('capell:frontend-optimizer:resume-generation')
        ->and(data_get($manifest, 'contributionTraceability.deferredContributions'))->toBe([])
        ->and(class_implements(FrontendOptimizerConfiguratorContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(FrontendOptimizerModelsContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(FrontendOptimizerSchemaExtendersContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(FrontendOptimizerConsoleCommandsContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(FrontendOptimizerRetentionScheduleContribution::class))->toContain(RunsScheduledExtensionJob::class)
        ->and(class_implements(FrontendOptimizerRecoveryScheduleContribution::class))->toContain(RunsScheduledExtensionJob::class)
        ->and(class_implements(FrontendOptimizerSettingsContribution::class))->toContain(RegistersExtensionSetting::class)
        ->and(class_implements(FrontendOptimizerHealthContribution::class))->toContain(ChecksExtensionHealth::class)
        ->and(class_implements(FrontendOptimizerMigrationsContribution::class))->toContain(RunsExtensionMigration::class);
});

/**
 * @return array<string, mixed>
 */
function frontendOptimizerPackageManifest(): array
{
    $manifest = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    throw_unless(is_array($manifest), RuntimeException::class, 'Expected frontend optimizer manifest array.');

    return $manifest;
}

/**
 * @param  array<string, mixed>  $manifest
 * @return array<array-key, mixed>
 */
function frontendOptimizerManifestArray(array $manifest, string $key): array
{
    $value = $manifest[$key] ?? null;

    throw_unless(is_array($value), RuntimeException::class, sprintf('Expected frontend optimizer manifest [%s] to be an array.', $key));

    return $value;
}
