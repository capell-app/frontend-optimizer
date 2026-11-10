<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @contract-migration-approved Widens encrypted storage before rewriting existing values. */
    public function up(): void
    {
        Schema::table(TableName::resolve('frontend_optimization_runs'), function (Blueprint $table): void {
            $table->mediumText('message')->nullable()->change();
        });

        DB::table(TableName::resolve('frontend_optimization_runs'))->whereNotNull('message')->orderBy('id')->each(static function (object $run): void {
            DB::table(TableName::resolve('frontend_optimization_runs'))->where('id', $run->id)->update(['message' => Crypt::encryptString($run->message)]);
        });
    }

    public function down(): void
    {
        DB::table(TableName::resolve('frontend_optimization_runs'))->whereNotNull('message')->orderBy('id')->each(static function (object $run): void {
            DB::table(TableName::resolve('frontend_optimization_runs'))->where('id', $run->id)->update(['message' => Crypt::decryptString($run->message)]);
        });

        Schema::table(TableName::resolve('frontend_optimization_runs'), function (Blueprint $table): void {
            $table->text('message')->nullable()->change();
        });
    }
};
