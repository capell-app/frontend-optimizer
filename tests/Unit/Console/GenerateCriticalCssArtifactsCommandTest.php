<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\Storage;

it('generates selected critical css artifacts and verifies all generated artifacts', function (): void {
    Storage::fake('local');
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'hash' => 'command-artifact',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/frontend.css',
            'slot' => 'above_fold',
        ]], 'urls' => ['https://example.test/']],
        'status' => OptimizationStatus::Queued->value,
    ]);
    FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'command-profile',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Queued->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            $css = 'body{display:block}' . str_repeat('/* validated capture */', 16);
            Storage::disk('local')->put($path, $css);
            Storage::disk('local')->put($path . '.json', json_encode([
                'expected_stylesheet_paths' => ['/build/frontend.css'],
                'activated_stylesheet_paths' => ['/build/frontend.css'],
                'readable_stylesheet_paths' => ['/build/frontend.css'],
                'stylesheet_rule_count' => 1,
                'output_bytes' => strlen($css),
                'output_sha256' => hash('sha256', $css),
            ], JSON_THROW_ON_ERROR));

            return $path;
        }
    };
    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));

    $this->artisan('capell:frontend-optimizer:generate-critical-css', [
        '--artifact' => [$artifact->hash],
        '--json' => true,
    ])->assertSuccessful();

    $this->artisan('capell:frontend-optimizer:generate-critical-css', [
        '--all' => true,
        '--verify' => true,
    ])->assertSuccessful();
});

it('captures the pages again on request after a redesign', function (): void {
    Storage::fake('local');
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'hash' => 'redesigned-artifact',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/frontend.css',
            'slot' => 'above_fold',
        ]], 'urls' => ['https://example.test/']],
        'status' => OptimizationStatus::Queued->value,
    ]);
    FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'redesigned-profile',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Queued->value,
    ]);
    $generator = new class implements CriticalCssGenerator
    {
        public string $colour = 'red';

        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            $css = 'body{color:' . $this->colour . '}' . str_repeat('/* validated capture */', 16);
            Storage::disk('local')->put($path, $css);
            Storage::disk('local')->put($path . '.json', json_encode([
                'expected_stylesheet_paths' => ['/build/frontend.css'],
                'activated_stylesheet_paths' => ['/build/frontend.css'],
                'readable_stylesheet_paths' => ['/build/frontend.css'],
                'stylesheet_rule_count' => 1,
                'output_bytes' => strlen($css),
                'output_sha256' => hash('sha256', $css),
            ], JSON_THROW_ON_ERROR));

            return $path;
        }
    };
    app()->instance(GenerateCriticalCssAction::class, new GenerateCriticalCssAction($generator));
    $this->artisan('capell:frontend-optimizer:generate-critical-css', ['--all' => true])->assertSuccessful();

    $generator->colour = 'blue';
    $this->artisan('capell:frontend-optimizer:generate-critical-css', ['--all' => true, '--force' => true])->assertSuccessful();

    expect(Storage::disk('local')->get('capell/frontend-optimizer/critical-css/redesigned-artifact.css'))->toContain('color:blue');
});

it('requires an explicit artifact selection and fails unknown artifacts', function (): void {
    $this->artisan('capell:frontend-optimizer:generate-critical-css')->assertFailed();

    $this->artisan('capell:frontend-optimizer:generate-critical-css', [
        '--artifact' => ['does-not-exist'],
    ])->assertFailed();
});
