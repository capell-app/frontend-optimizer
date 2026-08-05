<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Illuminate\Support\Env;

return [
    'enabled' => true,

    'route_critical_css' => false,

    'scope' => OptimizationScope::PageUrl->value,

    'coverage_cache_seconds' => 60,

    'generation_claim_timeout_seconds' => 900,

    'queue' => Env::get('CAPELL_FRONTEND_OPTIMIZER_QUEUE', 'default'),

    'generation_retry' => [
        'max_attempts' => 8,
        'delays_seconds' => [60, 300, 900, 3600, 21600, 86400],
    ],

    'blocking_warning_ttl_seconds' => 3600,

    // Bump this only when public template structure changes without changing
    // the fingerprinted frontend asset plan.
    'template_version' => '1',

    'critical_eligible_handles' => [
        'theme-foundation:css',
    ],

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
        'allow_private_network_targets' => Env::get(
            'CAPELL_FRONTEND_OPTIMIZER_ALLOW_PRIVATE_TARGETS',
            Env::get('APP_ENV') === 'local',
        ),
        'private_target_address' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_TARGET_ADDRESS'),
        'private_target_scheme' => Env::get('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_TARGET_SCHEME'),
        'node_binary' => Env::get('CAPELL_FRONTEND_OPTIMIZER_NODE', 'node'),
        'browsers_path' => Env::get('PLAYWRIGHT_BROWSERS_PATH'),
        'script' => Env::get('CAPELL_FRONTEND_OPTIMIZER_SCRIPT'),
        'timeout' => 120,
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
