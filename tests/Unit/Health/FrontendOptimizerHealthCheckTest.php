<?php

declare(strict_types=1);

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    Config::set('queue.default', 'database');
    Config::set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerNodeBinary());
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

it('reports a compatible capell api version', function (): void {
    expect(FrontendOptimizerHealthCheck::compatibleCapellApiVersion())->toBe('^1.0');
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

it('passes the storage disk check when the local disk is writable', function (): void {
    $check = new FrontendOptimizerHealthCheck;

    expect($check->storageDiskIsWritable())->toBeTrue()
        ->and($check->manifestStorageWritableCheck()->passed)->toBeTrue()
        ->and($check->criticalCssStorageWritableCheck()->passed)->toBeTrue();
});

it('passes the generator readiness check when node, script, and playwright declaration are present', function (): void {
    $check = new FrontendOptimizerHealthCheck;

    expect($check->nodeBinaryCanRun())->toBeTrue()
        ->and($check->generatorScriptExists())->toBeTrue()
        ->and($check->playwrightDependencyIsDeclared())->toBeTrue()
        ->and($check->generatorReadinessCheck()->passed)->toBeTrue();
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

    expect($check->generationRunsOnSyncQueue())->toBeTrue()
        ->and($check->generationQueueDriverCheck()->passed)->toBeFalse()
        ->and(FrontendOptimizerHealthCheck::passed())->toBeFalse();
});

it('passes the generation queue check when automatic generation is disabled even on the sync queue', function (): void {
    Config::set('queue.default', 'sync');
    Config::set('queue.connections.sync.driver', 'sync');
    Config::set('capell-frontend-optimizer.enabled', false);

    $check = new FrontendOptimizerHealthCheck;

    expect($check->generationRunsOnSyncQueue())->toBeFalse()
        ->and($check->generationQueueDriverCheck()->passed)->toBeTrue();
});
