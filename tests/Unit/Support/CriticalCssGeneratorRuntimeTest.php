<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\CriticalCssGeneratorRuntime;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;

it('fingerprints the configured generator and executable runtime', function (): void {
    $runtime = configureCriticalCssGeneratorRuntime('v22.1.0');
    $first = $runtime->fingerprint();

    expect($first)->toBeString()->not->toBe('');

    $runtime = configureCriticalCssGeneratorRuntime('v22.2.0');

    expect($runtime->fingerprint())->toBeString()->not->toBe($first);
});

it('returns no fingerprint when the configured runtime is unavailable', function (): void {
    config()->set('capell-frontend-optimizer.playwright.node_binary', storage_path('missing-node'));

    expect(resolve(CriticalCssGeneratorRuntime::class)->fingerprint())->toBeNull();
});

it('returns no fingerprint when executable discovery cannot fork', function (): void {
    $directory = storage_path('framework/testing/critical-css-runtime-fork');
    $scriptPath = $directory . '/generate-critical-css.mjs';

    File::ensureDirectoryExists($directory);
    File::put($scriptPath, 'export const generator = true;');
    config()->set('capell-frontend-optimizer.playwright.node_binary', 'node');
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);

    $finder = Mockery::mock(ExecutableFinder::class);
    $finder->shouldReceive('find')
        ->once()
        ->with('node')
        ->andThrow(new ErrorException('exec(): Unable to fork [command -v -- \'node\']'));

    app()->instance(ExecutableFinder::class, $finder);
    app()->forgetInstance(CriticalCssGeneratorRuntime::class);

    expect(resolve(CriticalCssGeneratorRuntime::class)->fingerprint())->toBeNull();
});

function configureCriticalCssGeneratorRuntime(string $nodeVersion): CriticalCssGeneratorRuntime
{
    $directory = storage_path('framework/testing/critical-css-runtime');
    $nodePath = $directory . '/node';
    $browserPath = $directory . '/chromium';
    $scriptPath = $directory . '/generate-critical-css.mjs';

    File::ensureDirectoryExists($directory);
    File::put($browserPath, 'browser');
    File::put($scriptPath, 'export const generator = true;');
    File::put($nodePath, implode(PHP_EOL, [
        '#!/bin/sh',
        'if [ "$1" = "--version" ]; then',
        "  printf '%s' " . escapeshellarg($nodeVersion),
        'else',
        "  printf '%s' " . escapeshellarg($browserPath),
        'fi',
    ]));
    chmod($nodePath, 0755);

    config()->set('capell-frontend-optimizer.playwright.node_binary', $nodePath);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    app()->forgetInstance(CriticalCssGeneratorRuntime::class);

    return resolve(CriticalCssGeneratorRuntime::class);
}
