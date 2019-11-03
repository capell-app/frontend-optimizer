<?php

declare(strict_types=1);

return [
    'generation_pause' => [
        'invalid_options' => 'Provide --seconds between 1 and 86400 and a non-empty --token.',
        'not_acquired' => 'Could not acquire the generation pause; another owner may already hold it.',
        'paused' => 'Queued critical CSS generation paused for :seconds seconds.',
        'token_required' => 'Provide a non-empty --token.',
        'resumed' => 'Queued critical CSS generation resumed.',
        'unchanged' => 'No generation pause owned by this token; nothing changed.',
    ],
    'status' => [
        'column_check' => 'Check',
        'column_result' => 'Result',
        'column_state' => 'State',
        'requeued' => 'Re-enqueued :count critical CSS artifact(s).',
        'state_failed' => 'Failed',
        'state_ok' => 'OK',
    ],
    'generate_critical_css' => [
        'selection_missing' => 'One or more selected critical CSS artifacts do not exist.',
        'selection_required' => 'Select at least one --artifact or use --all.',
        'summary' => 'Selected :selected artifact(s), generated :generated, verified :verified, skipped :skipped, failed :failed.',
    ],
    'prune_profiles' => [
        'dry_run' => 'Dry run only; no render profiles or generated files were deleted.',
        'summary' => 'Matched :matched render profile(s), including :noncanonical noncanonical Page URL profile(s); deleted :deleted profile(s), including :deleted_noncanonical noncanonical profile(s), and removed :files generated file(s). Retention: :days day(s), cutoff: :cutoff.',
    ],
];
