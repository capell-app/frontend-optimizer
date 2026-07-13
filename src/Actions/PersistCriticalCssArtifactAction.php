<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssArtifactData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Lorisleiva\Actions\Concerns\AsAction;

/** @method static FrontendCriticalCssArtifact run(CriticalCssArtifactData $artifactData) */
final class PersistCriticalCssArtifactAction
{
    use AsAction;

    public function handle(CriticalCssArtifactData $artifactData): FrontendCriticalCssArtifact
    {
        return FrontendCriticalCssArtifact::query()->firstOrCreate(
            ['hash' => $artifactData->hash],
            [
                'label' => $artifactData->label,
                'scope' => $artifactData->scope->value,
                'signature' => $artifactData->signature,
                'status' => OptimizationStatus::Pending->value,
            ],
        );
    }
}
