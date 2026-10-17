<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\ResolveCriticalCssUrlStatusesAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerRecoveryScheduleContribution;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssGeneratorRuntime;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'database');
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerStatusNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.browsers_path', storage_path('framework/testing/frontend-optimizer-status-browsers'));
    installFrontendOptimizerStatusBrowser();
});

function frontendOptimizerStatusNodeBinary(): string
{
    foreach (['/opt/homebrew/bin/node', '/usr/local/bin/node', 'node'] as $candidate) {
        if ($candidate === 'node' || is_executable($candidate)) {
            return $candidate;
        }
    }

    return 'node';
}

function installFrontendOptimizerStatusBrowser(): void
{
    $browsersPath = config('capell-frontend-optimizer.playwright.browsers_path');

    if (! is_string($browsersPath) || $browsersPath === '') {
        return;
    }

    File::deleteDirectory($browsersPath);
    $process = new Process(
        [frontendOptimizerStatusNodeBinary(), '-e', "process.stdout.write(require('playwright').chromium.executablePath())"],
        dirname(__DIR__, 3),
        ['PLAYWRIGHT_BROWSERS_PATH' => $browsersPath],
    );
    $process->mustRun();

    $executable = trim($process->getOutput());
    File::ensureDirectoryExists(dirname($executable));
    File::put($executable, '#!/bin/sh');
    chmod($executable, 0755);
}

/** @return array<string, mixed> */
function frontendOptimizerStatusSignature(
    string $url,
    int $maxBytes = 1000,
    ?string $generatorFingerprint = null,
): array {
    return [
        'assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/theme.css',
            'slot' => 'above_fold',
        ]],
        'critical_css' => array_filter([
            'enabled' => true,
            'generator_fingerprint' => $generatorFingerprint,
            'max_inline_css_bytes' => $maxBytes,
        ], static fn (mixed $value): bool => $value !== null),
        'context' => ['url' => $url],
        'urls' => [$url],
    ];
}

function createFrontendOptimizerStatusArtifact(
    string $url,
    string $status,
    ?string $path = null,
    int $attempts = 0,
    int $maxBytes = 1000,
    string $hashSuffix = '',
    ?string $generatorFingerprint = null,
): FrontendCriticalCssArtifact {
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => $path,
        'generation_attempts' => $attempts,
        'hash' => hash('sha256', $url . $hashSuffix),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => frontendOptimizerStatusSignature($url, $maxBytes, $generatorFingerprint),
        'status' => $status,
    ]);
    FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->id,
        'critical_css_path' => $path,
        'hash' => hash('sha256', 'profile:' . $url . $hashSuffix),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => frontendOptimizerStatusSignature($url, $maxBytes, $generatorFingerprint),
        'status' => $status,
    ]);

    return $artifact;
}

function putFrontendOptimizerStatusCss(string $path, string $css, bool $validManifest = true): void
{
    Storage::disk('local')->put($path, $css);

    if (! $validManifest) {
        return;
    }

    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/theme.css'],
        'activated_stylesheet_paths' => ['/build/theme.css'],
        'readable_stylesheet_paths' => ['/build/theme.css'],
        'stylesheet_rule_count' => 10,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
}

function frontendOptimizerRecoveryManifestCommand(): string
{
    $manifest = json_decode(File::get(__DIR__ . '/../../../capell.json'), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($manifest) || ! is_array($manifest['contributes'] ?? null)) {
        throw new RuntimeException('Expected manifest contributions.');
    }

    $schedules = array_values(array_filter(
        $manifest['contributes'],
        static fn (mixed $contribution): bool => is_array($contribution)
            && ($contribution['type'] ?? null) === 'scheduled-job'
            && ($contribution['class'] ?? null) === FrontendOptimizerRecoveryScheduleContribution::class,
    ));

    if (count($schedules) !== 1 || ! is_string($schedules[0]['command'] ?? null)) {
        throw new RuntimeException('Expected exactly one manifest recovery command.');
    }

    return $schedules[0]['command'];
}

it('runs the manifest recovery command successfully against healthy artifacts and removes its storage probes', function (): void {
    Bus::fake();
    $path = 'capell/frontend-optimizer/critical-css/scheduled.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    $artifact = createFrontendOptimizerStatusArtifact('https://example.test/scheduled', OptimizationStatus::Generated->value, $path, attempts: 1);
    $files = Storage::disk('local')->allFiles();

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"status": "passed"')
        ->expectsOutputToContain('"state": "exists"')
        ->expectsOutputToContain('"requeued": 0')
        ->assertExitCode(0);

    expect(Storage::disk('local')->allFiles())->toBe($files)
        ->and($artifact->fresh()?->generation_attempts)->toBe(1);
    Bus::assertNothingDispatched();
});

it('keeps the manifest recovery command failing when a storage probe cannot write', function (string $directory, string $messageKey): void {
    Bus::fake();
    $path = 'capell/frontend-optimizer/critical-css/storage-failure.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    createFrontendOptimizerStatusArtifact('https://example.test/storage-failure', OptimizationStatus::Generated->value, $path);
    $disk = Mockery::mock(Storage::disk('local'));
    $disk->shouldReceive('put')
        ->withArgs(static fn (string $path, string $contents): bool => str_starts_with($path, $directory . '/.frontend-optimizer-health-probe-'))
        ->once()
        ->andThrow(new RuntimeException('Storage is not writable.'));
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"status": "failed"')
        ->expectsOutputToContain((string) __('capell-frontend-optimizer::health.' . $messageKey . '.failed'))
        ->expectsOutputToContain('"requeued": 0')
        ->assertExitCode(1);

    Bus::assertNothingDispatched();
})->with([
    'manifest storage' => ['capell/frontend-optimizer/manifests', 'manifest_storage'],
    'critical CSS storage' => ['capell/frontend-optimizer/critical-css', 'critical_css_storage'],
]);

it('keeps the manifest recovery command failing when the generator is unavailable', function (): void {
    Bus::fake();
    $path = 'capell/frontend-optimizer/critical-css/generator-failure.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    createFrontendOptimizerStatusArtifact('https://example.test/generator-failure', OptimizationStatus::Generated->value, $path);
    config()->set('capell-frontend-optimizer.playwright.node_binary', storage_path('missing-node'));
    app()->forgetInstance(CriticalCssGeneratorRuntime::class);
    app()->forgetInstance(CriticalCssSettings::class);

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"status": "failed"')
        ->expectsOutputToContain('"message": ' . json_encode((string) __('capell-frontend-optimizer::health.generator.failed'), JSON_THROW_ON_ERROR))
        ->assertExitCode(1);

    Bus::assertNothingDispatched();
});

it('reports per-url exists missing stale and oversize states with attempt evidence', function (): void {
    $validPath = 'capell/frontend-optimizer/critical-css/valid.css';
    $stalePath = 'capell/frontend-optimizer/critical-css/stale.css';
    $oversizePath = 'capell/frontend-optimizer/critical-css/oversize.css';
    putFrontendOptimizerStatusCss($validPath, str_repeat('.ready{display:block}', 16));
    putFrontendOptimizerStatusCss($stalePath, str_repeat('.stale{display:block}', 16), validManifest: false);
    putFrontendOptimizerStatusCss($oversizePath, str_repeat('.large{display:block}', 24));
    createFrontendOptimizerStatusArtifact('https://example.test/ready', OptimizationStatus::Generated->value, $validPath, attempts: 1);
    createFrontendOptimizerStatusArtifact('https://example.test/missing', OptimizationStatus::Failed->value, attempts: 3);
    createFrontendOptimizerStatusArtifact('https://example.test/stale', OptimizationStatus::Generated->value, $stalePath, attempts: 2);
    createFrontendOptimizerStatusArtifact('https://example.test/oversize', OptimizationStatus::Generated->value, $oversizePath, attempts: 4, maxBytes: 300);

    $this->artisan('capell:frontend-optimizer:status', ['--json' => true])
        ->expectsOutputToContain('"state": "exists"')
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"state": "stale"')
        ->expectsOutputToContain('"state": "oversize"')
        ->expectsOutputToContain('"attempts": 4')
        ->assertFailed();
});

it('rejects an undersized artifact even when storage probes succeed', function (): void {
    $path = 'capell/frontend-optimizer/critical-css/undersized.css';
    putFrontendOptimizerStatusCss($path, '.ready{display:block}');
    createFrontendOptimizerStatusArtifact('https://example.test/undersized', OptimizationStatus::Generated->value, $path);

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "stale"')
        ->assertFailed();
});

it('keeps the manifest status command read-only and reports unverified storage', function (): void {
    $path = 'capell/frontend-optimizer/critical-css/read-only.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    createFrontendOptimizerStatusArtifact('https://example.test/read-only', OptimizationStatus::Generated->value, $path);
    $disk = Mockery::mock(Storage::disk('local'));
    $disk->shouldNotReceive('put', 'delete', 'writeStream', 'makeDirectory');
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    Bus::fake();
    $manifest = json_decode(File::get(__DIR__ . '/../../../capell.json'), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || ! is_array($manifest['commands'] ?? null) || ! is_string($manifest['commands']['doctor'] ?? null)) {
        throw new RuntimeException('Expected a manifest doctor command.');
    }

    $command = $manifest['commands']['doctor'];
    expect($command)->toBe('capell:frontend-optimizer:status');
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $exit = Artisan::call($command, ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($report) || ! is_string($report['status'] ?? null) || ! is_int($report['requeued'] ?? null)) {
            throw new RuntimeException('Expected a structured status report with a requeue count.');
        }

        $queries = DB::getQueryLog();

        expect($exit)->toBe(1)
            ->and($report['status'])->toBe('unverified')
            ->and($report['requeued'])->toBe(0);
        foreach ($queries as $query) {
            expect($query['query'])->not->toMatch('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i');
        }

        Bus::assertNothingDispatched();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('accepts a validated truncated artifact as delivered without requeueing it', function (): void {
    Bus::fake();
    $path = 'capell/frontend-optimizer/critical-css/truncated.css';
    $css = str_repeat('.ready{display:block}', 16);

    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/theme.css'],
        'activated_stylesheet_paths' => ['/build/theme.css'],
        'readable_stylesheet_paths' => ['/build/theme.css'],
        'stylesheet_rule_count' => 12,
        'truncated' => true,
        'ranked_rule_count' => 12,
        'output_rule_count' => 10,
        'omitted_rule_count' => 2,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
    createFrontendOptimizerStatusArtifact(
        'https://example.test/truncated',
        OptimizationStatus::Generated->value,
        $path,
        attempts: 1,
    );

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "truncated"')
        ->expectsOutputToContain('"requeued": 0')
        ->assertSuccessful();

    Bus::assertNothingDispatched();
});

it('runs the manifest recovery command to requeue a due artifact once and fails until generation completes', function (): void {
    Bus::fake();
    $artifact = createFrontendOptimizerStatusArtifact(
        'https://example.test/recover',
        OptimizationStatus::Failed->value,
        attempts: 1,
    );
    $artifact->forceFill(['next_generation_attempt_at' => now()->subMinute()])->save();

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"status": "failed"')
        ->expectsOutputToContain('"requeued": 1')
        ->assertExitCode(1);

    $artifact->refresh();
    expect($artifact->generation_attempts)->toBe(2)
        ->and($artifact->status)->toBe(OptimizationStatus::Queued->value)
        ->and($artifact->next_generation_attempt_at)->toBeNull();
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"status": "failed"')
        ->expectsOutputToContain('"requeued": 0')
        ->assertExitCode(1);
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('revives a retry-exhausted artifact once when the generator runtime changes', function (): void {
    Bus::fake();
    $currentFingerprint = configureFrontendOptimizerStatusRuntime();
    $artifact = createFrontendOptimizerStatusArtifact(
        'https://example.test/exhausted',
        OptimizationStatus::Failed->value,
        attempts: 8,
        generatorFingerprint: 'previous-runtime',
    );
    $artifact->forceFill([
        'last_generation_attempt_at' => now()->subHour(),
        'next_generation_attempt_at' => null,
    ])->save();
    $originalHash = $artifact->hash;
    $originalSignature = $artifact->signature;

    expect($currentFingerprint)->not->toBe('previous-runtime');

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--json' => true])
        ->expectsOutputToContain('"requeued": 1')
        ->assertFailed();

    $artifact->refresh();
    expect($artifact->generation_attempts)->toBe(1)
        ->and($artifact->status)->toBe(OptimizationStatus::Queued->value)
        ->and($artifact->last_generation_attempt_at)->not->toBeNull()
        ->and($artifact->next_generation_attempt_at)->toBeNull()
        ->and($artifact->recovery_generator_fingerprint)->toBe($currentFingerprint)
        ->and($artifact->hash)->toBe($originalHash)
        ->and($artifact->signature)->toBe($originalSignature);
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);

    $artifact->forceFill([
        'generation_attempts' => 8,
        'last_generation_attempt_at' => now(),
        'next_generation_attempt_at' => null,
        'status' => OptimizationStatus::Failed->value,
    ])->save();

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--json' => true])
        ->expectsOutputToContain('"requeued": 0')
        ->assertFailed();
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('revives a legacy retry-exhausted artifact when runtime evidence is available', function (): void {
    Bus::fake();
    configureFrontendOptimizerStatusRuntime();
    createFrontendOptimizerStatusArtifact(
        'https://example.test/legacy-exhausted',
        OptimizationStatus::Failed->value,
        attempts: 8,
    );

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--json' => true])
        ->expectsOutputToContain('"requeued": 1')
        ->assertFailed();
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('does not revive an exhausted artifact for the same or unavailable runtime', function (bool $available): void {
    Bus::fake();
    $currentFingerprint = configureFrontendOptimizerStatusRuntime();

    if (! $available) {
        config()->set('capell-frontend-optimizer.playwright.node_binary', storage_path('missing-node'));
        app()->forgetInstance(CriticalCssGeneratorRuntime::class);
        app()->forgetInstance(CriticalCssSettings::class);
    }

    createFrontendOptimizerStatusArtifact(
        'https://example.test/unchanged-exhausted-' . ($available ? 'same' : 'missing'),
        OptimizationStatus::Failed->value,
        attempts: 8,
        generatorFingerprint: $currentFingerprint,
    );

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--json' => true])
        ->expectsOutputToContain('"requeued": 0')
        ->assertFailed();
    Bus::assertNothingDispatched();
})->with([
    'same runtime' => [true],
    'unavailable runtime' => [false],
]);

function configureFrontendOptimizerStatusRuntime(): string
{
    $directory = storage_path('framework/testing/frontend-optimizer-status-runtime');
    $nodePath = $directory . '/node';
    $browserPath = $directory . '/chromium';
    $scriptPath = $directory . '/generator.mjs';

    File::ensureDirectoryExists($directory);
    File::put($browserPath, 'browser');
    File::put($scriptPath, 'export const generator = true;');
    File::put($nodePath, implode(PHP_EOL, [
        '#!/bin/sh',
        'if [ "$1" = "--version" ]; then',
        "  printf '%s' 'v22.1.0'",
        'else',
        "  printf '%s' " . escapeshellarg($browserPath),
        'fi',
    ]));
    chmod($nodePath, 0755);

    config()->set('capell-frontend-optimizer.playwright.node_binary', $nodePath);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);

    app()->forgetInstance(CriticalCssGeneratorRuntime::class);
    app()->forgetInstance(CriticalCssSettings::class);

    $fingerprint = resolve(CriticalCssSettings::class)->generatorFingerprint();

    if (! is_string($fingerprint)) {
        throw new RuntimeException('Expected the configured generator runtime to be fingerprinted.');
    }

    return $fingerprint;
}

it('returns success when every enrolled public url has a valid bounded artifact and storage is probed', function (): void {
    $path = 'capell/frontend-optimizer/critical-css/ready.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    createFrontendOptimizerStatusArtifact('https://example.test/ready', OptimizationStatus::Generated->value, $path, attempts: 1);

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"status": "passed"')
        ->assertSuccessful();
});

it('selects the most recently reactivated profile when a url returns to an earlier signature', function (): void {
    $this->freezeTime();

    $url = 'https://example.test/rollback';
    $artifactA = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 1, hashSuffix: 'a');
    createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 2, hashSuffix: 'b');
    $profileA = $artifactA->renderProfiles()->firstOrFail();
    $profileA->forceFill(['last_selected_at' => now()->addSecond()])->saveQuietly();

    $status = ResolveCriticalCssUrlStatusesAction::run()->sole();

    expect($status->artifactId)->toBe($artifactA->id)
        ->and($status->attempts)->toBe(1);
});

it('does not keep urls that only belong to an historical profile selection', function (): void {
    $url = 'https://example.test/current';
    $historicalArtifact = createFrontendOptimizerStatusArtifact(
        $url,
        OptimizationStatus::Failed->value,
        attempts: 1,
        hashSuffix: 'historical',
    );
    $historicalArtifact->forceFill([
        'signature' => [
            ...$historicalArtifact->signature,
            'urls' => [$url, 'https://example.test/retired'],
        ],
    ])->saveQuietly();
    createFrontendOptimizerStatusArtifact(
        $url,
        OptimizationStatus::Failed->value,
        attempts: 2,
        hashSuffix: 'current',
    );

    $statuses = ResolveCriticalCssUrlStatusesAction::run();

    expect($statuses)->toHaveCount(1)
        ->and($statuses->sole()->url)->toBe($url)
        ->and($statuses->sole()->attempts)->toBe(2);
});

it('does not enroll urls that explicitly disable critical css generation', function (): void {
    $this->freezeTime();

    $url = 'https://example.test/opted-out';
    createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 2, hashSuffix: 'old');
    $artifact = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Pending->value, hashSuffix: 'disabled');
    $context = $artifact->signature['context'] ?? [];
    $signature = [
        ...$artifact->signature,
        'context' => [
            ...(is_array($context) ? $context : []),
            'meta' => ['frontend_optimizer' => ['disable_critical_css' => true]],
        ],
    ];
    $artifact->forceFill(['signature' => $signature])->save();
    $artifact->renderProfiles()->update([
        'last_selected_at' => now()->addSecond(),
        'signature' => $signature,
    ]);

    expect(ResolveCriticalCssUrlStatusesAction::run())->toBeEmpty();
});
