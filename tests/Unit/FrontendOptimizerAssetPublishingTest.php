<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Illuminate\Support\ServiceProvider;

it('publishes the critical css navigation runtime at its public url', function (): void {
    $publishPaths = ServiceProvider::pathsToPublish(
        FrontendOptimizerServiceProvider::class,
        'capell-frontend-optimizer-assets',
    );

    $sourcePath = array_key_first($publishPaths);

    expect($publishPaths)->toHaveCount(1)
        ->and(is_string($sourcePath) ? realpath($sourcePath) : false)->toBe(realpath(dirname(__DIR__, 2) . '/resources/dist'))
        ->and($publishPaths[$sourcePath] ?? null)->toBe(public_path('vendor/capell-frontend-optimizer'))
        ->and(file_exists(dirname(__DIR__, 2) . '/resources/dist/critical-css-navigation.js'))->toBeTrue();
});
