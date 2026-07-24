<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Jobs;

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\RecordCriticalCssGenerationFailureAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Capell\FrontendOptimizer\Exceptions\UnreachableCriticalCssTargetException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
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
        )->state === CriticalCssArtifactState::Exists) {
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
        ]);
    }
}
