<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

final class CriticalCssGeneratorRuntime
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly ExecutableFinder $executableFinder,
    ) {}

    public function fingerprint(): ?string
    {
        $identity = $this->identity();

        if ($identity === null) {
            return null;
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, bool|string|null>|null */
    private function identity(): ?array
    {
        $scriptPath = $this->scriptPath();
        $configuredNodeBinary = config('capell-frontend-optimizer.playwright.node_binary', 'node');

        if (! is_string($configuredNodeBinary)
            || $configuredNodeBinary === ''
            || ! $this->files->isFile($scriptPath)) {
            return null;
        }

        $resolvedNodeBinary = $this->resolveExecutable($configuredNodeBinary);

        if ($resolvedNodeBinary === null) {
            return null;
        }

        $configuredBrowsersPath = config('capell-frontend-optimizer.playwright.browsers_path');
        $runtimeEnvironment = is_string($configuredBrowsersPath) && $configuredBrowsersPath !== ''
            ? ['PLAYWRIGHT_BROWSERS_PATH' => $configuredBrowsersPath]
            : null;
        $browsersManifestPath = $this->browsersManifestPath();

        if ($browsersManifestPath === null) {
            return null;
        }

        $scriptFingerprint = MemoisedFileHash::hash('sha256', $scriptPath);
        $browsersManifestFingerprint = MemoisedFileHash::hash('sha256', $browsersManifestPath);

        if (! is_string($scriptFingerprint) || ! is_string($browsersManifestFingerprint)) {
            return null;
        }

        $runtime = $this->probeRuntime($resolvedNodeBinary, $browsersManifestFingerprint, $runtimeEnvironment);

        if ($runtime === null) {
            return null;
        }

        $browserExecutable = $runtime['browser_executable'];

        return [
            'browser_executable' => $this->normalizePath($browserExecutable),
            'browser_executable_exists' => $this->files->isFile($browserExecutable),
            'browsers_manifest_sha256' => $browsersManifestFingerprint,
            'browsers_path' => is_string($configuredBrowsersPath) && $configuredBrowsersPath !== ''
                ? $this->normalizePath($configuredBrowsersPath)
                : null,
            'node_binary' => $configuredNodeBinary,
            'node_executable' => $this->normalizePath($resolvedNodeBinary),
            'node_version' => $runtime['node_version'],
            'script_sha256' => $scriptFingerprint,
        ];
    }

    /**
     * Node and Playwright startup are build-tool work, even when a public render
     * only needs to identify an existing CSS artifact. Reuse those probe results
     * across requests, but derive the key from executable contents, not a stat
     * timestamp that can miss an in-place upgrade within the same second.
     *
     * @param  array<string, string>|null  $environment
     * @return array{node_version: string, browser_executable: string}|null
     */
    private function probeRuntime(string $nodeBinary, string $browsersManifestFingerprint, ?array $environment): ?array
    {
        $executableFingerprint = MemoisedFileHash::hash('xxh128', $nodeBinary);

        if (! is_string($executableFingerprint)) {
            return null;
        }

        $key = 'capell:critical-css:runtime-probe:v1:' . hash('sha256', json_encode([
            'host' => gethostname(),
            'directory' => dirname(__DIR__, 2),
            'node' => $this->normalizePath($nodeBinary),
            'executable' => $executableFingerprint,
            'browsers_manifest' => $browsersManifestFingerprint,
            'environment' => $environment,
            'inherited_environment' => array_map(static fn (string $name): string|false => getenv($name), [
                'PLAYWRIGHT_BROWSERS_PATH', 'HOME', 'USERPROFILE', 'XDG_CACHE_HOME', 'LOCALAPPDATA', 'INIT_CWD', 'NODE_OPTIONS',
            ]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        try {
            $cached = Cache::get($key);
        } catch (Throwable) {
            // An unavailable cache must not make an installed generator unavailable.
            return $this->runRuntimeProbes($nodeBinary, $environment);
        }

        if (is_array($cached)
            && is_string($cached['node_version'] ?? null)
            && $cached['node_version'] !== ''
            && is_string($cached['browser_executable'] ?? null)
            && $cached['browser_executable'] !== '') {
            return ['node_version' => $cached['node_version'], 'browser_executable' => $cached['browser_executable']];
        }

        $runtime = $this->runRuntimeProbes($nodeBinary, $environment);

        if ($runtime !== null) {
            try {
                Cache::put($key, $runtime, 3600);
            } catch (Throwable) {
                // The successfully probed identity remains valid without memoisation.
            }
        }

        return $runtime;
    }

    /**
     * @param  array<string, string>|null  $environment
     * @return array{node_version: string, browser_executable: string}|null
     */
    private function runRuntimeProbes(string $nodeBinary, ?array $environment): ?array
    {
        $nodeVersion = $this->processOutput([$nodeBinary, '--version']);
        $browserExecutable = $this->processOutput([
            $nodeBinary,
            '-e',
            "process.stdout.write(require('playwright').chromium.executablePath())",
        ], dirname(__DIR__, 2), $environment);

        return $nodeVersion !== null && $browserExecutable !== null
            ? ['node_version' => $nodeVersion, 'browser_executable' => $browserExecutable]
            : null;
    }

    /**
     * Locate the Playwright browsers manifest the generator will actually load.
     *
     * `require('playwright')` resolves through Node's upward `node_modules`
     * walk, so the manifest is only package-local when this package has been
     * installed with its own dependency tree. In the companion-package
     * monorepo (and in CI, which runs a single root `npm ci`) the dependency is
     * hoisted to the repository root instead, so a package-local-only lookup
     * silently reported the runtime as unfingerprintable. Mirror Node's own
     * resolution rather than assuming one layout.
     */
    private function browsersManifestPath(): ?string
    {
        $directory = dirname(__DIR__, 2);

        while (true) {
            $candidate = $directory . '/node_modules/playwright-core/browsers.json';

            if ($this->files->isFile($candidate)) {
                return $candidate;
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                return null;
            }

            $directory = $parent;
        }
    }

    private function resolveExecutable(string $binary): ?string
    {
        if (str_contains($binary, DIRECTORY_SEPARATOR)) {
            return is_executable($binary) ? $binary : null;
        }

        try {
            $resolved = $this->executableFinder->find($binary);
        } catch (Throwable) {
            return null;
        }

        return is_string($resolved) && $resolved !== '' ? $resolved : null;
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>|null  $environment
     */
    private function processOutput(array $command, ?string $workingDirectory = null, ?array $environment = null): ?string
    {
        try {
            $process = new Process($command, $workingDirectory, $environment);
            $process->setTimeout(5);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $output = trim($process->getOutput());

            return $output !== '' ? $output : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function scriptPath(): string
    {
        $configuredPath = config('capell-frontend-optimizer.playwright.script');

        return is_string($configuredPath) && $configuredPath !== ''
            ? $configuredPath
            : dirname(__DIR__, 2) . '/resources/js/generate-critical-css.mjs';
    }

    private function normalizePath(string $path): string
    {
        $resolved = realpath($path);

        return $resolved !== false ? $resolved : $path;
    }
}
