<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

/**
 * Hashes a file once per distinct on-disk state.
 *
 * Request-path fingerprints would otherwise re-read and re-hash the generator
 * script, browsers manifest, node binary and compiled CSS on every uncached
 * render. The memo is keyed on realpath, algorithm and the file's stat identity
 * (size, mtime, ctime, inode), so a replaced or edited file is re-hashed while an
 * unchanged one costs a single stat call. A file touched within the last
 * {@see self::SETTLE_SECONDS} is never memoised, because a same-size in-place
 * rewrite inside the timestamp resolution would be indistinguishable.
 */
final class MemoisedFileHash
{
    public const int SETTLE_SECONDS = 2;

    /** @var array<string, array{identity: string, hash: string}> */
    private static array $memo = [];

    private static int $computations = 0;

    public static function hash(string $algorithm, string $path): string|false
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        $real = realpath($path);

        if ($stat === false || $real === false) {
            return false;
        }

        $identity = $stat['size'] . ':' . $stat['mtime'] . ':' . $stat['ctime'] . ':' . $stat['ino'];
        $key = $algorithm . ':' . $real;
        $cached = self::$memo[$key] ?? null;

        if ($cached !== null && $cached['identity'] === $identity) {
            return $cached['hash'];
        }

        self::$computations++;
        // capell-security-scan: local-stream reads a realpath()-resolved local asset file
        $hash = @hash_file($algorithm, $real);

        if (! is_string($hash)) {
            unset(self::$memo[$key]);

            return false;
        }

        // Only trust the stat identity once the file has settled by modification time (ctime cannot be back-dated, so it only joins the identity).
        if ($stat['mtime'] <= time() - self::SETTLE_SECONDS) {
            self::$memo[$key] = ['identity' => $identity, 'hash' => $hash];
        } else {
            unset(self::$memo[$key]);
        }

        return $hash;
    }

    public static function computations(): int
    {
        return self::$computations;
    }

    /** Forget every memoised hash (tests, or an Octane worker reset). */
    public static function flush(): void
    {
        self::$memo = [];
        self::$computations = 0;
    }
}
