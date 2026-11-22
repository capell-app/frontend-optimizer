<?php

declare(strict_types=1);

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\RenderedFrontendResourcesData;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Contracts\OptimizingFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Storage::fake('local');
    Config::set('queue.default', 'database');
    Config::set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerNodeBinary());
    Config::set('capell-frontend-optimizer.playwright.browsers_path', storage_path('framework/testing/frontend-optimizer-browsers'));
    installFrontendOptimizerTestBrowser();
});

function frontendOptimizerNodeBinary(): string
{
    $candidates = array_filter([
        getenv('CAPELL_FRONTEND_OPTIMIZER_NODE') ?: null,
        '/opt/homebrew/bin/node',
        '/usr/local/bin/node',
        getenv('HOME') !== false ? getenv('HOME') . '/.nvm/versions/node/v22.18.0/bin/node' : null,
        'node',
    ]);

    foreach ($candidates as $candidate) {
        if ($candidate === 'node' || is_executable($candidate)) {
            return $candidate;
        }
    }

    return 'node';
}

function installFrontendOptimizerTestBrowser(): void
{
    $browsersPath = config('capell-frontend-optimizer.playwright.browsers_path');

    if (! is_string($browsersPath) || $browsersPath === '') {
        return;
    }

    File::deleteDirectory($browsersPath);
    $process = new Process(
        [frontendOptimizerNodeBinary(), '-e', "process.stdout.write(require('playwright').chromium.executablePath())"],
        dirname(__DIR__, 3),
        ['PLAYWRIGHT_BROWSERS_PATH' => $browsersPath],
    );
    $process->mustRun();

    $executable = trim($process->getOutput());
    File::ensureDirectoryExists(dirname($executable));
    File::put($executable, '#!/bin/sh');
    chmod($executable, 0755);
}

it('reports a compatible capell api version', function (): void {
    expect(FrontendOptimizerHealthCheck::compatibleCapellApiVersion())->toBe('^1.0');
});

it('writes and removes probe files only when storage probing is requested', function (): void {
    $realDisk = Storage::disk('local');
    $disk = Mockery::mock($realDisk);
    $disk->shouldReceive('put')->twice()->andReturnUsing(fn (string $path, string $contents): bool => $realDisk->put($path, $contents) === true);
    $disk->shouldReceive('delete')->twice()->andReturnUsing(fn (string $path): bool => $realDisk->delete($path));
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    $results = FrontendOptimizerHealthCheck::runDiagnostics(probeStorage: true);

    expect($realDisk->allFiles())->toBe([])
        ->and($results->contains(static fn (DoctorCheckResultData $result): bool => ($result->evidence['state'] ?? null) === 'unverified'))->toBeFalse();
});

it('runs real diagnostics returning check results', function (): void {
    $results = FrontendOptimizerHealthCheck::runDiagnostics();

    expect($results)->toHaveCount(7)
        ->and($results->every(static fn (mixed $result): bool => $result instanceof DoctorCheckResultData))->toBeTrue();
});

it('passes with no enrolled urls when automatic generation is disabled', function (): void {
    Config::set('capell-frontend-optimizer.enabled', false);
    $results = FrontendOptimizerHealthCheck::runDiagnostics();

    expect(FrontendOptimizerHealthCheck::passed())->toBeTrue()
        ->and($results->every(static fn (DoctorCheckResultData $result): bool => $result->passed))->toBeTrue();
});

it('fails with no enrolled urls when automatic generation is enabled', function (): void {
    $results = FrontendOptimizerHealthCheck::runDiagnostics();
    $artifactCheck = $results->first(static fn (DoctorCheckResultData $result): bool => $result->id === 'frontend-optimizer.artifact-state.empty');

    expect($artifactCheck)->toBeInstanceOf(DoctorCheckResultData::class)
        ->and($artifactCheck?->passed)->toBeFalse()
        ->and(FrontendOptimizerHealthCheck::passed())->toBeFalse();
});

it('fails the renderer binding check when the default renderer is bound', function (): void {
    app()->instance(FrontendResourcePlanRenderer::class, resolve(DefaultFrontendResourcePlanRenderer::class));

    $check = new FrontendOptimizerHealthCheck;

    expect($check->optimizerRendererIsBound())->toBeFalse()
        ->and($check->rendererBindingCheck()->passed)->toBeFalse()
        ->and(FrontendOptimizerHealthCheck::passed())->toBeFalse();
});

it('accepts a decorator that retains the optimizer renderer contract', function (): void {
    $fallback = resolve(DefaultFrontendResourcePlanRenderer::class);
    app()->instance(FrontendResourcePlanRenderer::class, new readonly class($fallback) implements FrontendResourcePlanRenderer, OptimizingFrontendResourcePlanRenderer
    {
        public function __construct(private DefaultFrontendResourcePlanRenderer $renderer) {}

        public function render(
            FrontendResourcePlanData $plan,
            FrontendResourceContextData $context,
        ): RenderedFrontendResourcesData {
            return $this->renderer->render($plan, $context);
        }
    });

    $check = new FrontendOptimizerHealthCheck;

    expect($check->optimizerRendererIsBound())->toBeTrue()
        ->and($check->rendererBindingCheck()->passed)->toBeTrue();
});

it('passes the storage disk check when the local disk is writable', function (): void {
    $check = new FrontendOptimizerHealthCheck;

    expect($check->storageDiskIsWritable())->toBeTrue()
        ->and($check->manifestStorageWritableCheck()->passed)->toBeTrue()
        ->and($check->criticalCssStorageWritableCheck()->passed)->toBeTrue();
});

it('passes the generator readiness check when node, script, playwright declaration, and browser executable are present', function (): void {
    $check = new FrontendOptimizerHealthCheck;

    expect($check->nodeBinaryCanRun())->toBeTrue()
        ->and($check->generatorScriptExists())->toBeTrue()
        ->and($check->playwrightDependencyIsDeclared())->toBeTrue()
        ->and($check->browserExecutableExists())->toBeTrue()
        ->and($check->generatorReadinessCheck()->passed)->toBeTrue();
});

it('fails the generator readiness check when the browser executable is missing', function (): void {
    $browsersPath = storage_path('framework/testing/frontend-optimizer-missing-browsers');
    File::deleteDirectory($browsersPath);
    Config::set('capell-frontend-optimizer.playwright.browsers_path', $browsersPath);

    $check = new FrontendOptimizerHealthCheck;

    expect($check->playwrightDependencyIsDeclared())->toBeTrue()
        ->and($check->browserExecutableExists())->toBeFalse()
        ->and($check->generatorIsReady())->toBeFalse()
        ->and($check->generatorReadinessCheck()->passed)->toBeFalse();
});

it('fails the generator readiness check when the configured script is missing', function (): void {
    Config::set('capell-frontend-optimizer.playwright.script', __DIR__ . '/missing-generate-critical-css.mjs');

    $check = new FrontendOptimizerHealthCheck;

    expect($check->generatorScriptExists())->toBeFalse()
        ->and($check->generatorIsReady())->toBeFalse()
        ->and($check->generatorReadinessCheck()->passed)->toBeFalse()
        ->and(FrontendOptimizerHealthCheck::passed())->toBeFalse();
});

it('fails the generation queue check when generation is enabled on the sync queue', function (): void {
    Config::set('queue.default', 'sync');
    Config::set('queue.connections.sync.driver', 'sync');

    $check = new FrontendOptimizerHealthCheck;

    expect($check->generationQueueIsUnsafe())->toBeTrue()
        ->and($check->generationQueueDriverCheck()->passed)->toBeFalse()
        ->and(FrontendOptimizerHealthCheck::passed())->toBeFalse();
});

it('passes the generation queue check when automatic generation is disabled even on the sync queue', function (): void {
    Config::set('queue.default', 'sync');
    Config::set('queue.connections.sync.driver', 'sync');
    Config::set('capell-frontend-optimizer.enabled', false);

    $check = new FrontendOptimizerHealthCheck;

    expect($check->generationQueueIsUnsafe())->toBeFalse()
        ->and($check->generationQueueDriverCheck()->passed)->toBeTrue();
});

it('reports generation queue safety by its durable driver', function (mixed $driver, bool $safe): void {
    Config::set('queue.default', 'critical-css');
    Config::set('queue.connections.critical-css', [
        'driver' => $driver,
        'connections' => ['database', 'deferred'],
    ]);

    expect((new FrontendOptimizerHealthCheck)->generationQueueDriverCheck()->passed)->toBe($safe);
})->with([
    'database' => ['database', true],
    'redis' => ['redis', true],
    'sqs' => ['sqs', true],
    'beanstalkd' => ['beanstalkd', true],
    'sync' => ['sync', false],
    'deferred' => ['deferred', false],
    'background' => ['background', false],
    'failover to deferred' => ['failover', false],
    'unknown' => ['custom', false],
    'missing' => [null, false],
]);
