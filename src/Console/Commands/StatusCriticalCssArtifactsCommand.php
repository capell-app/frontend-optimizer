<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Console\Commands;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\DoctorReportData;
use Capell\FrontendOptimizer\Actions\RequeueCriticalCssArtifactsAction;
use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;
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
        $requeued = (bool) $this->option('repair') && $artifactStorageReady
            ? RequeueCriticalCssArtifactsAction::run()
            : 0;

        if ($requeued > 0) {
            $checks = FrontendOptimizerHealthCheck::runDiagnostics(probeStorage: $probeStorage);
        }

        $failed = $checks->contains(static fn (DoctorCheckResultData $check): bool => ! $check->passed && ($check->evidence['state'] ?? null) !== 'unverified');
        $unverified = $checks->contains(static fn (DoctorCheckResultData $check): bool => ($check->evidence['state'] ?? null) === 'unverified');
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
                    $check->passed => __('capell-frontend-optimizer::commands.status.state_ok'),
                    default => __('capell-frontend-optimizer::commands.status.state_failed'),
                },
                $check->message,
            ])->all(),
        );

        return $report->passed() ? self::SUCCESS : self::FAILURE;
    }
}
