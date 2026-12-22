<?php

declare(strict_types=1);

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\InvalidateGeneratedCriticalCssCacheAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Exceptions\CriticalCssGeneratorBusyException;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Jobs\InvalidateFrontendOutputAfterCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

it('rejects direct generation in web requests before acquiring a lock or changing generation state', function (bool $force): void {
    $artifact = criticalCssArtifact('web-request');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'web-request',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = Mockery::mock(CriticalCssGenerator::class);
    $generator->shouldNotReceive('generate');
    Cache::shouldReceive('lock')->never();
    $consoleState = new ReflectionProperty(app(), 'isRunningInConsole');
    $wasRunningInConsole = $consoleState->getValue(app());
    $consoleState->setValue(app(), false);

    try {
        $action = new GenerateCriticalCssAction($generator);

        expect(fn (): string => $action->handle($artifact, $profile, force: $force))
            ->toThrow(LogicException::class, 'Critical CSS generation requires a console command or queue worker.');

        expect($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value)
            ->and($artifact->generation_attempts)->toBe(0)
            ->and($profile->refresh()->status)->toBe(OptimizationStatus::Pending->value)
            ->and($profile->runs()->count())->toBe(0);
    } finally {
        $consoleState->setValue(app(), $wasRunningInConsole);
    }
})->with(['normal generation' => false, 'forced generation' => true]);

it('records critical css generation runs for successful and failed profile updates', function (): void {
    $artifact = criticalCssArtifact('profile-success');
    $artifact->forceFill(['generation_attempts' => 8])->save();
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-success',
        'scope' => OptimizationScope::Layout->value,
        'label' => 'Landing',
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            expect($artifact->hash)->toBe('profile-success');
            putActionCriticalCssFixture('capell/frontend-optimizer/critical-css/profile-success.css');

            return 'capell/frontend-optimizer/critical-css/profile-success.css';
        }
    };

    $cacheInvalidator = new class extends InvalidateGeneratedCriticalCssCacheAction
    {
        /** @var list<string> */
        public array $invalidatedArtifactHashes = [];

        public function handle(FrontendCriticalCssArtifact $artifact): void
        {
            $this->invalidatedArtifactHashes[] = $artifact->hash;
        }
    };

    app()->instance(InvalidateGeneratedCriticalCssCacheAction::class, $cacheInvalidator);

    $path = runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator), $artifact, $profile);

    $profile->refresh();
    $run = $profile->runs()->firstOrFail();

    expect($path)->toBe('capell/frontend-optimizer/critical-css/profile-success.css')
        ->and($profile->critical_css_path)->toBe($path)
        ->and($profile->status)->toBe(OptimizationStatus::Generated->value)
        ->and($profile->generated_at)->not->toBeNull()
        ->and($artifact->refresh()->generation_attempts)->toBe(0)
        ->and($run->status)->toBe(OptimizationStatus::Generated->value)
        ->and($run->message)->toBeNull()
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($cacheInvalidator->invalidatedArtifactHashes)->toBe(['profile-success']);

    $failedArtifact = criticalCssArtifact('profile-failure');
    $failedProfile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $failedArtifact->getKey(),
        'hash' => 'profile-failure',
        'scope' => OptimizationScope::Layout->value,
        'label' => 'Broken',
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $failingGenerator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException('Renderer failed');
        }
    };

    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($failingGenerator));

    expect(fn (): string => GenerateCriticalCssAction::run($failedArtifact, $failedProfile))
        ->toThrow(RuntimeException::class, 'Renderer failed');

    $failedProfile->refresh();
    $failedRun = $failedProfile->runs()->firstOrFail();

    expect($failedProfile->status)->toBe(OptimizationStatus::Failed->value)
        ->and($failedRun->status)->toBe(OptimizationStatus::Failed->value)
        ->and($failedRun->message)->toBe('Renderer failed')
        ->and($failedRun->finished_at)->not->toBeNull()
        ->and($cacheInvalidator->invalidatedArtifactHashes)->toBe(['profile-success']);
});

it('invalidates cached frontend output after successful generation', function (): void {
    $invalidator = new class implements FrontendOutputCacheInvalidator
    {
        public int $invalidations = 0;

        public function invalidateAll(): void
        {
            $this->invalidations++;
        }
    };
    app()->instance(FrontendOutputCacheInvalidator::class, $invalidator);

    $artifact = criticalCssArtifact('profile-output-cache');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-output-cache',
        'scope' => OptimizationScope::Layout->value,
        'label' => 'Cached landing page',
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            putActionCriticalCssFixture($path);

            return $path;
        }
    };

    runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator), $artifact, $profile);

    expect($invalidator->invalidations)->toBe(1);
});

it('queues one site-wide output invalidation for a batch of promotions instead of one per artefact', function (): void {
    Queue::fake([InvalidateFrontendOutputAfterCriticalCssJob::class]);
    $invalidator = new class implements FrontendOutputCacheInvalidator
    {
        public int $invalidations = 0;

        public function invalidateAll(): void
        {
            $this->invalidations++;
        }
    };
    app()->instance(FrontendOutputCacheInvalidator::class, $invalidator);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            putActionCriticalCssFixture($path);

            return $path;
        }
    };

    foreach (['batch-home', 'batch-pricing', 'batch-blog'] as $hash) {
        $artifact = criticalCssArtifact($hash);
        $profile = FrontendRenderProfile::query()->create([
            'critical_css_artifact_id' => $artifact->getKey(),
            'hash' => $hash,
            'scope' => OptimizationScope::PageUrl->value,
            'signature' => ['assets' => []],
            'status' => OptimizationStatus::Pending->value,
        ]);

        runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator), $artifact, $profile);

        expect($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value);
    }

    expect($invalidator->invalidations)->toBe(0);
    Queue::assertPushed(InvalidateFrontendOutputAfterCriticalCssJob::class, 1);
});

it('marks generation failed when regenerated html cannot be invalidated', function (): void {
    app()->instance(FrontendOutputCacheInvalidator::class, new class implements FrontendOutputCacheInvalidator
    {
        public function invalidateAll(): void
        {
            throw new RuntimeException('HTML cache unavailable.');
        }
    });

    $artifact = criticalCssArtifact('profile-cache-failure');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-cache-failure',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            putActionCriticalCssFixture($path);

            return $path;
        }
    };

    expect(fn (): string => runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator), $artifact, $profile))
        ->toThrow(RuntimeException::class, 'HTML cache unavailable.');

    expect($artifact->refresh()->status)->toBe(OptimizationStatus::Failed->value)
        ->and($profile->refresh()->status)->toBe(OptimizationStatus::Failed->value);
});

it('redacts browser failure URLs and credentials before persisting a run message', function (string $failure, array $leaks): void {
    $artifact = criticalCssArtifact('profile-redacted-failure');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-redacted-failure',
        'scope' => OptimizationScope::Layout->value,
        'label' => 'Broken',
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new readonly class($failure) implements CriticalCssGenerator
    {
        public function __construct(private string $failure) {}

        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException($this->failure);
        }
    };

    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    expect(fn (): string => GenerateCriticalCssAction::run($artifact, $profile))
        ->toThrow(RuntimeException::class);

    $message = $profile->runs()->sole()->message;

    foreach ($leaks as $leak) {
        expect($message)->not->toContain($leak);
    }
})->with([
    'url and key pairs' => ['Failed https://example.test/path?token=secret-token authorization=BearerSecret', ['secret-token', 'BearerSecret', 'example.test']],
    'cookie header' => ["Request failed\nCookie: session=abc123; theme=dark", ['abc123']],
    'quoted client secret' => ['Worker said {"client_secret": "s3cr3t-value"}', ['s3cr3t-value']],
    'scheme-less private host' => ['connect ECONNREFUSED intranet.example.test:8443/admin?x=1', ['intranet.example.test', '8443']],
]);

it('does not rerun a critical css job for a profile that already has generated css', function (): void {
    Storage::fake('local');
    putActionCriticalCssFixture('capell/frontend-optimizer/critical-css/profile-generated.css');

    $artifact = criticalCssArtifact('profile-generated', OptimizationStatus::Generated, 'capell/frontend-optimizer/critical-css/profile-generated.css');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-generated',
        'scope' => OptimizationScope::Layout->value,
        'label' => 'Generated',
        'signature' => ['assets' => []],
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/profile-generated.css',
        'status' => OptimizationStatus::Generated->value,
    ]);

    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException('Generator should not run.');
        }
    };

    $artifactKey = $artifact->getKey();
    $profileKey = $profile->getKey();
    throw_unless(is_numeric($artifactKey) && is_numeric($profileKey), RuntimeException::class, 'Expected numeric critical CSS keys.');

    new GenerateCriticalCssJob((int) $artifactKey, (int) $profileKey)
        ->handle(new GenerateCriticalCssAction($generator));

    expect($profile->runs()->count())->toBe(0);
});

it('regenerates stale and oversize artifacts instead of accepting their existing files', function (string $hash, bool $validManifest, int $maxBytes): void {
    Storage::fake('local');
    $path = 'capell/frontend-optimizer/critical-css/' . $hash . '.css';
    $css = str_repeat('.critical{display:block}', 20);
    Storage::disk('local')->put($path, $css);

    if ($validManifest) {
        Storage::disk('local')->put($path . '.json', json_encode([
            'expected_stylesheet_paths' => ['/build/frontend.css'],
            'activated_stylesheet_paths' => ['/build/frontend.css'],
            'readable_stylesheet_paths' => ['/build/frontend.css'],
            'stylesheet_rule_count' => 100,
            'output_bytes' => strlen($css),
            'output_sha256' => hash('sha256', $css),
        ], JSON_THROW_ON_ERROR));
    }

    $artifact = criticalCssArtifact($hash, OptimizationStatus::Generated, $path);
    $artifact->forceFill(['signature' => [
        ...$artifact->signature,
        'critical_css' => ['max_inline_css_bytes' => $maxBytes],
    ]])->save();
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'critical_css_path' => $path,
        'hash' => $hash,
        'scope' => OptimizationScope::Layout->value,
        'signature' => $artifact->signature,
        'status' => OptimizationStatus::Generated->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public int $calls = 0;

        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $this->calls++;
            putActionCriticalCssFixture((string) $artifact->critical_css_path, str_repeat('.a{color:red}', 20));

            return (string) $artifact->critical_css_path;
        }
    };

    new GenerateCriticalCssJob($artifact->id, $profile->id)
        ->handle(new GenerateCriticalCssAction($generator));

    expect($generator->calls)->toBe(1);
})->with([
    'stale manifest' => ['stale-existing', false, 1000],
    'oversize artifact' => ['oversize-existing', true, 300],
]);

it('does not regenerate an artifact completed while another generator waited for its lock', function (): void {
    Storage::fake('local');
    $path = 'capell/frontend-optimizer/critical-css/profile-converged.css';
    putActionCriticalCssFixture($path);

    $artifact = criticalCssArtifact('profile-converged');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-converged',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $artifact->forceFill([
        'critical_css_path' => $path,
        'status' => OptimizationStatus::Generated->value,
    ])->save();
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException('Generator should not run.');
        }
    };

    $result = runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator), $artifact, $profile);

    expect($result)->toBe($path)
        ->and($profile->runs()->count())->toBe(0);
});

it('serializes critical css jobs by artifact', function (): void {
    $middleware = new GenerateCriticalCssJob(42, 84)->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class);
});

it('holds the browser and the artifact for as long as the saved timeout and every capture wave may run', function (int $savedTimeout, int $navigationTimeout, int $targets, int $expiry): void {
    // The lock once read only the config timeout and one navigation's retries, so a run with a
    // longer saved timeout or several capture waves outlived it and a second browser started.
    $settings = new ReflectionClass(FrontendOptimizerSettings::class)->newInstanceWithoutConstructor();
    $settings->playwright_timeout = $savedTimeout;

    app()->instance(FrontendOptimizerSettings::class, $settings);
    config()->set('capell-frontend-optimizer.playwright.timeout', 15);
    config()->set('capell-frontend-optimizer.playwright.navigation_timeout', $navigationTimeout);
    config()->set('capell-frontend-optimizer.playwright.capture_concurrency', 4);

    $artifact = criticalCssArtifact('bounded-lock');
    $artifact->forceFill(['signature' => [...$artifact->signature, 'urls' => array_map(
        static fn (int $page): string => 'https://example.test/page-' . $page,
        range(1, $targets),
    )]])->save();
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(), 'hash' => 'bounded-lock',
        'scope' => OptimizationScope::Layout->value, 'signature' => ['assets' => []], 'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new readonly class($expiry) implements CriticalCssGenerator
    {
        public function __construct(private int $expiry) {}

        #[Override]
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $artifactLock = 'capell-frontend-optimizer:critical-css:' . $artifact->hash;
            Date::setTestNow(Date::now()->addSeconds($this->expiry - 1));
            expect(Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK)->get())->toBeFalse()
                ->and(Cache::lock($artifactLock)->get())->toBeFalse();
            Date::setTestNow(Date::now()->addSecond());
            $successor = Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK);
            expect($successor->get())->toBeTrue();
            $successor->release();
            putActionCriticalCssFixture('capell/frontend-optimizer/critical-css/bounded-lock.css');

            return 'capell/frontend-optimizer/critical-css/bounded-lock.css';
        }
    };
    try {
        $path = new GenerateCriticalCssAction($generator)->handle($artifact, $profile);
        expect($path)->toBe('capell/frontend-optimizer/critical-css/bounded-lock.css')
            ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value);
    } finally {
        $this->travelBack();
    }
})->with([
    // The saved setting, not the config default, sets the browser timeout.
    'saved browser timeout' => [400, 1, 1, 430],
    // Three 60 second navigations and their 6 seconds of backoff outlast the 120 second browser timeout.
    'navigation retries' => [120, 60, 1, 216],
    // Eight targets at four captures a time are two waves, each able to use the whole budget.
    'capture waves' => [120, 60, 8, 402],
    'ten seconds a target' => [120, 1, 20, 230],
    // Five waves would need 930 seconds; the run stops inside the queued job's timeout instead.
    'capped inside the job timeout' => [120, 60, 20, 570],
]);

it('keeps the longest generation run and its lock inside the queued job timeout', function (): void {
    // A run longer than the job's timeout is killed by the worker mid-capture: the job lands in
    // failed_jobs and its finally blocks never release the generator slot.
    expect(CriticalCssSettings::MAX_GENERATION_RUN_SECONDS + CriticalCssSettings::GENERATION_LOCK_MARGIN_SECONDS)
        ->toBeLessThan(new GenerateCriticalCssJob(1, 1)->timeout);
});

it('defers a queued job when another generator holds its artifact instead of waiting inside its timeout', function (): void {
    $artifact = criticalCssArtifact('held-artifact');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(), 'hash' => 'held-artifact',
        'scope' => OptimizationScope::Layout->value, 'signature' => ['assets' => []], 'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = Mockery::mock(CriticalCssGenerator::class);
    $generator->shouldReceive('generate')->never();
    $holder = Cache::lock('capell-frontend-optimizer:critical-css:' . $artifact->hash, 600);
    expect($holder->get())->toBeTrue();

    expect(fn (): string => new GenerateCriticalCssAction($generator)->handle($artifact, $profile, waitForGenerator: false))
        ->toThrow(CriticalCssGeneratorBusyException::class);

    expect($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value)
        ->and(Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK)->get())->toBeTrue();
    $holder->release();
});

it('refuses a busy browser before touching the artifact when asked not to wait', function (): void {
    $artifact = criticalCssArtifact('busy-browser');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(), 'hash' => 'busy-browser',
        'scope' => OptimizationScope::Layout->value, 'signature' => ['assets' => []], 'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = Mockery::mock(CriticalCssGenerator::class);
    $generator->shouldReceive('generate')->never();
    $browser = Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK, 600);
    expect($browser->get())->toBeTrue();

    expect(fn (): string => new GenerateCriticalCssAction($generator)->handle($artifact, $profile, waitForGenerator: false))
        ->toThrow(CriticalCssGeneratorBusyException::class);

    expect($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value)
        ->and($profile->runs()->count())->toBe(0)
        ->and(Cache::lock('capell-frontend-optimizer:critical-css:' . $artifact->hash)->get())->toBeTrue();
    $browser->release();
});

it('redacts provider failures before encrypted persistence and queue serialization', function (): void {
    $artifact = criticalCssArtifact('profile-redacted-failure');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-redacted-failure',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException('Browser failed https://example.test/private?token=url-secret Bearer bearer-secret');
        }
    };

    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    expect(fn (): string => GenerateCriticalCssAction::run($artifact, $profile))
        ->toThrow(RuntimeException::class);

    $run = FrontendOptimizationRun::query()->firstOrFail();
    $rawMessage = DB::table('frontend_optimization_runs')->where('id', $run->getKey())->value('message');
    $profileKey = $profile->getKey();
    $artifactKey = $artifact->getKey();
    throw_unless(is_numeric($profileKey) && is_numeric($artifactKey), RuntimeException::class, 'Expected numeric critical CSS keys.');

    expect($run->message)->toContain('[url redacted]')
        ->not->toContain('url-secret')
        ->not->toContain('bearer-secret')
        ->and(is_string($rawMessage) ? $rawMessage : '')->not->toContain('[url redacted]')
        ->and(serialize(new GenerateCriticalCssJob((int) $artifactKey, (int) $profileKey)))
        ->not->toContain('url-secret');
});

it('passes the real generation exception to the queue failure handler on the final attempt', function (): void {
    $artifact = criticalCssArtifact('profile-final-attempt');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-final-attempt',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException('Expected eligible stylesheet was absent from the rendered document.');
        }
    };

    $failedException = null;
    $queueJob = Mockery::mock(JobContract::class);
    $queueJob->shouldReceive('attempts')->andReturn(3);
    $queueJob->shouldReceive('fail')
        ->once()
        ->with(Mockery::on(function (mixed $exception) use (&$failedException): bool {
            $failedException = $exception;

            return $exception instanceof RuntimeException;
        }));

    $job = new GenerateCriticalCssJob($artifact->id, $profile->id);
    $job->setJob($queueJob);
    $job->handle(new GenerateCriticalCssAction($generator));

    assert($failedException instanceof RuntimeException);

    expect($failedException->getMessage())->toContain('Expected eligible stylesheet was absent');
});

function criticalCssArtifact(
    string $hash,
    OptimizationStatus $status = OptimizationStatus::Pending,
    ?string $path = null,
): FrontendCriticalCssArtifact {
    return FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => $path,
        'hash' => $hash,
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/frontend.css',
            'slot' => 'above_fold',
        ]], 'urls' => ['https://example.test/']],
        'status' => $status->value,
    ]);
}

function putActionCriticalCssFixture(string $path, ?string $css = null): void
{
    $css ??= 'body{color:#111}' . str_repeat('/* validated capture */', 16);
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/frontend.css'],
        'activated_stylesheet_paths' => ['/build/frontend.css'],
        'readable_stylesheet_paths' => ['/build/frontend.css'],
        'stylesheet_rule_count' => 100,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
}

it('routes critical CSS generation through the configured bulk worker contract', function (): void {
    config(['capell-frontend-optimizer.queue' => 'bulk']);

    $job = new GenerateCriticalCssJob(42, 84);

    expect($job->queue)->toBe('bulk')
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([30, 120])
        ->and(new ReflectionClass($job)->hasMethod('retryUntil'))->toBeFalse();
});
