<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\TableName;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Actions\RequestAwaitingFirstRenderUrlsAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssUrlStatusesAction;
use Capell\FrontendOptimizer\Contracts\OptimizingFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Data\CriticalCssUrlStatusData;
use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Capell\FrontendOptimizer\Support\AwaitingFirstRenderGrace;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionFunction;
use Symfony\Component\Process\Process;
use Throwable;

final class FrontendOptimizerHealthCheck implements ChecksExtensionHealth
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * Existing extension health checks probe storage; CLI callers must opt in.
     *
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(bool $probeStorage = true): Collection
    {
        $check = new self;

        $diagnostics = collect([
            $check->rendererBindingCheck(),
            $probeStorage ? $check->manifestStorageWritableCheck() : $check->unprobedStorageCheck('manifest_storage'),
            $probeStorage ? $check->criticalCssStorageWritableCheck() : $check->unprobedStorageCheck('critical_css_storage'),
            $check->generatorReadinessCheck(),
            $check->generationQueueDriverCheck(),
            $check->artifactStorageTableCheck(),
        ]);

        if (! $check->artifactStorageIsReady()) {
            return $diagnostics;
        }

        return $diagnostics->concat($check->criticalCssUrlChecks());
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    /**
     * Asserts the public asset-manifest renderer contract is bound to the optimizer's
     * implementation, so optimization is actually applied to anonymous page output.
     */
    public function rendererBindingCheck(): DoctorCheckResultData
    {
        $isBound = $this->optimizerRendererIsBound();

        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.renderer_binding.label'),
            passed: $isBound,
            message: $isBound
                ? (string) __('capell-frontend-optimizer::health.renderer_binding.passed')
                : (string) __('capell-frontend-optimizer::health.renderer_binding.failed'),
            remediation: $isBound
                ? null
                : (string) __('capell-frontend-optimizer::health.renderer_binding.remediation'),
            id: 'legacy.frontend.optimizer.asset.renderer.binding',
        );
    }

    /**
     * Asserts the storage disk used for render-profile manifests and generated
     * critical CSS is writable, since both are written to disk during operation.
     */
    public function manifestStorageWritableCheck(): DoctorCheckResultData
    {
        $isWritable = $this->storagePathIsWritable($this->manifestDirectory());

        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.manifest_storage.label'),
            passed: $isWritable,
            message: $isWritable
                ? (string) __('capell-frontend-optimizer::health.manifest_storage.passed')
                : (string) __('capell-frontend-optimizer::health.manifest_storage.failed'),
            remediation: $isWritable
                ? null
                : (string) __('capell-frontend-optimizer::health.manifest_storage.remediation'),
            id: 'legacy.frontend.optimizer.manifest.storage',
        );
    }

    public function criticalCssStorageWritableCheck(): DoctorCheckResultData
    {
        $isWritable = $this->storagePathIsWritable($this->criticalCssDirectory());

        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.critical_css_storage.label'),
            passed: $isWritable,
            message: $isWritable
                ? (string) __('capell-frontend-optimizer::health.critical_css_storage.passed')
                : (string) __('capell-frontend-optimizer::health.critical_css_storage.failed'),
            remediation: $isWritable
                ? null
                : (string) __('capell-frontend-optimizer::health.critical_css_storage.remediation'),
            id: 'legacy.frontend.optimizer.critical.css.storage',
        );
    }

    public function generatorReadinessCheck(): DoctorCheckResultData
    {
        $isReady = $this->generatorIsReady();

        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.generator.label'),
            passed: $isReady,
            message: $isReady
                ? (string) __('capell-frontend-optimizer::health.generator.passed')
                : (string) __('capell-frontend-optimizer::health.generator.failed'),
            remediation: $isReady
                ? null
                : (string) __('capell-frontend-optimizer::health.generator.remediation'),
            id: 'legacy.frontend.optimizer.critical.css.generator',
        );
    }

    /**
     * Automatic generation requires a durable worker queue so capture cannot
     * occupy the web process during or after the public response.
     */
    public function generationQueueDriverCheck(): DoctorCheckResultData
    {
        $isSafe = ! $this->generationQueueIsUnsafe();

        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.queue_driver.label'),
            passed: $isSafe,
            message: $isSafe
                ? (string) __('capell-frontend-optimizer::health.queue_driver.passed')
                : (string) __('capell-frontend-optimizer::health.queue_driver.failed'),
            remediation: $isSafe
                ? null
                : (string) __('capell-frontend-optimizer::health.queue_driver.remediation'),
            id: 'legacy.frontend.optimizer.generation.queue.driver',
        );
    }

    public function artifactStorageTableCheck(): DoctorCheckResultData
    {
        $exists = $this->artifactStorageIsReady();

        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.artifact_storage.label'),
            passed: $exists,
            message: $exists
                ? (string) __('capell-frontend-optimizer::health.artifact_storage.passed')
                : (string) __('capell-frontend-optimizer::health.artifact_storage.failed'),
            remediation: $exists
                ? null
                : (string) __('capell-frontend-optimizer::health.artifact_storage.remediation'),
            id: 'frontend-optimizer.artifact-storage',
        );
    }

    /** @return Collection<int, DoctorCheckResultData> */
    public function criticalCssUrlChecks(): Collection
    {
        if (! resolve(CriticalCssSettings::class)->automaticGenerationEnabled()) {
            return collect([new DoctorCheckResultData(
                label: (string) __('capell-frontend-optimizer::health.artifact_state.empty_label'),
                passed: true,
                message: (string) __('capell-frontend-optimizer::health.artifact_state.empty_disabled'),
                id: 'frontend-optimizer.artifact-state.disabled',
            )]);
        }

        $scan = ResolveCriticalCssUrlStatusesAction::make()->scan();
        $statuses = $scan['statuses'];
        $awaiting = $scan['awaiting'];

        if ($statuses->isEmpty() && $awaiting === []) {
            return collect([new DoctorCheckResultData(
                label: (string) __('capell-frontend-optimizer::health.artifact_state.empty_label'),
                passed: false,
                message: (string) __('capell-frontend-optimizer::health.artifact_state.empty_failed'),
                remediation: (string) __('capell-frontend-optimizer::health.artifact_state.remediation'),
                id: 'frontend-optimizer.artifact-state.empty',
            )]);
        }

        $grace = resolve(AwaitingFirstRenderGrace::class);
        $bypassConfigured = RequestAwaitingFirstRenderUrlsAction::make()->bypassConfigured();
        // A deployment pauses generation while it switches releases. Nothing can render or
        // generate until it resumes, so an undelivered URL is waiting on the pause, not failing.
        $generationPaused = resolve(CriticalCssGenerationPause::class)->isPaused();
        $awaitingChecks = collect($awaiting)->map(static function (string $url) use ($grace, $bypassConfigured, $generationPaused): DoctorCheckResultData {
            if ($generationPaused) {
                return new DoctorCheckResultData(
                    label: (string) __('capell-frontend-optimizer::health.artifact_state.label', ['url' => $url]),
                    passed: true,
                    message: (string) __('capell-frontend-optimizer::health.artifact_state.generation_paused', ['attempts' => 0]),
                    remediation: null,
                    id: 'frontend-optimizer.artifact-state.' . hash('sha256', $url),
                    severity: DoctorCheckSeverity::Warning,
                    evidence: ['state' => 'generation_paused', 'url' => $url, 'warning_count' => 1],
                );
            }

            $withinGrace = ! $grace->isOverdue($url, $bypassConfigured);

            return new DoctorCheckResultData(
                label: (string) __('capell-frontend-optimizer::health.artifact_state.label', ['url' => $url]),
                passed: $withinGrace,
                message: $withinGrace
                    ? (string) __('capell-frontend-optimizer::health.artifact_state.awaiting_first_render')
                    : (string) __('capell-frontend-optimizer::health.artifact_state.awaiting_overdue'),
                remediation: $bypassConfigured
                    ? (string) __('capell-frontend-optimizer::health.artifact_state.awaiting_remediation')
                    : (string) __('capell-frontend-optimizer::health.artifact_state.awaiting_bypass_hint'),
                id: 'frontend-optimizer.artifact-state.' . hash('sha256', $url),
                severity: $withinGrace ? DoctorCheckSeverity::Warning : DoctorCheckSeverity::Critical,
                evidence: ['state' => $withinGrace ? 'awaiting_first_render' : 'awaiting_first_render_overdue', 'url' => $url],
            );
        });

        return $statuses->map(function (CriticalCssUrlStatusData $status) use ($generationPaused): DoctorCheckResultData {
            $deliverable = $status->state->isDeliverable();

            if ($generationPaused && ! $deliverable && ! $status->retryExhausted
                && in_array($status->state, [CriticalCssArtifactState::Missing, CriticalCssArtifactState::Stale], true)) {
                return new DoctorCheckResultData(
                    label: (string) __('capell-frontend-optimizer::health.artifact_state.label', ['url' => $status->url]),
                    passed: true,
                    message: (string) __('capell-frontend-optimizer::health.artifact_state.generation_paused', ['attempts' => $status->attempts]),
                    remediation: null,
                    id: 'frontend-optimizer.artifact-state.' . hash('sha256', $status->url),
                    severity: DoctorCheckSeverity::Warning,
                    evidence: [
                        'artifact_id' => $status->artifactId,
                        'attempts' => $status->attempts,
                        'state' => 'generation_paused',
                        'url' => $status->url,
                        'warning_count' => 1,
                    ],
                );
            }

            $passed = $deliverable || $status->generationPending;

            return new DoctorCheckResultData(
                label: (string) __('capell-frontend-optimizer::health.artifact_state.label', ['url' => $status->url]),
                passed: $passed,
                message: match (true) {
                    $deliverable => (string) __('capell-frontend-optimizer::health.artifact_state.passed', [
                        'bytes' => $status->bytes ?? 0,
                        'attempts' => $status->attempts,
                    ]),
                    $status->generationPending => (string) __('capell-frontend-optimizer::health.artifact_state.generation_pending', [
                        'attempts' => $status->attempts,
                        'limit' => resolve(CriticalCssSettings::class)->generationRetryMaxAttempts(),
                        'next' => $status->nextAttemptAt ?? (string) __('capell-frontend-optimizer::health.values.not_scheduled'),
                    ]),
                    default => (string) __(
                        $status->state === CriticalCssArtifactState::Truncated
                            ? 'capell-frontend-optimizer::health.artifact_state.truncated'
                            : 'capell-frontend-optimizer::health.artifact_state.failed',
                        [
                            'state' => $status->state->value,
                            'bytes' => $status->bytes ?? 0,
                            'limit' => $status->maxBytes,
                            'attempts' => $status->attempts,
                            'next' => $status->nextAttemptAt ?? (string) __('capell-frontend-optimizer::health.values.not_scheduled'),
                            'exhausted' => (string) __($status->retryExhausted
                                ? 'capell-frontend-optimizer::health.values.yes'
                                : 'capell-frontend-optimizer::health.values.no'),
                        ],
                    ),
                },
                remediation: $deliverable
                    ? null
                    : (string) __('capell-frontend-optimizer::health.artifact_state.remediation'),
                id: 'frontend-optimizer.artifact-state.' . hash('sha256', $status->url),
                severity: $status->generationPending ? DoctorCheckSeverity::Warning : DoctorCheckSeverity::Critical,
                evidence: [
                    'artifact_id' => $status->artifactId,
                    'attempts' => $status->attempts,
                    'bytes' => $status->bytes,
                    'max_bytes' => $status->maxBytes,
                    'next_attempt_at' => $status->nextAttemptAt,
                    'retry_exhausted' => $status->retryExhausted,
                    'state' => $status->generationPending ? 'generation_pending' : $status->state->value,
                    'url' => $status->url,
                    ...($status->generationPending ? ['warning_count' => 1] : []),
                ],
            );
        })->concat($awaitingChecks)->values();
    }

    public function artifactStorageIsReady(): bool
    {
        return Schema::hasColumns(TableName::resolve('frontend_render_profiles'), ['last_selected_at', 'selection_key'])
            && Schema::hasColumns(TableName::resolve('frontend_critical_css_artifacts'), [
                'generation_attempts',
                'last_generation_attempt_at',
                'next_generation_attempt_at',
            ]);
    }

    public function optimizerRendererIsBound(): bool
    {
        if (! app()->bound(FrontendResourcePlanRenderer::class)) {
            return false;
        }

        if (app()->resolved(FrontendResourcePlanRenderer::class)) {
            try {
                return resolve(FrontendResourcePlanRenderer::class) instanceof OptimizingFrontendResourcePlanRenderer;
            } catch (Throwable) {
                return false;
            }
        }

        $binding = app()->getBindings()[FrontendResourcePlanRenderer::class] ?? null;

        if (! is_array($binding)) {
            return false;
        }

        $concrete = $binding['concrete'] ?? null;

        if ($concrete instanceof Closure) {
            $concrete = new ReflectionFunction($concrete)->getStaticVariables()['concrete'] ?? null;
        }

        return is_string($concrete) && is_a($concrete, OptimizingFrontendResourcePlanRenderer::class, true);
    }

    public function storageDiskIsWritable(): bool
    {
        return $this->storagePathIsWritable($this->manifestDirectory())
            && $this->storagePathIsWritable($this->criticalCssDirectory());
    }

    public function generatorIsReady(): bool
    {
        return $this->nodeBinaryCanRun()
            && $this->generatorScriptExists()
            && $this->playwrightDependencyIsDeclared()
            && $this->browserExecutableExists();
    }

    public function nodeBinaryCanRun(): bool
    {
        try {
            $process = new Process([$this->nodeBinary(), '--version']);
            $process->setTimeout(5);
            $process->run();

            return $process->isSuccessful()
                && preg_match('/^v?\d+\.\d+\.\d+/', trim($process->getOutput())) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    public function generatorScriptExists(): bool
    {
        return is_file($this->generatorScriptPath());
    }

    public function playwrightDependencyIsDeclared(): bool
    {
        try {
            // capell-security-scan: local-stream reads this package's own package.json
            $packageJson = json_decode((string) file_get_contents($this->packagePath('package.json')), true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($packageJson)) {
                return false;
            }

            $dependencies = $packageJson['dependencies'] ?? [];
            $developmentDependencies = $packageJson['devDependencies'] ?? [];

            return (is_array($dependencies) && array_key_exists('playwright', $dependencies))
                || (is_array($developmentDependencies) && array_key_exists('playwright', $developmentDependencies));
        } catch (Throwable) {
            return false;
        }
    }

    public function browserExecutableExists(): bool
    {
        try {
            $process = new Process(
                [$this->nodeBinary(), '-e', "process.stdout.write(require('playwright').chromium.executablePath())"],
                $this->packagePath(''),
                $this->playwrightEnvironment(),
            );
            $process->setTimeout(5);
            $process->run();

            if (! $process->isSuccessful()) {
                return false;
            }

            $executable = trim($process->getOutput());

            return $executable !== '' && is_file($executable) && is_executable($executable);
        } catch (Throwable) {
            return false;
        }
    }

    public function storagePathIsWritable(string $directory): bool
    {
        try {
            $disk = $this->storageDisk();
            $probePath = trim($directory, '/') . '/.frontend-optimizer-health-probe-' . bin2hex(random_bytes(8));

            $disk->put($probePath, (string) now()->getTimestamp());
            $exists = $disk->exists($probePath);
            $disk->delete($probePath);

            return $exists;
        } catch (Throwable) {
            return false;
        }
    }

    public function generationQueueIsUnsafe(): bool
    {
        return resolve(CriticalCssSettings::class)->generationQueueIsUnsafe();
    }

    /** @param  'manifest_storage'|'critical_css_storage'  $kind */
    private function unprobedStorageCheck(string $kind): DoctorCheckResultData
    {
        return new DoctorCheckResultData(
            label: (string) __('capell-frontend-optimizer::health.' . $kind . '.label'),
            passed: false,
            message: (string) __('capell-frontend-optimizer::health.storage_unverified'),
            remediation: (string) __('capell-frontend-optimizer::health.storage_probe'),
            id: $kind === 'manifest_storage'
                ? 'legacy.frontend.optimizer.manifest.storage'
                : 'legacy.frontend.optimizer.critical.css.storage',
            severity: DoctorCheckSeverity::Warning,
            evidence: ['state' => 'unverified'],
        );
    }

    private function storageDisk(): Filesystem
    {
        return Storage::disk('local');
    }

    private function manifestDirectory(): string
    {
        $directory = config('capell-frontend-optimizer.paths.manifests', 'capell/frontend-optimizer/manifests');

        return is_string($directory) && $directory !== ''
            ? trim($directory, '/')
            : 'capell/frontend-optimizer/manifests';
    }

    private function criticalCssDirectory(): string
    {
        $directory = config('capell-frontend-optimizer.paths.critical_css', 'capell/frontend-optimizer/critical-css');

        return is_string($directory) && $directory !== ''
            ? trim($directory, '/')
            : 'capell/frontend-optimizer/critical-css';
    }

    private function nodeBinary(): string
    {
        $nodeBinary = config('capell-frontend-optimizer.playwright.node_binary', 'node');

        return is_string($nodeBinary) && $nodeBinary !== '' ? $nodeBinary : 'node';
    }

    private function generatorScriptPath(): string
    {
        $script = config('capell-frontend-optimizer.playwright.script');

        return is_string($script) && $script !== ''
            ? $script
            : $this->packagePath('resources/js/generate-critical-css.mjs');
    }

    private function packagePath(string $path): string
    {
        return dirname(__DIR__, 2) . '/' . ltrim($path, '/');
    }

    /** @return array<string, string>|null */
    private function playwrightEnvironment(): ?array
    {
        $browsersPath = config('capell-frontend-optimizer.playwright.browsers_path');

        return is_string($browsersPath) && $browsersPath !== ''
            ? ['PLAYWRIGHT_BROWSERS_PATH' => $browsersPath]
            : null;
    }
}
