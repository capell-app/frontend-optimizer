<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `failed_jobs` is a core Laravel queue table the host application migrates,
 * not a table this package owns or ships a migration for. The package's own
 * testbench harness runs with `TESTBENCH_WITHOUT_DEFAULT_MIGRATIONS=true`, so
 * tests that need to seed a failed job (to exercise the code paths that
 * gracefully handle — or clean up after — one) create it themselves here,
 * matching Laravel's own `queue:failed-table` stub schema.
 */
function frontendOptimizerEnsureFailedJobsTable(): void
{
    if (Schema::hasTable('failed_jobs')) {
        return;
    }

    Schema::create('failed_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
}
