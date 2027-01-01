<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('frontend_optimizer.recapture_after_edits')) {
            $this->migrator->add('frontend_optimizer.recapture_after_edits', true);
        }
    }
};
