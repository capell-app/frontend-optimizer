<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static bool run(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile) */
final class ClaimCriticalCssGenerationAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CriticalCssSettings $criticalCssSettings) {}

    public function handle(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile): bool
    {
        if (! $this->criticalCssSettings->automaticGenerationEnabled()
            || $this->criticalCssSettings->profileDisablesCriticalCss($profile->signature)
            || $this->criticalCssSettings->generationQueueIsUnsafe()
            || resolve(CriticalCssGenerationPause::class)->isPaused()) {
            return false;
        }

        $state = ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        );

        if ($state->state->isDeliverable()
            || $artifact->generation_attempts >= $this->criticalCssSettings->generationRetryMaxAttempts()
            || $artifact->next_generation_attempt_at?->isFuture() === true) {
            return false;
        }

        $claimed = FrontendCriticalCssArtifact::query()
            ->whereKey($artifact->getKey())
            ->where('generation_attempts', '<', $this->criticalCssSettings->generationRetryMaxAttempts())
            ->where(function (Builder $query): void {
                $query->whereNull('next_generation_attempt_at')
                    ->orWhere('next_generation_attempt_at', '<=', now());
            })
            ->where(function (Builder $query): void {
                $query->whereNotIn('status', [
                    OptimizationStatus::Queued->value,
                    OptimizationStatus::Running->value,
                ])->orWhere('updated_at', '<', $this->claimCutoff());
            })
            ->update([
                'generation_attempts' => DB::raw('generation_attempts + 1'),
                'last_generation_attempt_at' => now(),
                'next_generation_attempt_at' => null,
                'status' => OptimizationStatus::Queued->value,
                'updated_at' => now(),
            ]) === 1;

        if (! $claimed) {
            return false;
        }

        // The row can be pruned between the claim and the reload (for example
        // while a rollback restores an older bundle); a vanished artifact has
        // nothing left to queue and must not abort the caller.
        try {
            $artifact->refresh();
        } catch (ModelNotFoundException) {
            return false;
        }

        $artifact->renderProfiles()->update(['status' => OptimizationStatus::Queued->value]);

        return true;
    }

    private function claimCutoff(): DateTimeInterface
    {
        $configuredTimeout = config('capell-frontend-optimizer.generation_claim_timeout_seconds', 900);
        $timeout = max(1, is_int($configuredTimeout) ? $configuredTimeout : 900);

        return now()->subSeconds($timeout);
    }
}
