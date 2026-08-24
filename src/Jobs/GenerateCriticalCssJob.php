<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Jobs;

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\RecordCriticalCssGenerationFailureAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Exceptions\UnreachableCriticalCssTargetException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;
use Carbon\CarbonImmutable;
use DateTimeInterface;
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

    /** @var list<int> */
    public array $backoff = [30, 120];

    public readonly CarbonImmutable $retryDeadline;

    public function __construct(
        public int $criticalCssArtifactId,
        public int $renderProfileId,
    ) {
        $queue = config('capell-frontend-optimizer.queue', 'default');
        $this->onQueue(is_string($queue) && $queue !== '' ? $queue : 'default');
        $this->retryDeadline = CarbonImmutable::now()->addMinutes(30);
    }

    public function retryUntil(): DateTimeInterface
    {
        return $this->retryDeadline;
    }

    public function handle(GenerateCriticalCssAction $action): void
    {
        $profile = FrontendRenderProfile::query()->findOrFail($this->renderProfileId);
        $artifact = FrontendCriticalCssArtifact::query()->findOrFail($this->criticalCssArtifactId);

        if (ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        )->state->isDeliverable()) {
            return;
        }

        try {
            $action->handle($artifact, $profile);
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
            // Because this job declares retryUntil(), the worker can defer the
            // final failure until a later pickup and replace the real exception
            // with a retry-ceiling wrapper. Fail here on the last attempt we are
            // willing to make so failed_jobs.exception retains the actual error.
            if ($this->job !== null && $this->retriesAreExhausted()) {
                Log::error('Critical CSS generation failed on its final attempt.', [
                    'critical_css_artifact_id' => $this->criticalCssArtifactId,
                    'render_profile_id' => $this->renderProfileId,
                    'attempts' => $this->job->attempts(),
                    'reason' => app(CriticalCssFailureRedactor::class)->redact($throwable->getMessage()),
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
            (new WithoutOverlapping('capell-frontend-optimizer:critical-css:' . $this->criticalCssArtifactId))
                ->expireAfter(900),
        ];
    }

    public function failed(?Throwable $throwable): void
    {
        Log::error('Critical CSS generation job exhausted its queue retry window.', [
            'critical_css_artifact_id' => $this->criticalCssArtifactId,
            'render_profile_id' => $this->renderProfileId,
            'exception_class' => $throwable === null ? null : $throwable::class,
            'exception_message' => $throwable === null
                ? null
                : app(CriticalCssFailureRedactor::class)->redact($throwable->getMessage()),
        ]);
    }

    /**
     * Whether the attempt that just failed was the last one worth making.
     *
     * True when $tries is spent, or when the next backoff would land after the
     * retry deadline (at which point the worker would fail the job with a
     * retry-ceiling wrapper rather than the real error).
     */
    private function retriesAreExhausted(): bool
    {
        $attempts = $this->job?->attempts() ?? 0;

        if ($attempts >= $this->tries) {
            return true;
        }

        return CarbonImmutable::now()
            ->addSeconds($this->backoffSecondsAfterAttempt($attempts))
            ->greaterThanOrEqualTo($this->retryDeadline);
    }

    private function backoffSecondsAfterAttempt(int $attempts): int
    {
        if ($this->backoff === []) {
            return 0;
        }

        $index = max(0, min($attempts - 1, count($this->backoff) - 1));

        return $this->backoff[$index];
    }
}
