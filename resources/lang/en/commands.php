<?php

declare(strict_types=1);

return [
    'generate_critical_css' => [
        'selection_missing' => 'One or more selected critical CSS artifacts do not exist.',
        'selection_required' => 'Select at least one --artifact or use --all.',
        'summary' => 'Selected :selected artifact(s), generated :generated, verified :verified, skipped :skipped, failed :failed.',
    ],
    'prune_profiles' => [
        'dry_run' => 'Dry run only; no render profiles or generated files were deleted.',
        'summary' => 'Matched :matched stale render profile(s), deleted :deleted profile(s), and removed :files generated file(s). Retention: :days day(s), cutoff: :cutoff.',
    ],
];
