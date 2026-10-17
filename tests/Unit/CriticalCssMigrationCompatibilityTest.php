<?php

declare(strict_types=1);

use Capell\Tests\Support\MigrationRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('keeps the published critical css migration idempotent', function (): void {
    $path = dirname(__DIR__, 2) . '/database/migrations/2026_07_13_000001_create_frontend_critical_css_artifacts_table.php';

    DB::table('frontend_critical_css_artifacts')->insert([
        'hash' => str_repeat('a', 64), 'scope' => 'page', 'signature' => '{}',
    ]);
    MigrationRunner::up($path);
    MigrationRunner::up($path);

    expect(Schema::hasColumn('frontend_render_profiles', 'critical_css_artifact_id'))->toBeTrue()
        ->and(DB::table('frontend_critical_css_artifacts')->where('hash', str_repeat('a', 64))->count())->toBe(1);
});

it('stores recovery runtime state outside the immutable artifact signature', function (): void {
    expect(Schema::hasColumn(
        'frontend_critical_css_artifacts',
        'recovery_generator_fingerprint',
    ))->toBeTrue();
});
