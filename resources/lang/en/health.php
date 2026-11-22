<?php

declare(strict_types=1);

return [
    'state_unverified' => 'Unverified',
    'storage_unverified' => 'Storage writability has not been verified. No probe file was written.',
    'storage_probe' => 'Run capell:frontend-optimizer:status --probe-storage to write and remove temporary probe files.',
    'artifact_state' => [
        'awaiting_first_render' => 'Awaiting the first render on the current release. Only profiles from a previous build exist for this URL, so there is no generated CSS to judge yet.',
        'awaiting_bypass_hint' => 'Configure the HTML cache internal bypass header and secret and the private request origin so the status repair can render this URL, or open it once on this release.',
        'awaiting_overdue' => 'Still awaiting the first render on the current release after the grace window. Only profiles from a previous build exist for this URL.',
        'awaiting_remediation' => 'Run capell:frontend-optimizer:status --repair to render the URL on this release, or open it once; then confirm the queue worker is running.',
        'empty_disabled' => 'Critical CSS automatic generation is disabled, so no public URLs are expected to be enrolled.',
        'empty_failed' => 'Critical CSS automatic generation is enabled, but no public URLs have enrolled for generation.',
        'empty_label' => 'Frontend Optimiser: generated CSS available for public URLs',
        'failed' => 'State: :state. Bytes: :bytes/:limit. Attempts: :attempts. Next attempt: :next. Retry exhausted: :exhausted.',
        'generation_paused' => 'Paused. A deployment has paused critical CSS generation, so this URL has no usable CSS yet and loads its full stylesheet in the meantime. It is checked normally once the pause ends. Attempts: :attempts.',
        'generation_pending' => 'Generating. The artifact was created recently and has no usable CSS yet, so the page loads its full stylesheet in the meantime. Attempts: :attempts of :limit. Next attempt: :next. This becomes a failure if nothing is generated within the grace window.',
        'label' => 'Frontend Optimiser: generated CSS ready for :url',
        'passed' => 'A validated :bytes byte artifact exists. Generation attempts: :attempts.',
        'truncated' => 'Degraded: the validated artifact was truncated to the ranked rules that fit the inline budget. Bytes: :bytes/:limit. Attempts: :attempts.',
        'remediation' => 'Run capell:frontend-optimizer:status --repair, confirm the queue worker is running, and inspect the reported attempt/backoff state.',
    ],
    'state_awaiting' => 'Awaiting render',
    'state_generating' => 'Generating',
    'state_paused' => 'Paused',
    'values' => [
        'no' => 'no',
        'not_scheduled' => 'not scheduled',
        'yes' => 'yes',
    ],
    'artifact_storage' => [
        'failed' => 'Critical CSS artifact or render profile storage is missing.',
        'label' => 'Frontend Optimiser: generated CSS database tables present',
        'passed' => 'Critical CSS artifact and render profile storage is available.',
        'remediation' => 'Run the Capell migrations before checking or repairing critical CSS artifacts.',
    ],
    'critical_css_storage' => [
        'failed' => 'The local storage disk is not writable for generated critical CSS.',
        'label' => 'Frontend Optimiser: generated CSS storage writable',
        'passed' => 'The local storage disk is writable for generated critical CSS.',
        'remediation' => 'Make the configured critical CSS path writable by the generation worker so generated CSS can be saved.',
    ],
    'generator' => [
        'failed' => 'The configured Node/Playwright critical CSS generator is not ready.',
        'label' => 'Frontend Optimiser: CSS generation tools available',
        'passed' => 'The configured Node command, generator script, Playwright package, and browser executable are present.',
        'remediation' => 'Ensure the configured Node binary runs, the generator script exists, JavaScript dependencies are installed, and the Playwright browser executable is installed for the generation worker.',
    ],
    'manifest_storage' => [
        'failed' => 'The local storage disk is not writable for render-profile manifests.',
        'label' => 'Frontend Optimiser: render profile storage writable',
        'passed' => 'The local storage disk is writable for render-profile manifests.',
        'remediation' => 'Make the configured manifest path writable by the generation worker so render-profile manifests can be saved.',
    ],
    'queue_driver' => [
        'failed' => 'Automatic critical-CSS generation requires a durable worker queue; the configured driver is unsupported.',
        'label' => 'Frontend Optimiser: background generation queue configured',
        'passed' => 'Automatic critical-CSS generation is disabled or uses a durable worker queue.',
        'remediation' => 'Configure a database, redis, sqs or beanstalkd queue connection and worker, or disable automatic critical-CSS generation.',
    ],
    'renderer_binding' => [
        'failed' => 'The public asset manifest renderer is not bound to the Frontend Optimiser; pages render with the default renderer and receive no optimisation.',
        'label' => 'Frontend Optimiser: optimised assets renderer active',
        'passed' => 'The public asset manifest renderer is bound to the Frontend Optimiser.',
        'remediation' => 'Ensure the Frontend Optimiser package is installed so its service provider rebinds the FrontendResourcePlanRenderer contract.',
    ],
];
