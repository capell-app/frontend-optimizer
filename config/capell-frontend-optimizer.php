<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Illuminate\Support\Env;

return [
    'enabled' => true,

    'route_critical_css' => false,

    'scope' => OptimizationScope::PageUrl->value,

    'coverage_cache_seconds' => 60,

    // A public URL whose profiles all belong to a previous build is a warning,
    // not a failure, for this long after the release switch (or after it was
    // first seen waiting) while repair cannot run, and until a repair run has
    // requested it. Each repair run renders URLs one at a time for at most the
    // time budget.
    'awaiting_first_render' => [
        'grace_minutes' => Env::get('CAPELL_FRONTEND_OPTIMIZER_AWAITING_GRACE_MINUTES', 60),
        'repair_time_budget_seconds' => Env::get('CAPELL_FRONTEND_OPTIMIZER_AWAITING_REPAIR_BUDGET_SECONDS', 900),
        'request_timeout_seconds' => 10,
    ],

    'generation_claim_timeout_seconds' => 900,

    // A promotion invalidates the site-wide output cache once generation is no longer
    // queued or running, checking every poll interval, and no later than the maximum
    // wait during a long batch, so the stale queue is not refilled after every artefact.
    'critical_css_invalidation' => [
        'max_wait_seconds' => 900,
        'poll_seconds' => 60,
    ],

    'queue' => Env::get('CAPELL_FRONTEND_OPTIMIZER_QUEUE', 'default'),

    'release' => [
        // Deployments use the immutable release artifact as the runtime
        // identity. The live path may be supplied explicitly when the
        // application does not use the conventional releases/current layout.
        'manifest_path' => Env::get('CAPELL_FRONTEND_OPTIMIZER_RELEASE_MANIFEST_PATH', '.capell-release-artifact.json'),
        'live_manifest_path' => Env::get('CAPELL_FRONTEND_OPTIMIZER_LIVE_RELEASE_MANIFEST_PATH'),
        'identity' => Env::get('CAPELL_FRONTEND_OPTIMIZER_RELEASE_IDENTITY'),
        'live_identity' => Env::get('CAPELL_FRONTEND_OPTIMIZER_LIVE_RELEASE_IDENTITY'),
        'worker_identity' => Env::get('CAPELL_FRONTEND_OPTIMIZER_WORKER_RELEASE_IDENTITY'),
    ],

    'generation_retry' => [
        'max_attempts' => 8,
        'delays_seconds' => [60, 300, 900, 3600, 21600, 86400],
    ],

    'blocking_warning_ttl_seconds' => 3600,

    // Bump this only when public template structure changes without changing
    // the fingerprinted frontend asset plan.
    'template_version' => '1',

    'pruning' => [
        // Failed profiles are debris rather than history, so they clear on a
        // much shorter horizon than the general retention window.
        'failed_retention_hours' => 24,
    ],

    'paths' => [
        'manifests' => 'capell/frontend-optimizer/manifests',
        'critical_css' => 'capell/frontend-optimizer/critical-css',
    ],

    'playwright' => [
        // Loopback origin that reaches this host's origin renderer directly.
        'private_request_origin' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN'),
        'capture_concurrency' => Env::get('CAPELL_FRONTEND_OPTIMIZER_CAPTURE_CONCURRENCY', 4),
        // Keep one generator process (and its browser) between artifacts in the same PHP
        // process, so a batch starts Node and Chromium once. Applies to the bundled script.
        'reuse_worker' => Env::get('CAPELL_FRONTEND_OPTIMIZER_REUSE_WORKER', true),
        // Seconds an unused worker keeps its browser before it exits.
        'worker_idle_seconds' => Env::get('CAPELL_FRONTEND_OPTIMIZER_WORKER_IDLE_SECONDS', 60),
        // Jobs one worker takes before a fresh one replaces it, which caps the memory Node
        // and Chromium grow over a long run. 0 keeps a worker until it idles out.
        'worker_max_jobs' => Env::get('CAPELL_FRONTEND_OPTIMIZER_WORKER_MAX_JOBS', 50),
        // URL path patterns a capture never requests (`*` matches anything), for GETs that
        // have side effects such as starting a session or setting a cookie. A package whose
        // pages call one adds it here; the optimizer ships none.
        'blocked_request_paths' => [],
        'target_headers' => (static function (): array {
            $raw = Env::get('CAPELL_FRONTEND_OPTIMIZER_TARGET_HEADERS_JSON');

            if (! is_string($raw) || trim($raw) === '') {
                return [];
            }

            $headers = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($headers) || array_is_list($headers)) {
                throw new InvalidArgumentException('CAPELL_FRONTEND_OPTIMIZER_TARGET_HEADERS_JSON must be a JSON object.');
            }

            foreach ($headers as $name => $value) {
                if (
                    ! is_string($name)
                    || trim($name) === ''
                    || ! is_string($value)
                    || $value === ''
                    || strtolower($name) === 'host'
                ) {
                    throw new InvalidArgumentException('CAPELL_FRONTEND_OPTIMIZER_TARGET_HEADERS_JSON must contain non-empty string values and must not set Host.');
                }
            }

            return $headers;
        })(),
        'allow_private_network_targets' => Env::get(
            'CAPELL_FRONTEND_OPTIMIZER_ALLOW_PRIVATE_TARGETS',
            Env::get('APP_ENV') === 'local',
        ),
        'private_target_address' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_TARGET_ADDRESS'),
        'private_target_scheme' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_TARGET_SCHEME'),
        'private_request_basic_auth' => [
            // Keep this disabled unless a staging origin is explicitly protected
            // by HTTP Basic authentication. The credential is passed to the
            // short-lived Playwright process, never written into its payload.
            'enabled' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH_ENABLED', false),
            'username' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH_USERNAME'),
            'password' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH_PASSWORD'),
        ],
        'node_binary' => Env::get('CAPELL_FRONTEND_OPTIMIZER_NODE', 'node'),
        'browsers_path' => Env::get('PLAYWRIGHT_BROWSERS_PATH'),
        'script' => Env::get('CAPELL_FRONTEND_OPTIMIZER_SCRIPT'),
        'timeout' => 120,
        // Seconds one page navigation may take before it is retried (up to three attempts).
        // Above Playwright's 30 second default so a contended host does not fail a capture.
        'navigation_timeout' => 60,
        'viewports' => [
            ['width' => 390, 'height' => 844],
            ['width' => 768, 'height' => 1024],
            ['width' => 1440, 'height' => 900],
        ],
    ],

    'images' => [
        'enabled' => true,
        'widths' => [320, 640, 960, 1280, 1600],
        'formats' => ['avif', 'webp'],
        'width_parameter' => 'w',
        'format_parameter' => 'format',
        'quality_parameter' => 'q',
        'quality' => 82,
    ],
];
