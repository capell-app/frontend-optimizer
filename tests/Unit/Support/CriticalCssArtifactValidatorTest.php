<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\CriticalCssArtifactValidator;
use Illuminate\Support\Facades\Storage;

it('matches absolute capture urls to canonical stylesheet paths', function (): void {
    Storage::fake('local');

    $path = 'capell/frontend-optimizer/critical-css/homepage.css';
    $css = '.homepage { display: grid; }' . str_repeat('/* captured */', 20);
    $stylesheetPaths = ['/build/assets/frontend-current.css'];

    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => $stylesheetPaths,
        'activated_stylesheet_paths' => $stylesheetPaths,
        'readable_stylesheet_paths' => $stylesheetPaths,
        'stylesheet_rule_count' => 120,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));

    expect(resolve(CriticalCssArtifactValidator::class)->validates(
        $path,
        ['https://capell.test/build/assets/frontend-current.css'],
    ))->toBeTrue();
});
