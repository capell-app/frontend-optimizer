<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Filesystem\Filesystem;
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
        $nodeVersion = $this->processOutput([$resolvedNodeBinary, '--version']);
        $browserExecutable = $this->processOutput([
            $resolvedNodeBinary,
            '-e',
            "process.stdout.write(require('playwright').chromium.executablePath())",
        ], dirname(__DIR__, 2), $runtimeEnvironment);
        $browsersManifestPath = $this->browsersManifestPath();

        if ($nodeVersion === null
            || $browserExecutable === null
            || $browsersManifestPath === null) {
            return null;
        }

        $scriptFingerprint = hash_file('sha256', $scriptPath);
        $browsersManifestFingerprint = hash_file('sha256', $browsersManifestPath);

        if (! is_string($scriptFingerprint) || ! is_string($browsersManifestFingerprint)) {
            return null;
        }

        return [
            'browser_executable' => $this->normalizePath($browserExecutable),
            'browser_executable_exists' => $this->files->isFile($browserExecutable),
            'browsers_manifest_sha256' => $browsersManifestFingerprint,
            'browsers_path' => is_string($configuredBrowsersPath) && $configuredBrowsersPath !== ''
                ? $this->normalizePath($configuredBrowsersPath)
                : null,
            'node_binary' => $configuredNodeBinary,
            'node_executable' => $this->normalizePath($resolvedNodeBinary),
            'node_version' => $nodeVersion,
            'script_sha256' => $scriptFingerprint,
        ];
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
