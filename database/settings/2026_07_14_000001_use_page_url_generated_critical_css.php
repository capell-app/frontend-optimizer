<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->update('frontend_optimizer.profile_scope', static fn (mixed $value): string => OptimizationScope::PageUrl->value);
        $this->migrator->update('frontend_optimizer.max_inline_css_bytes', static fn (mixed $value): int => 100000);
    }
};
