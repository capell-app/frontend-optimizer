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
        Schema::table(TableName::resolve('frontend_critical_css_artifacts'), function (Blueprint $table): void {
            $table->unsignedInteger('generation_attempts')->default(0)->after('status');
            $table->timestamp('last_generation_attempt_at')->nullable()->after('generation_attempts');
            $table->timestamp('next_generation_attempt_at')->nullable()->index(TableName::index('frontend_critical_css_artifacts', 'next_generation_attempt_at', 'index'))->after('last_generation_attempt_at');
        });

        Schema::table(TableName::resolve('frontend_render_profiles'), function (Blueprint $table): void {
            $table->timestamp('last_selected_at', 6)->nullable()->index()->after('status');
            $table->string('selection_key', 64)->nullable()->index()->after('last_selected_at');
        });
    }

    public function down(): void
    {
        Schema::table(TableName::resolve('frontend_render_profiles'), function (Blueprint $table): void {
            $table->dropIndex(['last_selected_at']);
            $table->dropIndex(['selection_key']);
            $table->dropColumn(['last_selected_at', 'selection_key']);
        });

        Schema::table(TableName::resolve('frontend_critical_css_artifacts'), function (Blueprint $table): void {
            $table->dropIndex(TableName::index('frontend_critical_css_artifacts', 'next_generation_attempt_at', 'index'));
            $table->dropColumn([
                'generation_attempts',
                'last_generation_attempt_at',
                'next_generation_attempt_at',
            ]);
        });
    }
};
