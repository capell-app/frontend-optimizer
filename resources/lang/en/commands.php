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
        'requeued' => 'Critical CSS artifacts re-enqueued: :count.',
        'state_failed' => 'Failed',
        'state_ok' => 'OK',
    ],
    'generate_critical_css' => [
        'selection_missing' => 'One or more selected critical CSS artifacts do not exist.',
        'selection_required' => 'Select at least one --artifact or use --all.',
        'summary' => 'Selected :selected artifacts, generated :generated, verified :verified, skipped :skipped, failed :failed.',
    ],
    'prune_profiles' => [
        'dry_run' => 'Dry run only; no render profiles or generated files were deleted.',
        'summary' => 'Matched :matched render profiles, including :noncanonical noncanonical Page URL profiles; deleted :deleted profiles, including :deleted_noncanonical noncanonical profiles, and removed :files generated files. Retention: :days days, cutoff: :cutoff.',
    ],
];
