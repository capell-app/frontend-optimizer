<?php

declare(strict_types=1);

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
        'signature' => ['assets' => [], 'urls' => ['https://example.test/']],
        'status' => OptimizationStatus::Queued->value,
    ]);
    FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->getKey(),
        'hash' => 'command-profile',
        'scope' => OptimizationScope::Layout->value,
        'signature' => ['assets' => []],
        'status' => OptimizationStatus::Queued->value,
    ]);
    app()->instance(CriticalCssGenerator::class, new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
            Storage::disk('local')->put($path, 'body{display:block}');

            return $path;
        }
    });

    $this->artisan('capell:frontend-optimizer:generate-critical-css', [
        '--artifact' => [$artifact->hash],
        '--json' => true,
    ])->assertSuccessful();

    $this->artisan('capell:frontend-optimizer:generate-critical-css', [
        '--all' => true,
        '--verify' => true,
    ])->assertSuccessful();
});

it('requires an explicit artifact selection and fails unknown artifacts', function (): void {
    $this->artisan('capell:frontend-optimizer:generate-critical-css')->assertFailed();

    $this->artisan('capell:frontend-optimizer:generate-critical-css', [
        '--artifact' => ['does-not-exist'],
    ])->assertFailed();
});
