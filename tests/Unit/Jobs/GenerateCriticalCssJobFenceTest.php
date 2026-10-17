<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\Storage;

function fencedCriticalCssArtifact(string $hash, string $status = OptimizationStatus::Pending->value): FrontendCriticalCssArtifact
{
    return FrontendCriticalCssArtifact::query()->create([
        'hash' => $hash,
        'scope' => OptimizationScope::Layout->value,
        'signature' => [
            'assets' => [[
                'critical_eligible' => true,
                'kind' => 'css',
                'loading_strategy' => 'deferred',
                'path' => '/build/frontend.css',
                'slot' => 'above_fold',
            ]],
            'urls' => ['https://example.test/'],
        ],
        'status' => $status,
    ]);
}

function fencedRenderProfile(FrontendCriticalCssArtifact $artifact, string $hash, string $selectionKey = 'selection'): FrontendRenderProfile
{
    return FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => $hash,
        'scope' => OptimizationScope::Layout->value,
        'selection_key' => $selectionKey,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Queued->value,
    ]);
}

/** @return CriticalCssGenerator&object{calls: int} */
function fencingGeneratorSpy(): CriticalCssGenerator
{
    return new class implements CriticalCssGenerator
    {
        public int $calls = 0;

        #[Override]
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $this->calls++;
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            Storage::disk('local')->put($path, 'body{color:#111}' . str_repeat('/* validated capture */', 16));
            Storage::disk('local')->put($path . '.json', json_encode([
                'expected_stylesheet_paths' => ['/build/frontend.css'],
                'activated_stylesheet_paths' => ['/build/frontend.css'],
                'readable_stylesheet_paths' => ['/build/frontend.css'],
                'stylesheet_rule_count' => 100,
                'output_bytes' => Storage::disk('local')->size($path),
                'output_sha256' => hash('sha256', (string) Storage::disk('local')->get($path)),
            ], JSON_THROW_ON_ERROR));

            return $path;
        }
    };
}

it('reclassifies a queued job from a superseded release before capture', function (): void {
    Storage::fake('local');
    config()->set('capell-frontend-optimizer.release.identity', 'release-new');
    config()->set('capell-frontend-optimizer.release.live_identity', 'release-new');
    config()->set('capell-frontend-optimizer.release.worker_identity', 'release-new');

    $artifact = fencedCriticalCssArtifact('artifact-release-old');
    $profile = fencedRenderProfile($artifact, 'profile-release-old');
    $generator = fencingGeneratorSpy();

    new GenerateCriticalCssJob(
        $artifact->id,
        $profile->id,
        'release-old',
        $profile->hash,
        $artifact->hash,
    )->handle(new GenerateCriticalCssAction($generator));

    expect($generator->calls)->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value)
        ->and($profile->refresh()->status)->toBe(OptimizationStatus::Pending->value);
});

it('reclassifies a queued job when its selected asset plan has changed', function (): void {
    Storage::fake('local');
    config()->set('capell-frontend-optimizer.release.identity', 'release-current');
    config()->set('capell-frontend-optimizer.release.live_identity', 'release-current');
    config()->set('capell-frontend-optimizer.release.worker_identity', 'release-current');

    $artifact = fencedCriticalCssArtifact('artifact-plan-current');
    $profile = fencedRenderProfile($artifact, 'profile-plan-current', 'homepage');
    $replacementArtifact = fencedCriticalCssArtifact('artifact-plan-replacement');
    $replacementProfile = fencedRenderProfile($replacementArtifact, 'profile-plan-replacement', 'homepage');
    $replacementProfile->forceFill(['last_selected_at' => now()->addMinute()])->save();
    $generator = fencingGeneratorSpy();

    new GenerateCriticalCssJob(
        $artifact->id,
        $profile->id,
        'release-current',
        $profile->hash,
        $artifact->hash,
    )->handle(new GenerateCriticalCssAction($generator));

    expect($generator->calls)->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value)
        ->and($profile->refresh()->status)->toBe(OptimizationStatus::Pending->value)
        ->and($replacementProfile->refresh()->status)->toBe(OptimizationStatus::Queued->value);
});

it('reclassifies an untagged job from before release fencing when a release identity is available', function (): void {
    Storage::fake('local');
    config()->set('capell-frontend-optimizer.release.identity', 'release-current');
    config()->set('capell-frontend-optimizer.release.live_identity', 'release-current');
    config()->set('capell-frontend-optimizer.release.worker_identity', 'release-current');

    $artifact = fencedCriticalCssArtifact('artifact-untagged');
    $profile = fencedRenderProfile($artifact, 'profile-untagged');
    $generator = fencingGeneratorSpy();

    new GenerateCriticalCssJob($artifact->id, $profile->id)
        ->handle(new GenerateCriticalCssAction($generator));

    expect($generator->calls)->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value);
});

it('refuses capture when the worker identity does not match the queued release', function (): void {
    Storage::fake('local');
    config()->set('capell-frontend-optimizer.release.identity', 'release-live');
    config()->set('capell-frontend-optimizer.release.live_identity', 'release-live');
    config()->set('capell-frontend-optimizer.release.worker_identity', 'release-old');

    $artifact = fencedCriticalCssArtifact('artifact-worker-overlap');
    $profile = fencedRenderProfile($artifact, 'profile-worker-overlap');
    $generator = fencingGeneratorSpy();

    new GenerateCriticalCssJob(
        $artifact->id,
        $profile->id,
        'release-live',
        $profile->hash,
        $artifact->hash,
    )->handle(new GenerateCriticalCssAction($generator));

    expect($generator->calls)->toBe(0)
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Pending->value);
});
