<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! TableName::existsAndIsOwned('frontend_critical_css_artifacts', basename(__FILE__, '.php'))) {
            Schema::create(TableName::resolve('frontend_critical_css_artifacts'), function (Blueprint $table): void {
                $table->id();
                $table->string('hash', 64)->unique();
                $table->string('scope')->index();
                $table->string('label')->nullable();
                $table->json('signature');
                $table->string('critical_css_path')->nullable();
                $table->string('status')->default('pending')->index();
                $table->timestamp('generated_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn(TableName::resolve('frontend_render_profiles'), 'critical_css_artifact_id')) {
            Schema::table(TableName::resolve('frontend_render_profiles'), function (Blueprint $table): void {
                $table->foreignId('critical_css_artifact_id')
                    ->nullable()
                    ->after('id')
                    ->constrained(TableName::resolve('frontend_critical_css_artifacts'), indexName: TableName::index('frontend_render_profiles', 'critical_css_artifact_id', 'foreign'))
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(TableName::resolve('frontend_render_profiles'), 'critical_css_artifact_id')) {
            // Drop the key under the name the database holds (long or short); SQLite keeps no key names and drops by column.
            $foreignKey = collect(Schema::getForeignKeys(TableName::resolve('frontend_render_profiles')))
                ->first(static fn (array $key): bool => $key['columns'] === ['critical_css_artifact_id']);
            $name = $foreignKey['name'] ?? null;

            Schema::table(TableName::resolve('frontend_render_profiles'), function (Blueprint $table) use ($name): void {
                $table->dropForeign(is_string($name) && $name !== '' ? $name : ['critical_css_artifact_id']);
                $table->dropColumn('critical_css_artifact_id');
            });
        }

        Schema::dropIfExists(TableName::resolve('frontend_critical_css_artifacts'));
    }
};
