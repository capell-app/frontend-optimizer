<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Providers;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\ServiceProvider;
use Override;

final class MigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {

        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/frontend-optimizer', __DIR__ . '/../../database/migrations', [
                '2026_05_10_190851_01_create_frontend_optimizer_tables' => ['frontend_render_profiles', 'frontend_optimization_runs'],
                '2026_07_13_000001_create_frontend_critical_css_artifacts_table' => 'frontend_critical_css_artifacts',
            ]);
        });
    }
}
