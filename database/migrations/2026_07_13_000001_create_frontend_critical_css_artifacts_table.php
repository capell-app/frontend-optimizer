<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('frontend_critical_css_artifacts')) {
            Schema::create('frontend_critical_css_artifacts', function (Blueprint $table): void {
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

        if (! Schema::hasColumn('frontend_render_profiles', 'critical_css_artifact_id')) {
            Schema::table('frontend_render_profiles', function (Blueprint $table): void {
                $table->foreignId('critical_css_artifact_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('frontend_critical_css_artifacts')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('frontend_render_profiles', 'critical_css_artifact_id')) {
            Schema::table('frontend_render_profiles', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('critical_css_artifact_id');
            });
        }

        Schema::dropIfExists('frontend_critical_css_artifacts');
    }
};
