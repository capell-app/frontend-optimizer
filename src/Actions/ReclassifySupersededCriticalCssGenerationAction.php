<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static void run(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile) */
final class ReclassifySupersededCriticalCssGenerationAction
{
    use AsFake;
    use AsObject;

    public function handle(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile): void
    {
        FrontendCriticalCssArtifact::query()
            ->whereKey($artifact->getKey())
            ->whereIn('status', [
                OptimizationStatus::Queued->value,
                OptimizationStatus::Running->value,
            ])
            ->update([
                'next_generation_attempt_at' => null,
                'status' => OptimizationStatus::Pending->value,
                'updated_at' => now(),
            ]);

        FrontendRenderProfile::query()
            ->whereKey($profile->getKey())
            ->whereIn('status', [
                OptimizationStatus::Queued->value,
                OptimizationStatus::Running->value,
            ])
            ->update([
                'status' => OptimizationStatus::Pending->value,
                'updated_at' => now(),
            ]);
    }
}
