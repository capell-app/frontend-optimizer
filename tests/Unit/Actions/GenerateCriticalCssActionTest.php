<?php

declare(strict_types=1);

use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\InvalidateGeneratedCriticalCssCacheAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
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
        expect(fn (): string => (new GenerateCriticalCssAction($generator))->handle($artifact, $profile, force: $force))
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

it('redacts browser failure URLs and credentials before persisting a run message', function (): void {
    $artifact = criticalCssArtifact('profile-redacted-failure');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'profile-redacted-failure',
        'scope' => OptimizationScope::Layout->value,
        'label' => 'Broken',
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            unset($artifact);

            throw new RuntimeException('Failed https://example.test/path?token=secret-token authorization=BearerSecret');
        }
    };

    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    expect(fn (): string => GenerateCriticalCssAction::run($artifact, $profile))
        ->toThrow(RuntimeException::class);

    $message = $profile->runs()->sole()->message;

    expect($message)->toContain('[redacted-url]')
        ->and($message)->toContain('authorization=[redacted]')
        ->and($message)->not->toContain('secret-token')
        ->and($message)->not->toContain('BearerSecret');
});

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

it('bounds an abandoned generation lock to the configured browser timeout', function (mixed $timeout, int $expiry): void {
    config()->set('capell-frontend-optimizer.playwright.timeout', $timeout);
    $artifact = criticalCssArtifact('bounded-lock');
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(), 'hash' => 'bounded-lock',
        'scope' => OptimizationScope::Layout->value, 'signature' => ['assets' => []], 'status' => OptimizationStatus::Pending->value,
    ]);
    $generator = new class($expiry) implements CriticalCssGenerator
    {
        public function __construct(private readonly int $expiry) {}

        #[Override]
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $lockName = 'capell-frontend-optimizer:critical-css:' . $artifact->hash;
            Date::setTestNow(Date::now()->addSeconds($this->expiry - 1));
            expect(Cache::lock($lockName)->get())->toBeFalse();
            Date::setTestNow(Date::now()->addSecond());
            $successor = Cache::lock($lockName);
            expect($successor->get())->toBeTrue();
            $successor->release();
            putActionCriticalCssFixture('capell/frontend-optimizer/critical-css/bounded-lock.css');

            return 'capell/frontend-optimizer/critical-css/bounded-lock.css';
        }
    };
    try {
        $path = (new GenerateCriticalCssAction($generator))->handle($artifact, $profile);
        expect($path)->toBe('capell/frontend-optimizer/critical-css/bounded-lock.css')
            ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value);
    } finally {
        $this->travelBack();
    }
})->with([
    'browser timeout' => [15, 45], 'minimum lease' => [-100, 30],
    'invalid setting' => ['15', 150], 'default timeout' => [120, 150],
]);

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

    expect($run->message)->toContain('[redacted-url]')
        ->not->toContain('url-secret')
        ->not->toContain('bearer-secret')
        ->and(is_string($rawMessage) ? $rawMessage : '')->not->toContain('[redacted-url]')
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
