<?php

declare(strict_types=1);

use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\RedirectDecisionData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\FrontendOptimizer\Actions\PauseCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssUrlStatusesAction;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Manifest\FrontendOptimizerRecoveryScheduleContribution;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\AwaitingFirstRenderRequestLog;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Capell\FrontendOptimizer\Support\CriticalCssGeneratorRuntime;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\RetiredBuildAssetDetector;
use Capell\FrontendOptimizer\Tests\Fixtures\AwaitingRouteShapes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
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

/** Backdates an artifact past the window in which a missing artifact still counts as being generated. */
function ageFrontendOptimizerStatusArtifact(FrontendCriticalCssArtifact $artifact): FrontendCriticalCssArtifact
{
    $artifact->forceFill(['created_at' => now()->subHours(2)])->saveQuietly();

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
    ageFrontendOptimizerStatusArtifact(createFrontendOptimizerStatusArtifact('https://example.test/missing', OptimizationStatus::Failed->value, attempts: 3));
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
    ageFrontendOptimizerStatusArtifact($artifact);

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

it('reports the profile for the live bundle and ignores a later-selected profile for a retired bundle', function (): void {
    Bus::fake();
    $buildDirectory = public_path('build/assets');
    File::ensureDirectoryExists($buildDirectory);
    File::put($buildDirectory . '/frontend-live.css', '.live{}');

    try {
        $url = 'https://example.test/about';
        $path = 'capell/frontend-optimizer/critical-css/about.css';
        putFrontendOptimizerStatusCss($path, str_repeat('.about{display:block}', 16));
        $live = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Generated->value, $path, attempts: 0, hashSuffix: 'live');
        $orphan = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 8, hashSuffix: 'orphan');
        $withBundle = static fn (FrontendCriticalCssArtifact $artifact, string $bundle): array => [
            ...$artifact->signature,
            'assets' => [[
                'critical_eligible' => true,
                'kind' => 'css',
                'loading_strategy' => 'deferred',
                'path' => 'https://example.test/build/assets/' . $bundle,
                'slot' => 'above_fold',
            ]],
        ];

        foreach ([[$live, 'frontend-live.css', now()->subHour()], [$orphan, 'frontend-retired.css', now()]] as [$artifact, $bundle, $selectedAt]) {
            $artifact->forceFill(['signature' => $withBundle($artifact, $bundle)])->save();
            $artifact->renderProfiles()->update([
                'signature' => $artifact->signature,
                'last_selected_at' => $selectedAt,
            ]);
        }

        $statuses = ResolveCriticalCssUrlStatusesAction::run();

        expect($statuses)->toHaveCount(1)
            ->and($statuses->sole()->artifactId)->toBe($live->id)
            ->and($statuses->sole()->retryExhausted)->toBeFalse();

        $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])
            ->run();
        Bus::assertNotDispatched(
            GenerateCriticalCssJob::class,
            static fn (GenerateCriticalCssJob $job): bool => $job->criticalCssArtifactId === $orphan->id,
        );
        expect($orphan->fresh()?->generation_attempts)->toBe(8);
    } finally {
        File::delete($buildDirectory . '/frontend-live.css');
    }
});

function retireFrontendOptimizerStatusArtifact(FrontendCriticalCssArtifact $artifact, string $bundle): void
{
    $signature = [
        ...$artifact->signature,
        'assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => 'https://example.test/build/assets/' . $bundle,
            'slot' => 'above_fold',
        ]],
    ];
    $artifact->forceFill(['signature' => $signature])->save();
    $artifact->renderProfiles()->update(['signature' => $signature]);
}

it('treats an awaiting first render url as a warning inside the grace window and a failure after it', function (): void {
    $this->freezeTime();
    File::ensureDirectoryExists(public_path('build/assets'));
    File::put(public_path('build/assets/frontend-present-grace.css'), '.live{}');

    try {
        $url = 'https://example.test/awaiting';
        awaitingRouteShapes()->declare($url);
        $artifact = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 8, hashSuffix: 'retired');
        retireFrontendOptimizerStatusArtifact($artifact, 'frontend-retired-only.css');
        config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);

        expect(ResolveCriticalCssUrlStatusesAction::run())->toBeEmpty()
            ->and(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([$url]);

        $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
            ->expectsOutputToContain('"state": "awaiting_first_render"')
            ->expectsOutputToContain('"status": "passed"')
            ->assertSuccessful();

        $this->travel(61)->minutes();

        $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
            ->expectsOutputToContain('"state": "awaiting_first_render_overdue"')
            ->expectsOutputToContain('"status": "failed"')
            ->assertFailed();
        expect($artifact->fresh()?->generation_attempts)->toBe(8);
    } finally {
        File::delete(public_path('build/assets/frontend-present-grace.css'));
    }
});

function awaitingRouteShapes(): AwaitingRouteShapes
{
    if (! app()->bound(AwaitingRouteShapes::class)) {
        app()->instance(AwaitingRouteShapes::class, new AwaitingRouteShapes);
    }

    $shapes = app(AwaitingRouteShapes::class);
    app()->instance(RouteRenderShapeProvider::class, $shapes);

    return $shapes;
}

/** Seeds a retired-build profile for a URL the application still publishes (declared as a public route) unless $public is false. */
function seedAwaitingFirstRenderUrl(string $url, bool $public = true): FrontendCriticalCssArtifact
{
    if ($public) {
        awaitingRouteShapes()->declare($url);
    }

    File::ensureDirectoryExists(public_path('build/assets'));
    File::put(public_path('build/assets/frontend-present-awaiting.css'), '.live{}');
    $artifact = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 8, hashSuffix: 'retired-' . $url);
    retireFrontendOptimizerStatusArtifact($artifact, 'frontend-retired-only.css');

    return $artifact;
}

function awaitingFrontendHealthCheck(string $url): DoctorCheckResultData
{
    $check = (new FrontendOptimizerHealthCheck)->criticalCssUrlChecks()
        ->firstWhere('id', 'frontend-optimizer.artifact-state.' . hash('sha256', $url));
    if (! $check instanceof DoctorCheckResultData) {
        throw new RuntimeException('Expected an awaiting URL health check.');
    }

    return $check;
}

function configureAwaitingFirstRenderRepair(bool $secret = true, bool $origin = true): void
{
    config()->set('capell-html-cache.internal_bypass.header', 'X-Test-Bypass');
    config()->set('capell-html-cache.internal_bypass.secret', $secret ? 'bypass-secret' : null);
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.private_target_address', '127.0.0.1');

    if ($origin) {
        putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN=http://127.0.0.1:18992');
    } else {
        putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
    }
}

afterEach(function (): void {
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
    File::delete(public_path('build/assets/frontend-present-awaiting.css'));
});

it('repair never requests an awaiting url on an unregistered host or sends it the bypass header', function (): void {
    Bus::fake();
    Http::fake();
    configureAwaitingFirstRenderRepair();
    seedAwaitingFirstRenderUrl('https://attacker.test/about');

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])->run();

    Http::assertNothingSent();
});

it('repair never requests an awaiting url on a private address when private targets are not allowed', function (): void {
    Bus::fake();
    Http::fake();
    configureAwaitingFirstRenderRepair();
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', false);
    SiteDomain::factory()->create(['domain' => '10.0.0.5', 'scheme' => 'http']);
    seedAwaitingFirstRenderUrl('http://10.0.0.5/about');

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])->run();

    Http::assertNothingSent();
});

it('repair requests nothing without a bypass secret or a private origin and flags the wait once the grace window passes', function (bool $secret, bool $origin): void {
    $this->freezeTime();
    Bus::fake();
    Http::fake();
    configureAwaitingFirstRenderRepair($secret, $origin);
    SiteDomain::factory()->create(['domain' => 'example.test', 'scheme' => 'https']);
    seedAwaitingFirstRenderUrl('https://example.test/awaiting-unconfigured');

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "awaiting_first_render"')
        ->assertSuccessful();
    $check = awaitingFrontendHealthCheck('https://example.test/awaiting-unconfigured');
    expect($check->message)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_first_render'))
        ->and($check->remediation)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_bypass_hint'));
    Http::assertNothingSent();

    $this->travel(61)->minutes();

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "awaiting_first_render_overdue"')
        ->assertFailed();
    $check = awaitingFrontendHealthCheck('https://example.test/awaiting-unconfigured');
    expect($check->message)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_overdue'))
        ->and($check->remediation)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_bypass_hint'));
    Http::assertNothingSent();
})->with([
    'no secret' => [false, true],
    'no private origin' => [true, false],
]);

it('flags an awaiting url as overdue only when a repair run requested it and a later run still finds it awaiting', function (): void {
    $this->freezeTime();
    Bus::fake();
    Http::fake(['*' => Http::response('', 500)]);
    configureAwaitingFirstRenderRepair();
    SiteDomain::factory()->create(['domain' => 'example.test', 'scheme' => 'https']);
    seedAwaitingFirstRenderUrl('https://example.test/awaiting-requested');
    AwaitingFirstRenderRequestLog::startNewRun();

    $this->travel(120)->minutes();

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "awaiting_first_render"')
        ->assertSuccessful();
    $check = awaitingFrontendHealthCheck('https://example.test/awaiting-requested');
    expect($check->message)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_first_render'))
        ->and($check->remediation)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_remediation'));

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "awaiting_first_render"')
        ->assertSuccessful();
    Http::assertSentCount(1);

    AwaitingFirstRenderRequestLog::startNewRun();

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "awaiting_first_render_overdue"')
        ->assertFailed();
    $check = awaitingFrontendHealthCheck('https://example.test/awaiting-requested');
    expect($check->message)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_overdue'))
        ->and($check->remediation)->toBe((string) __('capell-frontend-optimizer::health.artifact_state.awaiting_remediation'));
});

/** @return array{0: Site, 1: Language} */
function createAwaitingPageSite(string $domainPath = ''): array
{
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create([
        'domain' => 'example.test',
        'scheme' => 'https',
        'path' => $domainPath === '' ? null : $domainPath,
    ]);

    return [$site, $language];
}

function publishAwaitingPage(Site $site, Language $language, string $url): Page
{
    $page = Page::factory()->site($site)->create();
    Translation::factory()->translatable($page)->language($language)->create();
    PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->where('language_id', $language->getKey())
        ->where('site_id', $site->getKey())
        ->firstOrFail()
        ->forceFill(['url' => $url])
        ->save();

    return $page;
}

it('drops an awaiting url the application no longer publishes and keeps one it still declares', function (): void {
    $this->freezeTime();
    Bus::fake();
    seedAwaitingFirstRenderUrl('https://example.test/withdrawn', public: false);
    seedAwaitingFirstRenderUrl('https://example.test/still-public');
    config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe(['https://example.test/still-public']);

    // First sighting starts the grace window; the public route is only a warning so far.
    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])->assertSuccessful();

    $this->travel(61)->minutes();

    // Only the public route fails the gate; the withdrawn page is not reported.
    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('example.test\\/still-public')
        ->doesntExpectOutputToContain('example.test\\/withdrawn')
        ->assertFailed();
});

it('exits successfully when the only awaiting url is one the application no longer publishes', function (): void {
    $this->freezeTime();
    Bus::fake();
    Http::fake(['*' => Http::response('', 404)]);
    $path = 'capell/frontend-optimizer/critical-css/healthy.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    createFrontendOptimizerStatusArtifact('https://example.test/healthy', OptimizationStatus::Generated->value, $path, attempts: 1);
    awaitingRouteShapes()->declare('https://example.test/healthy');
    seedAwaitingFirstRenderUrl('https://example.test/capell-all-access-complete-collection', public: false);
    $this->travel(120)->minutes();

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])
        ->doesntExpectOutputToContain('capell-all-access-complete-collection')
        ->assertSuccessful();
});

it('never lets the origin status decide: a public url that answers 404 stays awaiting', function (): void {
    $this->freezeTime();
    Bus::fake();
    Http::fake(['*' => Http::response('', 404)]);
    configureAwaitingFirstRenderRepair();
    SiteDomain::factory()->create(['domain' => 'example.test', 'scheme' => 'https']);
    seedAwaitingFirstRenderUrl('https://example.test/misrouted');
    AwaitingFirstRenderRequestLog::startNewRun();

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--probe-storage' => true, '--json' => true])->run();
    AwaitingFirstRenderRequestLog::startNewRun();

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "awaiting_first_render_overdue"')
        ->assertFailed();
});

it('keeps a page awaiting under a prefixed site domain and at the site root', function (string $domainPath, string $pageUrl, string $publicUrl): void {
    Bus::fake();
    [$site, $language] = createAwaitingPageSite($domainPath);
    publishAwaitingPage($site, $language, $pageUrl);
    seedAwaitingFirstRenderUrl($publicUrl, public: false);

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([$publicUrl]);
})->with([
    'prefixed domain' => ['en', '/pricing', 'https://example.test/en/pricing'],
    'root page' => ['', '/', 'https://example.test'],
    'plain page' => ['', '/pricing', 'https://example.test/pricing'],
]);

it('recomputes public state on every run so a republished url is awaiting again immediately', function (): void {
    Bus::fake();
    [$site, $language] = createAwaitingPageSite();
    seedAwaitingFirstRenderUrl('https://example.test/seasonal', public: false);

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([]);

    publishAwaitingPage($site, $language, '/seasonal');

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe(['https://example.test/seasonal']);

    PageUrl::query()->where('url', '/seasonal')->delete();

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([]);
});

it('checks public state without recording redirect hits and keeps the real resolver afterwards', function (): void {
    Bus::fake();
    createAwaitingPageSite();
    seedAwaitingFirstRenderUrl('https://example.test/withdrawn', public: false);
    $hits = new ArrayObject;
    $recording = new class($hits) implements RedirectResolver
    {
        /** @param ArrayObject<int, string> $hits */
        public function __construct(private readonly ArrayObject $hits) {}

        public function resolve(Site $site, Language $language, string $url, ?int $pageId = null, ?PageUrl $pageUrl = null): RedirectDecisionData
        {
            $this->hits->append($url);

            return new RedirectDecisionData(targetUrl: '/new-home', statusCode: 301);
        }
    };
    app()->instance(RedirectResolver::class, $recording);

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([])
        ->and($hits)->toHaveCount(0)
        ->and(resolve(RedirectResolver::class))->toBe($recording);
});

it('treats a resolver failure as public so the url stays under the gate', function (): void {
    Bus::fake();
    createAwaitingPageSite();
    seedAwaitingFirstRenderUrl('https://example.test/unknown', public: false);
    app()->instance(RouteRenderShapeProvider::class, new class implements RouteRenderShapeProvider
    {
        public function shapes(): array
        {
            throw new RuntimeException('resolver down');
        }
    });

    expect(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe(['https://example.test/unknown']);
});

it('checks the build directory once per resolver instance', function (): void {
    File::ensureDirectoryExists(public_path('build/assets'));
    File::put(public_path('build/assets/frontend-memo.css'), '.live{}');
    $profile = FrontendRenderProfile::query()->create([
        'hash' => hash('sha256', 'memo'),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['assets' => [['path' => 'https://example.test/build/assets/gone.css']]],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $detector = new RetiredBuildAssetDetector;

    try {
        expect($detector->isRetired($profile))->toBeTrue();
        File::delete(public_path('build/assets/frontend-memo.css'));
        $other = FrontendRenderProfile::query()->create([
            'hash' => hash('sha256', 'memo-two'),
            'scope' => OptimizationScope::PageUrl->value,
            'signature' => ['assets' => [['path' => 'https://example.test/build/assets/gone-too.css']]],
            'status' => OptimizationStatus::Pending->value,
        ]);

        expect($detector->isRetired($other))->toBeTrue();
    } finally {
        File::delete(public_path('build/assets/frontend-memo.css'));
    }
});

it('does not treat profiles as retired when the release serves no local build assets', function (): void {
    $assets = public_path('build/assets');
    $moved = null;

    if (File::isDirectory($assets)) {
        $moved = $assets . '.moved-for-test';
        File::moveDirectory($assets, $moved);
    }

    try {
        $url = 'https://example.test/cdn-assets';
        $artifact = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 8);
        retireFrontendOptimizerStatusArtifact($artifact, 'frontend-on-cdn.css');

        $status = ResolveCriticalCssUrlStatusesAction::run()->sole();

        expect($status->artifactId)->toBe($artifact->id)
            ->and($status->retryExhausted)->toBeTrue()
            ->and(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([]);
    } finally {
        if ($moved !== null) {
            File::deleteDirectory($assets);
            File::moveDirectory($moved, $assets);
        }
    }
});

it('lets a live profile overtake a retired one once its selection time is refreshed', function (): void {
    $this->freezeTime();
    File::ensureDirectoryExists(public_path('build/assets'));
    File::put(public_path('build/assets/frontend-live-overtake.css'), '.live{}');

    try {
        $url = 'https://example.test/overtake';
        $live = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Generated->value, attempts: 0, hashSuffix: 'live');
        $retired = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 8, hashSuffix: 'retired');

        foreach ([[$live, 'frontend-live-overtake.css', now()->subHour()], [$retired, 'frontend-gone-overtake.css', now()]] as [$artifact, $bundle, $selectedAt]) {
            $signature = [
                ...$artifact->signature,
                'assets' => [[
                    'critical_eligible' => true,
                    'kind' => 'css',
                    'loading_strategy' => 'deferred',
                    'path' => 'https://example.test/build/assets/' . $bundle,
                    'slot' => 'above_fold',
                ]],
            ];
            $artifact->forceFill(['signature' => $signature])->save();
            $artifact->renderProfiles()->update(['signature' => $signature, 'last_selected_at' => $selectedAt]);
        }

        expect(ResolveCriticalCssUrlStatusesAction::run()->sole()->artifactId)->toBe($live->id)
            ->and(ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender())->toBe([]);
    } finally {
        File::delete(public_path('build/assets/frontend-live-overtake.css'));
    }
});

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

it('reads the site list once per scan however many retired urls it checks', function (): void {
    File::ensureDirectoryExists(public_path('build/assets'));

    try {
        foreach (['/one', '/two', '/three'] as $path) {
            seedAwaitingFirstRenderUrl('https://example.test' . $path, public: false);
        }

        $siteQueries = 0;
        $siteTable = (new Site)->getTable();
        DB::listen(function ($query) use (&$siteQueries, $siteTable): void {
            if (preg_match('/from [`"]?' . preg_quote($siteTable, '/') . '[`"]?(?![\w])/i', $query->sql) === 1) {
                $siteQueries++;
            }
        });

        ResolveCriticalCssUrlStatusesAction::make()->scan();

        expect($siteQueries)->toBe(1);
    } finally {
        File::delete(public_path('build/assets/frontend-present-awaiting.css'));
    }
});

it('loads the site list once per scan however many awaiting urls it checks', function (): void {
    Bus::fake();
    [$site, $language] = createAwaitingPageSite();

    foreach (['/one', '/two', '/three'] as $path) {
        publishAwaitingPage($site, $language, $path);
        seedAwaitingFirstRenderUrl('https://example.test' . $path, public: false);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $awaiting = ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender();

    $siteListQueries = collect(DB::getQueryLog())
        ->filter(static fn (array $query): bool => preg_match('/^select \* from [`"]?sites[`"]?\b/i', (string) $query['query']) === 1)
        ->count();
    DB::disableQueryLog();

    expect($awaiting)->toHaveCount(3)
        ->and($siteListQueries)->toBe(1);
});

it('treats a newly created artifact that is still being generated as a warning inside the grace window and a failure after it', function (string $status, int $attempts): void {
    $this->freezeTime();
    config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);
    $artifact = createFrontendOptimizerStatusArtifact('https://example.test/regenerating', $status, attempts: $attempts);

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "generation_pending"')
        ->expectsOutputToContain('"warning_count": 1')
        ->expectsOutputToContain('"status": "passed"')
        ->assertSuccessful();

    $this->travel(61)->minutes();

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"status": "failed"')
        ->assertFailed();
    expect($artifact->fresh()?->generation_attempts)->toBe($attempts);
})->with([
    'queued and never attempted' => [OptimizationStatus::Queued->value, 0],
    'running its first attempt' => [OptimizationStatus::Running->value, 1],
    'failed and waiting for its retry' => [OptimizationStatus::Failed->value, 3],
]);

it('keeps a newly created artifact failing once its generation retries are exhausted', function (): void {
    $this->freezeTime();
    createFrontendOptimizerStatusArtifact('https://example.test/exhausted', OptimizationStatus::Failed->value, attempts: 8);

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"retry_exhausted": true')
        ->assertFailed();
});

it('keeps an artifact that was created before the grace window failing when its generated css is missing', function (): void {
    $this->freezeTime();
    ageFrontendOptimizerStatusArtifact(createFrontendOptimizerStatusArtifact('https://example.test/lost-css', OptimizationStatus::Queued->value, attempts: 1));

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"status": "failed"')
        ->assertFailed();
});

it('keeps failing an artifact that was generated once and lost its css, even after a repair claims it', function (): void {
    Bus::fake();
    $this->freezeTime();
    $artifact = createFrontendOptimizerStatusArtifact('https://example.test/was-generated', OptimizationStatus::Generated->value, attempts: 0);
    $artifact->forceFill(['generated_at' => now()->subMinutes(4)])->saveQuietly();

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--repair' => true, '--json' => true])
        ->expectsOutputToContain('"requeued": 1')
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"status": "failed"')
        ->assertFailed();
    expect($artifact->fresh()?->status)->toBe(OptimizationStatus::Queued->value);
});

it('does not let a creation time in the future extend the generation window', function (): void {
    $this->freezeTime();
    $artifact = createFrontendOptimizerStatusArtifact('https://example.test/clock-skew', OptimizationStatus::Queued->value, attempts: 1);
    $artifact->forceFill(['created_at' => now()->addHours(2)])->saveQuietly();

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"status": "failed"')
        ->assertFailed();
});

it('reports undelivered artifacts as paused, not failed, and repairs nothing while a deploy pauses generation', function (): void {
    Bus::fake();
    Http::fake();
    $artifact = createFrontendOptimizerStatusArtifact('https://example.test/paused', OptimizationStatus::Failed->value, attempts: 1);
    $artifact->forceFill(['next_generation_attempt_at' => now()->subMinute()])->save();
    ageFrontendOptimizerStatusArtifact($artifact);
    PauseCriticalCssGenerationAction::run(600, 'deploy-one');

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"state": "generation_paused"')
        ->expectsOutputToContain('"status": "passed"')
        ->expectsOutputToContain('"requeued": 0')
        ->assertSuccessful();

    expect($artifact->fresh()?->generation_attempts)->toBe(1);
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
    Http::assertNothingSent();

    Cache::forget(CriticalCssGenerationPause::CACHE_KEY);

    $this->artisan(frontendOptimizerRecoveryManifestCommand() . ' --json')
        ->expectsOutputToContain('"status": "failed"')
        ->expectsOutputToContain('"requeued": 1')
        ->assertExitCode(1);
});

it('still fails a retry-exhausted artifact while generation is paused', function (): void {
    Bus::fake();
    $artifact = createFrontendOptimizerStatusArtifact('https://example.test/exhausted', OptimizationStatus::Failed->value, attempts: 8);
    ageFrontendOptimizerStatusArtifact($artifact);
    PauseCriticalCssGenerationAction::run(600, 'deploy-one');

    $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
        ->expectsOutputToContain('"status": "failed"')
        ->assertFailed();
});

it('reports an awaiting first render url as paused instead of overdue while generation is paused', function (): void {
    $this->freezeTime();
    File::ensureDirectoryExists(public_path('build/assets'));
    File::put(public_path('build/assets/frontend-present-paused.css'), '.live{}');

    try {
        $url = 'https://example.test/awaiting-paused';
        awaitingRouteShapes()->declare($url);
        $artifact = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 8, hashSuffix: 'retired');
        retireFrontendOptimizerStatusArtifact($artifact, 'frontend-retired-paused.css');
        config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);
        $this->travel(61)->minutes();
        PauseCriticalCssGenerationAction::run(600, 'deploy-one');

        $this->artisan('capell:frontend-optimizer:status', ['--probe-storage' => true, '--json' => true])
            ->expectsOutputToContain('"state": "generation_paused"')
            ->expectsOutputToContain('"status": "passed"')
            ->assertSuccessful();
    } finally {
        File::delete(public_path('build/assets/frontend-present-paused.css'));
    }
});
