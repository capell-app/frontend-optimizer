<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait PreparesCriticalCssPauseJobsTable
{
    public function beginDatabaseTransaction(): void
    {
        if (! Schema::hasTable('critical_css_pause_jobs')) {
            Schema::create('critical_css_pause_jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('queue');
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }

        parent::beginDatabaseTransaction();
    }
}
