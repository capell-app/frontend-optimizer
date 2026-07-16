<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssArtifactData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static FrontendCriticalCssArtifact run(CriticalCssArtifactData $artifactData) */
final class PersistCriticalCssArtifactAction
{
    use AsFake;
    use AsObject;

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
