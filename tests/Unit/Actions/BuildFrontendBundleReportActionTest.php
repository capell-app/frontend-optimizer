<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\BuildFrontendBundleReportAction;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->releaseRoot = sys_get_temp_dir() . '/capell-bundle-report-' . Str::random(12);
    File::ensureDirectoryExists($this->releaseRoot . '/public/build');
    File::put($this->releaseRoot . '/public/build/manifest.json', json_encode([
        'resources/js/app.js' => ['file' => 'assets/app.js', 'isEntry' => true],
    ], JSON_THROW_ON_ERROR));
    File::ensureDirectoryExists($this->releaseRoot . '/public/build/assets');
    File::put($this->releaseRoot . '/public/build/assets/app.js', 'console.log(1);');

    $this->originalBasePath = app()->basePath();
    app()->setBasePath($this->releaseRoot);
    config()->set('app.release', null);
});

afterEach(function (): void {
    app()->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->releaseRoot);
});

it('records the release and commit from the release seal when the release directory is not a Git checkout', function (): void {
    File::put($this->releaseRoot . '/.capell-release-artifact.json', json_encode([
        'release' => 'capell-release-capell-fast-20261205121635',
        'app_commit' => '06f85c5b31032884f6633bcb42ad6b82b16e0e23',
    ], JSON_THROW_ON_ERROR));

    $report = (new BuildFrontendBundleReportAction)->handle($this->releaseRoot . '/public/build');

    expect(is_dir($this->releaseRoot . '/.git'))->toBeFalse()
        ->and($report['release_id'])->toBe('capell-release-capell-fast-20261205121635')
        ->and($report['git_sha'])->toBe('06f85c5');
});

it('prefers the configured release name over the seal', function (): void {
    config()->set('app.release', 'configured-release');
    File::put($this->releaseRoot . '/.capell-release-artifact.json', json_encode([
        'release' => 'sealed-release',
        'app_commit' => '06f85c5b31032884f6633bcb42ad6b82b16e0e23',
    ], JSON_THROW_ON_ERROR));

    $report = (new BuildFrontendBundleReportAction)->handle($this->releaseRoot . '/public/build');

    expect($report['release_id'])->toBe('configured-release');
});

it('leaves release and commit empty when neither Git nor a readable seal exists', function (): void {
    File::put($this->releaseRoot . '/.capell-release-artifact.json', '{not json');

    $report = (new BuildFrontendBundleReportAction)->handle($this->releaseRoot . '/public/build');

    expect($report['release_id'])->toBeNull()
        ->and($report['git_sha'])->toBeNull();
});
