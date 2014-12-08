<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

it('bounds concurrent captures and captures every target exactly once', function (?int $concurrency, int $expected): void {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $urls = array_map(static fn (int $index): string => 'https://public.example.test/page-' . $index, range(1, 6));
    $payload = [
        'eligible_stylesheet_paths' => ['/build/hero.css'],
        'targets' => array_map(static fn (string $url): array => [
            'address' => '127.0.0.1',
            'host' => 'public.example.test',
            'url' => $url,
        ], $urls),
    ];

    if ($concurrency !== null) {
        $payload['capture_concurrency'] = $concurrency;
    }

    $disk->put('payload.json', json_encode($payload, JSON_THROW_ON_ERROR));
    $process = criticalCssConcurrencyProcess();
    $process->mustRun();
    $observations = json_decode((string) $disk->get('observations.json'), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($observations) || ! is_array($observations['urls'] ?? null)) {
        throw new RuntimeException('Expected capture observations with target URLs.');
    }

    expect($observations)->toMatchArray(['active' => 0, 'maximum' => $expected])
        ->and($observations['urls'])->toHaveCount(count($urls))->toEqualCanonicalizing($urls);
    $disk->assertExists('critical.css');
})->with([
    'unchanged default' => [null, 4],
    'serial captures' => [1, 1],
    'two captures' => [2, 2],
    'bounded by target count' => [8, 6],
]);

it('rejects invalid capture concurrency before launching a browser', function (mixed $concurrency): void {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $disk->put('payload.json', json_encode([
        'capture_concurrency' => $concurrency,
        'targets' => [[
            'address' => '127.0.0.1',
            'host' => 'public.example.test',
            'url' => 'https://public.example.test/landing',
        ]],
    ], JSON_THROW_ON_ERROR));
    $process = criticalCssConcurrencyProcess();
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Critical CSS capture concurrency must be an integer of at least 1.');
    $disk->assertMissing('observations.json');
    $disk->assertMissing('critical.css');
})->with([0, -1, 1.5, '2', 'invalid', true, null]);

function criticalCssConcurrencyProcess(): Process
{
    $packageDirectory = dirname(__DIR__, 3);
    $disk = Storage::disk('local');

    return new Process([
        'node',
        '--loader',
        $packageDirectory . '/tests/JavaScript/fixtures/generate-critical-css-concurrency-loader.mjs',
        $packageDirectory . '/resources/js/generate-critical-css.mjs',
        $disk->path('payload.json'),
        $disk->path('critical.css'),
    ], env: ['CAPELL_CAPTURE_OBSERVATION_PATH' => $disk->path('observations.json')]);
}
