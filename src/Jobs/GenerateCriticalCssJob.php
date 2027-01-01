<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Jobs;

use Capell\FrontendOptimizer\Actions\DeferCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\ReclassifySupersededCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Actions\RecordCriticalCssGenerationFailureAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Exceptions\CriticalCssGeneratorBusyException;
use Capell\FrontendOptimizer\Exceptions\UnreachableCriticalCssTargetException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Capell\FrontendOptimizer\Support\CriticalCssReleaseFence;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class GenerateCriticalCssJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    /** Captures although the styles are valid, because what they show was edited. */
    public bool $recapture = false;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public int $criticalCssArtifactId,
        public int $renderProfileId,
        /** @var string|null Release identity captured when this job was queued. */
        public ?string $releaseIdentity = null,
        /** @var string|null Render-profile hash captured when this job was queued. */
        public ?string $renderProfileHash = null,
        /** @var string|null CSS asset-plan hash captured when this job was queued. */
        public ?string $criticalCssArtifactHash = null,
    ) {
        $queue = config('capell-frontend-optimizer.queue', 'default');
        $this->onQueue(is_string($queue) && $queue !== '' ? $queue : 'default');
    }

    public function handle(GenerateCriticalCssAction $action, ?CriticalCssReleaseFence $releaseFence = null): void
    {
        $releaseFence ??= resolve(CriticalCssReleaseFence::class);
        $profile = FrontendRenderProfile::query()->find($this->renderProfileId);
        $artifact = FrontendCriticalCssArtifact::query()->find($this->criticalCssArtifactId);

        if (! $profile instanceof FrontendRenderProfile || ! $artifact instanceof FrontendCriticalCssArtifact) {
            Log::notice('Skipped critical CSS generation for a missing queued generation plan.', [
                'critical_css_artifact_id' => $this->criticalCssArtifactId,
                'render_profile_id' => $this->renderProfileId,
            ]);

            return;
        }

        $fenceReason = $releaseFence->incompatibility($this, $artifact, $profile);

        if ($fenceReason !== null) {
            ReclassifySupersededCriticalCssGenerationAction::run($artifact, $profile);
            Log::notice('Reclassified superseded critical CSS generation.', [
                'critical_css_artifact_id' => $this->criticalCssArtifactId,
                'render_profile_id' => $this->renderProfileId,
                'queued_release_identity' => $this->releaseIdentity,
                'live_release_identity' => $releaseFence->liveReleaseIdentity(),
                'worker_release_identity' => $releaseFence->workerReleaseIdentity(),
                'reason' => $fenceReason,
            ]);

            return;
        }

        if (! $this->recapture && ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        )->state->isDeliverable()) {
            return;
        }

        if (resolve(CriticalCssGenerationPause::class)->isPaused()) {
            DeferCriticalCssGenerationAction::run($this, $artifact);

            return;
        }

        try {
            $action->handle($artifact, $profile, force: $this->recapture, waitForGenerator: false);
        } catch (CriticalCssGeneratorBusyException) {
            // Another browser (a warm, a canary or another worker) is capturing. Running beside
            // it slows both navigations past their timeout on a small host, so wait without
            // spending an attempt; the artifact has not been touched.
            DeferCriticalCssGenerationAction::run($this, $artifact);
        } catch (UnreachableCriticalCssTargetException|InvalidArgumentException $exception) {
            // The target 404s, redirects away, or is not an enabled site domain.
            // Retrying can never change that, and bot-probed URLs would otherwise
            // accumulate as permanently-failing work that starves real routes.
            // The action has already marked the artifact as failed.
            RecordCriticalCssGenerationFailureAction::run($artifact, terminal: true);
            Log::warning('Abandoned critical CSS generation for an unreachable target.', [
                'critical_css_artifact_id' => $this->criticalCssArtifactId,
                'reason' => $exception->getMessage(),
            ]);
        } catch (Throwable $throwable) {
            // Fail here on the last attempt we are willing to make so
            // failed_jobs.exception retains the actual error.
            if ($this->job !== null && $this->retriesAreExhausted()) {
                Log::error('Critical CSS generation failed on its final attempt.', [
                    'critical_css_artifact_id' => $this->criticalCssArtifactId,
                    'render_profile_id' => $this->renderProfileId,
                    'attempts' => $this->job->attempts(),
                    'reason' => resolve(CriticalCssFailureRedactor::class)->redact($throwable->getMessage()),
                ]);

                $this->fail($throwable);

                return;
            }

            throw $throwable;
        }
    }

    /**
     * @return array<int, WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping('capell-frontend-optimizer:critical-css:' . $this->criticalCssArtifactId)
                ->expireAfter(900),
        ];
    }

    public function failed(?Throwable $throwable): void
    {
        Log::error('Critical CSS generation job exhausted its queue retry window.', [
            'critical_css_artifact_id' => $this->criticalCssArtifactId,
            'render_profile_id' => $this->renderProfileId,
            'exception_class' => $throwable instanceof Throwable ? $throwable::class : null,
            'exception_message' => $throwable instanceof Throwable
                ? resolve(CriticalCssFailureRedactor::class)->redact($throwable->getMessage())
                : null,
        ]);
    }

    /** Whether the attempt that just failed was the last one worth making. */
    private function retriesAreExhausted(): bool
    {
        return ($this->job?->attempts() ?? 0) >= $this->tries;
    }
}
