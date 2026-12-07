<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Capell\Tests\Support\RequestedServerDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('rolls back the critical CSS artifacts migration on a prefixed install, dropping the render profile key by the name the database holds, or by column on SQLite', function (): void {
    $driver = RequestedServerDatabase::use();
    config(['capell.database.table_prefix' => 'capell_']);
    $migration = require __DIR__ . '/../../database/migrations/2026_07_13_000001_create_frontend_critical_css_artifacts_table.php';

    try {
        Schema::create('capell_frontend_render_profiles', static function (Blueprint $table): void {
            $table->id();
        });
        $migration->up();
        $keys = array_column(Schema::getForeignKeys('capell_frontend_render_profiles'), 'name');

        $migration->down();

        expect($driver)->toBe(in_array(getenv('DB_CONNECTION'), ['mysql', 'mariadb'], true) ? getenv('DB_CONNECTION') : 'sqlite')
            ->and($keys)->toBe([$driver === 'sqlite' ? null : TableName::index('frontend_render_profiles', 'critical_css_artifact_id', 'foreign')])
            ->and(Schema::hasColumn('capell_frontend_render_profiles', 'critical_css_artifact_id'))->toBeFalse()
            ->and(Schema::hasTable('capell_frontend_critical_css_artifacts'))->toBeFalse();
    } finally {
        RequestedServerDatabase::restore(static function (): void {
            Schema::dropIfExists('capell_frontend_render_profiles');
            Schema::dropIfExists('capell_frontend_critical_css_artifacts');
        });
    }
});
