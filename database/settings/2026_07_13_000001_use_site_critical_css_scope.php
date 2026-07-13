<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->update(
            'frontend_optimizer.profile_scope',
            static fn (mixed $value): string => OptimizationScope::Site->value,
        );
        $this->migrator->update(
            'frontend_optimizer.playwright_wait_strategy',
            static fn (mixed $value): string => 'domcontentloaded',
        );
    }

    public function down(): void
    {
        $this->migrator->update(
            'frontend_optimizer.profile_scope',
            static fn (mixed $value): string => OptimizationScope::Layout->value,
        );
        $this->migrator->update(
            'frontend_optimizer.playwright_wait_strategy',
            static fn (mixed $value): string => 'networkidle',
        );
    }
};
