<?php

declare(strict_types=1);

it('keeps the published critical css migration idempotent', function (): void {
    $contents = file_get_contents(
        dirname(__DIR__, 2) . '/database/migrations/2026_07_13_000001_create_frontend_critical_css_artifacts_table.php',
    );

    expect($contents)
        ->toBeString()
        ->toContain("hasTable('frontend_critical_css_artifacts')")
        ->toContain("hasColumn('frontend_render_profiles', 'critical_css_artifact_id')");
});
