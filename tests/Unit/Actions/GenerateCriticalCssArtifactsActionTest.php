<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssArtifactsAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;
use Illuminate\Support\Facades\Storage;

it('generates missing critical css artifacts synchronously and verifies the output', function (): void {
    Storage::fake('local');
    bindCriticalCssGenerationSettings(100_000);

    [$artifact] = criticalCssGenerationFixture('missing-artifact');
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            putGeneratedCriticalCssFixture($path);

            return $path;
        }
    };
    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    $action = new GenerateCriticalCssArtifactsAction(
        resolve(CriticalCssFailureRedactor::class),
    );

    $result = $action->handle(collect([$artifact]));

    expect($result->selectedArtifacts)->toBe(1)
        ->and($result->generatedArtifacts)->toBe(1)
        ->and($result->verifiedArtifacts)->toBe(1)
        ->and($result->skippedArtifacts)->toBe(0)
        ->and($result->failures)->toBe([])
        ->and($artifact->refresh()->status)->toBe(OptimizationStatus::Generated->value);
});

it('fails verification for missing and oversized generated files without regenerating them', function (): void {
    Storage::fake('local');
    bindCriticalCssGenerationSettings(20);

    [$missingArtifact] = criticalCssGenerationFixture(
        'missing-file',
        OptimizationStatus::Generated,
        'capell/frontend-optimizer/critical-css/missing-file.css',
    );
    [$oversizedArtifact] = criticalCssGenerationFixture(
        'oversized-file',
        OptimizationStatus::Generated,
        'capell/frontend-optimizer/critical-css/oversized-file.css',
    );
    Storage::disk('local')->put((string) $oversizedArtifact->critical_css_path, str_repeat('x', 21));

    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            throw new RuntimeException('Verification must not generate ' . $artifact->hash);
        }
    };
    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    $action = new GenerateCriticalCssArtifactsAction(
        resolve(CriticalCssFailureRedactor::class),
    );

    $result = $action->handle(collect([$missingArtifact, $oversizedArtifact]), verifyOnly: true);

    expect($result->selectedArtifacts)->toBe(2)
        ->and($result->generatedArtifacts)->toBe(0)
        ->and($result->verifiedArtifacts)->toBe(0)
        ->and($result->failures)->toHaveCount(2)
        ->and($result->failures[0])->toContain('missing-file')
        ->and($result->failures[1])->toContain('oversize')
        ->and($result->failures[1])->toContain('/20 emitted bytes');
});

it('can force a fresh generation for a release canary even when an artifact is deliverable', function (): void {
    Storage::fake('local');
    bindCriticalCssGenerationSettings(100_000);

    [$artifact, $profile] = criticalCssGenerationFixture(
        'fresh-canary',
        OptimizationStatus::Generated,
        'capell/frontend-optimizer/critical-css/fresh-canary.css',
    );
    putGeneratedCriticalCssFixture((string) $artifact->critical_css_path);
    $generator = new class implements CriticalCssGenerator
    {
        public int $calls = 0;

        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $this->calls++;
            $path = (string) $artifact->critical_css_path;
            putGeneratedCriticalCssFixture($path);

            return $path;
        }
    };
    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    $result = new GenerateCriticalCssArtifactsAction(
        resolve(CriticalCssFailureRedactor::class),
    )->handle(collect([$artifact]), force: true);

    expect($generator->calls)->toBe(1)
        ->and($result->generatedArtifacts)->toBe(1)
        ->and($result->verifiedArtifacts)->toBe(1)
        ->and($profile->refresh()->status)->toBe(OptimizationStatus::Generated->value);
});

/**
 * @return array{FrontendCriticalCssArtifact, FrontendRenderProfile}
 */
function criticalCssGenerationFixture(
    string $hash,
    OptimizationStatus $status = OptimizationStatus::Pending,
    ?string $path = null,
): array {
    $artifact = FrontendCriticalCssArtifact::query()->create([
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
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'critical_css_path' => $path,
        'hash' => 'profile-' . $hash,
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => $status->value,
    ]);

    return [$artifact, $profile];
}

function putGeneratedCriticalCssFixture(string $path): void
{
    $css = 'body{color:#111}' . str_repeat('/* validated capture */', 16);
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

function bindCriticalCssGenerationSettings(int $maxInlineCssBytes): void
{
    $reflection = new ReflectionClass(FrontendOptimizerSettings::class);
    $settings = $reflection->newInstanceWithoutConstructor();
    $settings->enable_critical_css = true;
    $settings->automatic_generation = true;
    $settings->profile_scope = OptimizationScope::Layout->value;
    $settings->viewports = ['390x844', '768x1024', '1440x900'];
    $settings->fold_multiplier = 1.0;
    $settings->extra_fold_pixels = 0;
    $settings->playwright_wait_strategy = 'domcontentloaded';
    $settings->playwright_timeout = 120;
    $settings->max_inline_css_bytes = $maxInlineCssBytes;

    app()->instance(FrontendOptimizerSettings::class, $settings);
}
