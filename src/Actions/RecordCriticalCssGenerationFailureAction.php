<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static void run(FrontendCriticalCssArtifact $artifact, bool $terminal = false) */
final class RecordCriticalCssGenerationFailureAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CriticalCssSettings $criticalCssSettings) {}

    public function handle(FrontendCriticalCssArtifact $artifact, bool $terminal = false): void
    {
        $attempts = max(1, $artifact->generation_attempts);
        $maxAttempts = $this->criticalCssSettings->generationRetryMaxAttempts();

        $artifact->forceFill([
            'generation_attempts' => $terminal ? $maxAttempts : $attempts,
            'next_generation_attempt_at' => $terminal || $attempts >= $maxAttempts
                ? null
                : now()->addSeconds($this->criticalCssSettings->generationRetryDelaySeconds($attempts)),
            'status' => OptimizationStatus::Failed->value,
        ])->save();
        $artifact->renderProfiles()->update(['status' => OptimizationStatus::Failed->value]);
    }
}
