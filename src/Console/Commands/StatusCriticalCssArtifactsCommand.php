<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Console\Commands;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\DoctorReportData;
use Capell\FrontendOptimizer\Actions\RequestAwaitingFirstRenderUrlsAction;
use Capell\FrontendOptimizer\Actions\RequeueCriticalCssArtifactsAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssUrlStatusesAction;
use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Illuminate\Console\Command;

final class StatusCriticalCssArtifactsCommand extends Command
{
    protected $signature = 'capell:frontend-optimizer:status
        {--json : Output a machine-readable health report}
        {--probe-storage : Write and remove temporary files to verify storage writability}
        {--repair : Re-enqueue due missing, stale, or oversize artifacts before reporting}';

    protected $description = 'Report per-URL critical CSS health and optionally re-enqueue recoverable artifacts.';

    public function handle(): int
    {
        $probeStorage = (bool) $this->option('probe-storage');
        $checks = FrontendOptimizerHealthCheck::runDiagnostics(probeStorage: $probeStorage);
        $artifactStorageReady = $checks
            ->first(static fn (DoctorCheckResultData $check): bool => $check->id === 'frontend-optimizer.artifact-storage')
            ?->passed === true;
        // While a deployment pauses generation, requeueing or rendering URLs only adds load the
        // deploy is waiting on and records requests that would later read as overdue.
        $requeued = (bool) $this->option('repair') && $artifactStorageReady
            && ! resolve(CriticalCssGenerationPause::class)->isPaused()
            ? RequeueCriticalCssArtifactsAction::run() + RequestAwaitingFirstRenderUrlsAction::run(
                ResolveCriticalCssUrlStatusesAction::make()->awaitingFirstRender(),
            )
            : 0;

        if ($requeued > 0) {
            $checks = FrontendOptimizerHealthCheck::runDiagnostics(probeStorage: $probeStorage);
        }

        $pendingStates = ['unverified'];
        $failed = $checks->contains(static fn (DoctorCheckResultData $check): bool => ! $check->passed && ! in_array($check->evidence['state'] ?? null, $pendingStates, true));
        $unverified = $checks->contains(static fn (DoctorCheckResultData $check): bool => in_array($check->evidence['state'] ?? null, $pendingStates, true));
        $report = new DoctorReportData(
            status: $failed ? 'failed' : ($unverified ? 'unverified' : 'passed'),
            checks: $checks->values(),
        );

        if ((bool) $this->option('json')) {
            $json = json_encode([
                ...$report->toArray(),
                'requeued' => $requeued,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

            foreach (explode(PHP_EOL, $json) as $line) {
                $this->line($line);
            }

            return $report->passed() ? self::SUCCESS : self::FAILURE;
        }

        if ((bool) $this->option('repair')) {
            $this->components->info((string) __('capell-frontend-optimizer::commands.status.requeued', [
                'count' => $requeued,
            ]));
        }

        $this->table(
            [
                (string) __('capell-frontend-optimizer::commands.status.column_check'),
                (string) __('capell-frontend-optimizer::commands.status.column_state'),
                (string) __('capell-frontend-optimizer::commands.status.column_result'),
            ],
            $checks->map(static fn (DoctorCheckResultData $check): array => [
                $check->label,
                (string) match (true) {
                    ($check->evidence['state'] ?? null) === 'unverified' => __('capell-frontend-optimizer::health.state_unverified'),
                    in_array($check->evidence['state'] ?? null, ['awaiting_first_render', 'awaiting_first_render_overdue'], true) => __('capell-frontend-optimizer::health.state_awaiting'),
                    ($check->evidence['state'] ?? null) === 'generation_paused' => __('capell-frontend-optimizer::health.state_paused'),
                    ($check->evidence['state'] ?? null) === 'generation_pending' => __('capell-frontend-optimizer::health.state_generating'),
                    $check->passed => __('capell-frontend-optimizer::commands.status.state_ok'),
                    default => __('capell-frontend-optimizer::commands.status.state_failed'),
                },
                $check->message,
            ])->all(),
        );

        return $report->passed() ? self::SUCCESS : self::FAILURE;
    }
}
