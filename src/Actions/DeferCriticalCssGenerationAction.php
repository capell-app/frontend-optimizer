<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class DeferCriticalCssGenerationAction
{
    use AsFake;
    use AsObject;

    public function handle(GenerateCriticalCssJob $job, FrontendCriticalCssArtifact $artifact): void
    {
        $delay = 15;
        $deferred = new GenerateCriticalCssJob(
            $job->criticalCssArtifactId,
            $job->renderProfileId,
            $job->releaseIdentity,
            $job->renderProfileHash,
            $job->criticalCssArtifactHash,
        );

        $deferred->recapture = $job->recapture;

        // A queue release increments attempts even when no capture ran. A fresh
        // payload spends no attempt on the pause, but retains earlier failures.
        $deferred->tries = max(1, $job->tries - max(0, $job->attempts() - 1));
        $deferred->onConnection($job->connection ?? $job->job?->getConnectionName())
            ->onQueue($job->queue ?? $job->job?->getQueue())
            ->delay($delay);

        Bus::dispatch($deferred);

        // Keep the existing claim fresh without recording another generation
        // attempt or overwriting a synchronous canary's completed artifact.
        FrontendCriticalCssArtifact::query()
            ->whereKey($artifact->id)
            ->where('status', OptimizationStatus::Queued->value)
            ->update(['updated_at' => now()]);

        Log::info('Deferred critical CSS generation while generation is paused or another generator is running.', [
            'critical_css_artifact_id' => $artifact->id,
            'render_profile_id' => $job->renderProfileId,
            'delay_seconds' => $delay,
        ]);
    }
}
