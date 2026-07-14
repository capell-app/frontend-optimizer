<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->update(
            'frontend_optimizer.viewports',
            static fn (mixed $value): array => ['390x844', '768x1024', '1440x900'],
        );
    }
};
