<?php

declare(strict_types=1);

return [
    'state_unverified' => 'Unverified',
    'storage_unverified' => 'Storage writability has not been verified. No probe file was written.',
    'storage_probe' => 'Run capell:frontend-optimizer:status --probe-storage to write and remove temporary probe files.',
    'artifact_state' => [
        'empty_disabled' => 'Critical CSS automatic generation is disabled, so no public URLs are expected to be enrolled.',
        'empty_failed' => 'Critical CSS automatic generation is enabled, but no public URLs have enrolled for generation.',
        'empty_label' => 'Frontend Optimizer public URL artifacts',
        'failed' => 'State: :state. Bytes: :bytes/:limit. Attempts: :attempts. Next attempt: :next. Retry exhausted: :exhausted.',
        'label' => 'Critical CSS for :url',
        'passed' => 'A validated :bytes byte artifact exists after :attempts generation attempt(s).',
        'truncated' => 'Degraded: the validated artifact was truncated to the ranked rules that fit the inline budget. Bytes: :bytes/:limit. Attempts: :attempts.',
        'remediation' => 'Run capell:frontend-optimizer:status --repair, confirm the queue worker is running, and inspect the reported attempt/backoff state.',
    ],
    'values' => [
        'no' => 'no',
        'not_scheduled' => 'not scheduled',
        'yes' => 'yes',
    ],
    'artifact_storage' => [
        'failed' => 'Critical CSS artifact or render profile storage is missing.',
        'label' => 'Frontend Optimizer artifact storage',
        'passed' => 'Critical CSS artifact and render profile storage is available.',
        'remediation' => 'Run the Capell migrations before checking or repairing critical CSS artifacts.',
    ],
    'critical_css_storage' => [
        'failed' => 'The local storage disk is not writable for generated critical CSS.',
        'label' => 'Frontend Optimizer critical CSS storage',
        'passed' => 'The local storage disk is writable for generated critical CSS.',
        'remediation' => 'Check filesystem permissions on the configured critical CSS path so generated CSS can be persisted.',
    ],
    'generator' => [
        'failed' => 'The configured Node/Playwright critical CSS generator is not ready.',
        'label' => 'Frontend Optimizer critical CSS generator',
        'passed' => 'The configured Node command, generator script, Playwright package, and browser executable are present.',
        'remediation' => 'Ensure the configured Node binary runs, the generator script exists, JavaScript dependencies are installed, and the Playwright browser executable is installed for the generation worker.',
    ],
    'manifest_storage' => [
        'failed' => 'The local storage disk is not writable for render-profile manifests.',
        'label' => 'Frontend Optimizer manifest storage',
        'passed' => 'The local storage disk is writable for render-profile manifests.',
        'remediation' => 'Check filesystem permissions on the configured manifest path so render profiles can be persisted.',
    ],
    'queue_driver' => [
        'failed' => 'Automatic critical-CSS generation is enabled while the queue driver is "sync"; generation would run the real browser inside the public request.',
        'label' => 'Frontend Optimizer generation queue driver',
        'passed' => 'Critical-CSS generation is dispatched to an asynchronous queue.',
        'remediation' => 'Configure a non-sync queue connection or disable automatic critical-CSS generation so the Playwright generator runs out of band.',
    ],
    'renderer_binding' => [
        'failed' => 'The public asset manifest renderer is not bound to the Frontend Optimizer; pages render with the default renderer and receive no optimization.',
        'label' => 'Frontend Optimizer asset renderer binding',
        'passed' => 'The public asset manifest renderer is bound to the Frontend Optimizer.',
        'remediation' => 'Ensure the Frontend Optimizer package is installed so its service provider rebinds the FrontendResourcePlanRenderer contract.',
    ],
];
