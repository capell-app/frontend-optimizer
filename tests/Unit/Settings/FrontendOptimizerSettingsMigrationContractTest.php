<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;

it('uses one page URL default without destructive upgrade migrations', function (): void {
    $packageRoot = dirname(__DIR__, 3);
    $initialMigration = file_get_contents($packageRoot . '/database/settings/2026_05_24_000001_add_frontend_optimizer_settings.php');
    $upgradeMigrations = [
        file_get_contents($packageRoot . '/database/settings/2026_07_13_000001_use_site_critical_css_scope.php'),
        file_get_contents($packageRoot . '/database/settings/2026_07_14_000001_use_page_url_generated_critical_css.php'),
        file_get_contents($packageRoot . '/database/settings/2026_07_14_000002_add_tablet_critical_css_viewport.php'),
    ];
    $schema = file_get_contents($packageRoot . '/src/Filament/Settings/FrontendOptimizerSettingsSchema.php');

    expect((new FrontendOptimizerSettings)->profile_scope)->toBe(OptimizationScope::PageUrl->value)
        ->and(config('capell-frontend-optimizer.scope'))->toBe(OptimizationScope::PageUrl->value)
        ->and($initialMigration)->toContain('OptimizationScope::PageUrl->value')
        ->and($initialMigration)->toContain("'768x1024'")
        ->and($initialMigration)->toContain('100000')
        ->and($schema)->toContain('default(OptimizationScope::PageUrl->value)');

    foreach ($upgradeMigrations as $upgradeMigration) {
        expect($upgradeMigration)->not->toContain('$this->migrator->update');
    }
});
