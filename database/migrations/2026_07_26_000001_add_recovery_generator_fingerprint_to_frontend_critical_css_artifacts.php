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
            $table->string('recovery_generator_fingerprint', 64)
                ->nullable()
                ->after('generation_attempts');
        });
    }

    public function down(): void
    {
        Schema::table(TableName::resolve('frontend_critical_css_artifacts'), function (Blueprint $table): void {
            $table->dropColumn('recovery_generator_fingerprint');
        });
    }
};
