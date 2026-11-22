<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\AwaitingFirstRenderGrace;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

function withReleaseLayout(Closure $callback): void
{
    $root = realpath(sys_get_temp_dir()) . '/awaiting-grace-' . bin2hex(random_bytes(4));
    $release = $root . '/releases/release-one';
    File::ensureDirectoryExists($release);
    symlink($release, $root . '/current');
    $original = app()->basePath();

    try {
        app()->setBasePath($release);
        $callback($root);
    } finally {
        app()->setBasePath($original);
        File::deleteDirectory($root);
    }
}

it('starts the grace window at the release switch when the layout exposes it', function (): void {
    config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);

    withReleaseLayout(function (string $root): void {
        $grace = new AwaitingFirstRenderGrace;

        expect($grace->withinGrace('https://example.test/a'))->toBeTrue();

        $stamp = now()->subMinutes(61)->format('YmdHi.s');
        Process::run(['touch', '-h', '-t', $stamp, $root . '/current'])->throw();
        clearstatcache();

        expect($grace->withinGrace('https://example.test/a'))->toBeFalse();
    });
});

it('starts the grace window at the first sighting without a releases layout', function (): void {
    $this->freezeTime();
    config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);
    $grace = new AwaitingFirstRenderGrace;

    expect($grace->withinGrace('https://example.test/b'))->toBeTrue();

    $this->travel(61)->minutes();

    expect($grace->withinGrace('https://example.test/b'))->toBeFalse();
});

it('ends the grace window when the cache returns the first sighting as a numeric string', function (): void {
    $this->freezeTime();
    config()->set('capell-frontend-optimizer.awaiting_first_render.grace_minutes', 60);
    // The Redis store (and Valkey) returns stored integers as numeric strings.
    Cache::extend('numeric-strings', fn ($app): Repository => Cache::repository(new class extends ArrayStore
    {
        #[Override]
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) ? (string) $value : $value;
        }
    }));
    config()->set('cache.stores.numeric-strings', ['driver' => 'numeric-strings']);
    config()->set('cache.default', 'numeric-strings');
    $grace = new AwaitingFirstRenderGrace;

    expect($grace->withinGrace('https://example.test/c'))->toBeTrue();

    $this->travel(61)->minutes();

    expect($grace->withinGrace('https://example.test/c'))->toBeFalse();
});
