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
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('records critical css generation runs for successful and failed profile updates', function (): void {
    $artifact = criticalCssArtifact('profile-success');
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

    $path = runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator, $cacheInvalidator), $artifact, $profile);

    $profile->refresh();
    $run = $profile->runs()->firstOrFail();

    expect($path)->toBe('capell/frontend-optimizer/critical-css/profile-success.css')
        ->and($profile->critical_css_path)->toBe($path)
        ->and($profile->status)->toBe(OptimizationStatus::Generated->value)
        ->and($profile->generated_at)->not->toBeNull()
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

    expect(fn (): string => runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($failingGenerator, $cacheInvalidator), $failedArtifact, $failedProfile))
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
            return 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
        }
    };

    runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator, new InvalidateGeneratedCriticalCssCacheAction), $artifact, $profile);

    expect($invalidator->invalidations)->toBe(1);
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

    expect(fn (): string => runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator, new InvalidateGeneratedCriticalCssCacheAction), $artifact, $profile))
        ->toThrow(RuntimeException::class);

    $message = $profile->runs()->sole()->message;

    expect($message)->toContain('[redacted-url]')
        ->and($message)->toContain('authorization=[redacted]')
        ->and($message)->not->toContain('secret-token')
        ->and($message)->not->toContain('BearerSecret');
});

it('does not rerun a critical css job for a profile that already has generated css', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/profile-generated.css', 'body{color:#111}');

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

    (new GenerateCriticalCssJob((int) $artifactKey, (int) $profileKey))
        ->handle(new GenerateCriticalCssAction($generator, new InvalidateGeneratedCriticalCssCacheAction));

    expect($profile->runs()->count())->toBe(0);
});

it('does not regenerate an artifact completed while another generator waited for its lock', function (): void {
    Storage::fake('local');
    $path = 'capell/frontend-optimizer/critical-css/profile-converged.css';
    Storage::disk('local')->put($path, 'body{color:#111}');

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

    $result = runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator, new InvalidateGeneratedCriticalCssCacheAction), $artifact, $profile);

    expect($result)->toBe($path)
        ->and($profile->runs()->count())->toBe(0);
});

it('serializes critical css jobs by artifact', function (): void {
    $middleware = (new GenerateCriticalCssJob(42, 84))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class);
});

it('bounds an abandoned generation lock to the configured browser timeout', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/src/Actions/GenerateCriticalCssAction.php');

    if (! is_string($source)) {
        throw new RuntimeException('Unable to read the critical CSS generation action source.');
    }

    expect($source)
        ->toContain("config('capell-frontend-optimizer.playwright.timeout', 120)")
        ->toContain('is_int($configuredTimeout) ? $configuredTimeout : 120')
        ->toContain('->block($lockSeconds')
        ->not->toContain('->block(900');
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

    expect(fn (): string => runBoundAction(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator, new InvalidateGeneratedCriticalCssCacheAction), $artifact, $profile))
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

function criticalCssArtifact(
    string $hash,
    OptimizationStatus $status = OptimizationStatus::Pending,
    ?string $path = null,
): FrontendCriticalCssArtifact {
    return FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => $path,
        'hash' => $hash,
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => [], 'urls' => ['https://example.test/']],
        'status' => $status->value,
    ]);
}
