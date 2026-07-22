<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Jobs;

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Exceptions\UnreachableCriticalCssTargetException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class GenerateCriticalCssJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int $criticalCssArtifactId,
        public int $renderProfileId,
    ) {}

    public function handle(GenerateCriticalCssAction $action): void
    {
        $profile = FrontendRenderProfile::query()->findOrFail($this->renderProfileId);
        $artifact = FrontendCriticalCssArtifact::query()->findOrFail($this->criticalCssArtifactId);

        if ($this->hasGeneratedCriticalCss($artifact)) {
            return;
        }

        try {
            GenerateCriticalCssAction::run($artifact, $profile);
        } catch (UnreachableCriticalCssTargetException|InvalidArgumentException $exception) {
            // The target 404s, redirects away, or is not an enabled site domain.
            // Retrying can never change that, and bot-probed URLs would otherwise
            // accumulate as permanently-failing work that starves real routes.
            // The action has already marked the artifact as failed.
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

    private function hasGeneratedCriticalCss(FrontendCriticalCssArtifact $artifact): bool
    {
        if ($artifact->status !== OptimizationStatus::Generated->value) {
            return false;
        }

        if (! is_string($artifact->critical_css_path) || $artifact->critical_css_path === '') {
            return false;
        }

        return Storage::disk('local')->exists($artifact->critical_css_path);
    }
}
