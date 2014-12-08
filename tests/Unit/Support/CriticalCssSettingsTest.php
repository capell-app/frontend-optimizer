<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\PlaywrightWaitStrategy;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

it('validates capture concurrency as a positive integer', function (mixed $value, int $expected): void {
    config()->set('capell-frontend-optimizer.playwright.capture_concurrency', $value);

    expect(resolve(CriticalCssSettings::class)->captureConcurrency())->toBe($expected);
})->with([
    'serial' => [1, 1],
    'default' => [4, 4],
    'environment string' => ['2', 2],
    'higher limit' => [8, 8],
]);

it('falls back to the default capture concurrency for an invalid setting instead of failing generation', function (mixed $value): void {
    config()->set('capell-frontend-optimizer.playwright.capture_concurrency', $value);
    $log = Log::spy();

    expect(resolve(CriticalCssSettings::class)->captureConcurrency())->toBe(4);
    $log->shouldHaveReceived('warning')->once();
})->with([0, -1, '0', '-2', 'invalid', '', 1.5, true, null]);

it('loads the capture concurrency environment setting with the unchanged default', function (string|false $value, int|string $expected): void {
    $script = 'require "vendor/autoload.php"; $config = require "packages/frontend-optimizer/config/capell-frontend-optimizer.php"; echo json_encode($config["playwright"]["capture_concurrency"] ?? null, JSON_THROW_ON_ERROR);';
    $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 5), [
        'CAPELL_FRONTEND_OPTIMIZER_CAPTURE_CONCURRENCY' => $value,
    ]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
    'default' => [false, 4],
    'configured' => ['2', '2'],
]);

it('normalizes critical css settings from persisted settings values', function (): void {
    app()->instance(FrontendOptimizerSettings::class, frontendOptimizerSettings([
        'enable_critical_css' => true,
        'automatic_generation' => true,
        'profile_scope' => OptimizationScope::PageUrl->value,
        'viewports' => [
            '390x844',
            ['width' => 1440, 'height' => 900],
            ['width' => '768', 'height' => '1024'],
            ['width' => 0, 'height' => 900],
            'invalid',
        ],
        'fold_multiplier' => 0.0,
        'extra_fold_pixels' => -20,
        'playwright_wait_strategy' => 'paint',
        'playwright_timeout' => 0,
        'max_inline_css_bytes' => 0,
    ]));

    $settings = resolve(CriticalCssSettings::class);

    expect($settings->enabled())->toBeTrue()
        ->and($settings->automaticGenerationEnabled())->toBeTrue()
        ->and($settings->scope())->toBe(OptimizationScope::PageUrl)
        ->and($settings->viewports())->toBe([
            ['width' => 390, 'height' => 844],
            ['width' => 1440, 'height' => 900],
            ['width' => 768, 'height' => 1024],
        ])
        ->and($settings->foldMultiplier())->toBe(0.1)
        ->and($settings->extraFoldPixels())->toBe(0)
        ->and($settings->playwrightWaitStrategy())->toBe('domcontentloaded')
        ->and($settings->playwrightTimeout())->toBe(1)
        ->and($settings->maxInlineCssBytes())->toBe(1);
});

it('labels supported playwright wait strategies from an enum', function (): void {
    expect(PlaywrightWaitStrategy::Load->getLabel())->toBe(__('capell-frontend-optimizer::settings.playwright_wait_strategy_load'))
        ->and(PlaywrightWaitStrategy::DomContentLoaded->getLabel())->toBe(__('capell-frontend-optimizer::settings.playwright_wait_strategy_domcontentloaded'))
        ->and(PlaywrightWaitStrategy::NetworkIdle->getLabel())->toBe(__('capell-frontend-optimizer::settings.playwright_wait_strategy_networkidle'));
});

it('falls back to config values when settings cannot be resolved', function (): void {
    app()->bind(FrontendOptimizerSettings::class, static function (): never {
        throw new RuntimeException('Settings are unavailable.');
    });

    config()->set('capell-frontend-optimizer.enabled', true);
    config()->set('capell-frontend-optimizer.scope', OptimizationScope::RenderProfile->value);
    config()->set('capell-frontend-optimizer.playwright.timeout', 45);
    config()->set('capell-frontend-optimizer.playwright.viewports', [
        ['width' => 1024, 'height' => 768],
    ]);

    $settings = resolve(CriticalCssSettings::class);

    expect($settings->enabled())->toBeTrue()
        ->and($settings->scope())->toBe(OptimizationScope::RenderProfile)
        ->and($settings->viewports())->toBe([
            ['width' => 1024, 'height' => 768],
        ])
        ->and($settings->playwrightTimeout())->toBe(45);
});

it('detects page type opt out metadata across supported context shapes', function (array $context): void {
    $settings = resolve(CriticalCssSettings::class);

    expect($settings->pageTypeDisablesCriticalCss($context))->toBeTrue()
        ->and($settings->profileDisablesCriticalCss(['context' => $context]))->toBeTrue();
})->with([
    'frontend context meta' => [[
        'meta' => [
            'frontend_optimizer' => ['disable_critical_css' => true],
        ],
    ]],
    'page type meta' => [[
        'page_type' => [
            'meta' => [
                'frontend_optimizer' => ['disable_critical_css' => true],
            ],
        ],
    ]],
    'legacy page type meta' => [[
        'page_type_meta' => [
            'frontend_optimizer' => ['disable_critical_css' => true],
        ],
    ]],
]);

it('keeps critical css enabled for malformed or false opt out metadata', function (): void {
    $settings = resolve(CriticalCssSettings::class);

    expect($settings->pageTypeDisablesCriticalCss([
        'page_type_meta' => [
            'frontend_optimizer' => ['disable_critical_css' => 'true'],
        ],
    ]))->toBeFalse()
        ->and($settings->profileDisablesCriticalCss(null))->toBeFalse()
        ->and($settings->profileDisablesCriticalCss(['context' => 'invalid']))->toBeFalse();
});

/** @param array<string, mixed> $overrides */
function frontendOptimizerSettings(array $overrides = []): FrontendOptimizerSettings
{
    $reflection = new ReflectionClass(FrontendOptimizerSettings::class);
    $settings = $reflection->newInstanceWithoutConstructor();
    assert($settings instanceof FrontendOptimizerSettings);

    foreach (array_merge([
        'enable_critical_css' => true,
        'automatic_generation' => true,
        'profile_scope' => OptimizationScope::Layout->value,
        'viewports' => ['390x844', '1440x900'],
        'fold_multiplier' => 1.0,
        'extra_fold_pixels' => 0,
        'playwright_wait_strategy' => 'networkidle',
        'playwright_timeout' => 120,
        'max_inline_css_bytes' => 20000,
    ], $overrides) as $key => $value) {
        $settings->{$key} = $value;
    }

    return $settings;
}
