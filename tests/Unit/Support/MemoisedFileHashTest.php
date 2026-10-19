<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\MemoisedFileHash;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    MemoisedFileHash::flush();
    $this->directory = storage_path('framework/testing/memoised-file-hash');
    File::ensureDirectoryExists($this->directory);
    $this->path = $this->directory . '/subject.txt';
});

afterEach(function (): void {
    MemoisedFileHash::flush();
    File::deleteDirectory($this->directory);
});

function settledFile(string $path, string $contents, int $age = 60): void
{
    File::put($path, $contents);
    touch($path, time() - $age);
}

it('hashes an unchanged settled file once and returns the uncached value', function (): void {
    settledFile($this->path, 'alpha');

    $first = MemoisedFileHash::hash('sha256', $this->path);
    $second = MemoisedFileHash::hash('sha256', $this->path);
    $third = MemoisedFileHash::hash('sha256', $this->path);

    expect($first)->toBe(hash_file('sha256', $this->path))
        ->and($second)->toBe($first)
        ->and($third)->toBe($first)
        ->and(MemoisedFileHash::computations())->toBe(1);
});

it('keeps algorithms separate', function (): void {
    settledFile($this->path, 'alpha');

    expect(MemoisedFileHash::hash('sha256', $this->path))->toBe(hash_file('sha256', $this->path))
        ->and(MemoisedFileHash::hash('xxh128', $this->path))->toBe(hash_file('xxh128', $this->path))
        ->and(MemoisedFileHash::computations())->toBe(2);
});

it('rehashes when the file size changes', function (): void {
    settledFile($this->path, 'alpha');
    $first = MemoisedFileHash::hash('sha256', $this->path);

    settledFile($this->path, 'alpha-longer');
    $second = MemoisedFileHash::hash('sha256', $this->path);

    expect($second)->not->toBe($first)->toBe(hash_file('sha256', $this->path))
        ->and(MemoisedFileHash::computations())->toBe(2);
});

it('rehashes a same-size rewrite when the modification time changes', function (): void {
    settledFile($this->path, 'v22.1.0', 120);
    $first = MemoisedFileHash::hash('sha256', $this->path);

    settledFile($this->path, 'v22.2.0', 90);
    $second = MemoisedFileHash::hash('sha256', $this->path);

    expect($second)->not->toBe($first)
        ->and(MemoisedFileHash::computations())->toBe(2);
});

it('never memoises a file modified inside the settle window', function (): void {
    File::put($this->path, 'v22.1.0');
    $first = MemoisedFileHash::hash('sha256', $this->path);

    File::put($this->path, 'v22.2.0');
    $second = MemoisedFileHash::hash('sha256', $this->path);

    expect($second)->not->toBe($first)->toBe(hash_file('sha256', $this->path))
        ->and(MemoisedFileHash::computations())->toBe(2);
});

it('returns false for a missing file and recovers when it appears', function (): void {
    expect(MemoisedFileHash::hash('sha256', $this->path))->toBeFalse();

    settledFile($this->path, 'alpha');

    expect(MemoisedFileHash::hash('sha256', $this->path))->toBe(hash_file('sha256', $this->path));
});

it('stops serving a hash once the file is removed', function (): void {
    settledFile($this->path, 'alpha');
    MemoisedFileHash::hash('sha256', $this->path);
    File::delete($this->path);

    expect(MemoisedFileHash::hash('sha256', $this->path))->toBeFalse();
});

it('flush forgets memoised hashes', function (): void {
    settledFile($this->path, 'alpha');
    MemoisedFileHash::hash('sha256', $this->path);
    MemoisedFileHash::flush();
    MemoisedFileHash::hash('sha256', $this->path);

    expect(MemoisedFileHash::computations())->toBe(1);
});
