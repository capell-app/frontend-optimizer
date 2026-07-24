<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemAdapter;

final class CriticalCssArtifactValidator
{
    private const int MINIMUM_OUTPUT_BYTES = 256;

    public function __construct(private readonly Factory $filesystems) {}

    /** @param array<int, string> $expectedStylesheetPaths */
    public function validates(string $criticalCssPath, array $expectedStylesheetPaths): bool
    {
        /** @var FilesystemAdapter $disk */
        $disk = $this->filesystems->disk('local');
        $manifestPath = $this->manifestPath($criticalCssPath);

        if (! $disk->exists($criticalCssPath) || ! $disk->exists($manifestPath)) {
            return false;
        }

        $css = $disk->get($criticalCssPath);
        $manifestJson = $disk->get($manifestPath);

        if (! is_string($css) || ! is_string($manifestJson)) {
            return false;
        }

        $manifest = json_decode($manifestJson, true);

        if (! is_array($manifest)) {
            return false;
        }

        $expected = $this->normalizedPaths($expectedStylesheetPaths);
        $capturedExpected = $this->normalizedPaths($manifest['expected_stylesheet_paths'] ?? null);
        $activated = $this->normalizedPaths($manifest['activated_stylesheet_paths'] ?? null);
        $readable = $this->normalizedPaths($manifest['readable_stylesheet_paths'] ?? null);
        $outputBytes = $manifest['output_bytes'] ?? null;
        $outputSha256 = $manifest['output_sha256'] ?? null;
        $ruleCount = $manifest['stylesheet_rule_count'] ?? null;

        return $expected !== []
            && $capturedExpected === $expected
            && $activated === $expected
            && $readable === $expected
            && is_int($ruleCount)
            && $ruleCount > 0
            && is_int($outputBytes)
            && $outputBytes >= self::MINIMUM_OUTPUT_BYTES
            && strlen($css) === $outputBytes
            && is_string($outputSha256)
            && hash_equals(hash('sha256', $css), $outputSha256);
    }

    public function digest(string $criticalCssPath): ?string
    {
        /** @var FilesystemAdapter $disk */
        $disk = $this->filesystems->disk('local');

        if (! $disk->exists($criticalCssPath)) {
            return null;
        }

        $css = $disk->get($criticalCssPath);

        return is_string($css) ? hash('sha256', $css) : null;
    }

    public function manifestPath(string $criticalCssPath): string
    {
        return $criticalCssPath . '.json';
    }

    /** @return array<int, string> */
    private function normalizedPaths(mixed $paths): array
    {
        if (! is_array($paths)) {
            return [];
        }

        $normalized = array_values(array_unique(array_filter(array_map(
            static function (mixed $path): ?string {
                if (! is_string($path) || $path === '') {
                    return null;
                }

                if (str_starts_with($path, '/')) {
                    return $path;
                }

                $urlPath = parse_url($path, PHP_URL_PATH);

                return is_string($urlPath) && str_starts_with($urlPath, '/') ? $urlPath : null;
            },
            $paths,
        ))));
        sort($normalized);

        return $normalized;
    }
}
