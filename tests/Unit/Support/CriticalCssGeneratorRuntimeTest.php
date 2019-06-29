<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\CriticalCssGeneratorRuntime;
use Illuminate\Support\Facades\Cache;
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

it('reuses executable probes across runtime instances without changing the fingerprint', function (): void {
    $runtime = configureCriticalCssGeneratorRuntime('v22.1.0');
    $first = $runtime->fingerprint();

    expect($first)->toBeString()->not->toBe('');

    $second = resolve(CriticalCssGeneratorRuntime::class)->fingerprint();

    expect($second)->toBe($first)
        ->and(substr_count(File::get(storage_path('framework/testing/critical-css-runtime/probes.log')), "probe\n"))->toBe(2);
});

it('still detects changed generator content and browser availability with cached probes', function (): void {
    $runtime = configureCriticalCssGeneratorRuntime('v22.1.0');
    $first = $runtime->fingerprint();
    $directory = storage_path('framework/testing/critical-css-runtime');

    File::put($directory . '/generate-critical-css.mjs', 'export const generator = false;');
    $changedGenerator = $runtime->fingerprint();

    expect($changedGenerator)->toBeString()->not->toBe($first);

    File::delete($directory . '/chromium');

    expect($runtime->fingerprint())->toBeString()->not->toBe($changedGenerator)
        ->and(substr_count(File::get($directory . '/probes.log'), "probe\n"))->toBe(2);
});

it('can identify the runtime when the probe cache cannot be read', function (): void {
    $runtime = configureCriticalCssGeneratorRuntime('v22.1.0');
    Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('Cache unavailable'));

    expect($runtime->fingerprint())->toBeString()->not->toBe('')
        ->and(substr_count(File::get(storage_path('framework/testing/critical-css-runtime/probes.log')), "probe\n"))->toBe(2);
});

it('retains a successful identity when the probe cache cannot be written', function (): void {
    $runtime = configureCriticalCssGeneratorRuntime('v22.1.0');
    Cache::shouldReceive('get')->once()->andReturnNull();
    Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('Cache unavailable'));

    expect($runtime->fingerprint())->toBeString()->not->toBe('');
});

it('probes again instead of accepting an empty cached runtime identity', function (): void {
    $runtime = configureCriticalCssGeneratorRuntime('v22.1.0');
    Cache::shouldReceive('get')->once()->andReturn(['node_version' => '', 'browser_executable' => '']);
    Cache::shouldReceive('put')->once();

    expect($runtime->fingerprint())->toBeString()->not->toBe('')
        ->and(substr_count(File::get(storage_path('framework/testing/critical-css-runtime/probes.log')), "probe\n"))->toBe(2);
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
    File::delete($directory . '/probes.log');
    File::put($browserPath, 'browser');
    File::put($scriptPath, 'export const generator = true;');
    File::put($nodePath, implode(PHP_EOL, [
        '#!/bin/sh',
        "printf '%s\\n' probe >> " . escapeshellarg($directory . '/probes.log'),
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
