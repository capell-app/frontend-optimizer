<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\ViteCssBundle;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;

afterEach(function (): void {
    File::deleteDirectory(public_path('frontend-optimizer-vite-test'));
    File::delete(public_path('frontend-optimizer-vite.hot'));
});

it('preserves manifest integrity nonce custom attributes and preload output', function (): void {
    $buildDirectory = 'frontend-optimizer-vite-test';
    File::ensureDirectoryExists(public_path($buildDirectory));
    File::put(public_path($buildDirectory . '/manifest.json'), json_encode([
        'resources/css/marketplace.css' => [
            'file' => 'assets/marketplace.css',
            'imports' => ['resources/js/vendor.js'],
            'integrity' => 'sha384-marketplace',
            'isEntry' => true,
            'src' => 'resources/css/marketplace.css',
        ],
        'resources/js/vendor.js' => [
            'file' => 'assets/vendor.js',
            'integrity' => 'sha384-vendor',
            'css' => ['assets/vendor.css'],
        ],
        'resources/css/vendor.css' => [
            'file' => 'assets/vendor.css',
            'integrity' => 'sha384-vendor-css',
        ],
    ], JSON_THROW_ON_ERROR));
    $vite = (new Vite)
        ->useBuildDirectory($buildDirectory)
        ->useIntegrityKey('integrity')
        ->useStyleTagAttributes(['data-turbo-track' => 'reload']);
    $vite->useCspNonce('nonce-value');
    $bundle = new ViteCssBundle($vite);

    $html = $bundle->blockingHtml('resources/css/marketplace.css');

    expect($html)->toBe($vite(['resources/css/marketplace.css'])->toHtml())
        ->and($html)->toContain(
            'integrity="sha384-marketplace"',
            'integrity="sha384-vendor-css"',
            'nonce="nonce-value"',
            'data-turbo-track="reload"',
            'rel="preload"',
        );
});

it('detects a Vite hot file and preserves the Vite client output', function (): void {
    $hotFile = public_path('frontend-optimizer-vite.hot');
    File::put($hotFile, 'http://localhost:5173');
    $vite = (new Vite)->useHotFile($hotFile);
    $bundle = new ViteCssBundle($vite);

    expect($bundle->isHot())->toBeTrue()
        ->and($bundle->blockingHtml('resources/css/marketplace.css'))
        ->toBe($vite(['resources/css/marketplace.css'])->toHtml())
        ->toContain('@vite/client');
});
