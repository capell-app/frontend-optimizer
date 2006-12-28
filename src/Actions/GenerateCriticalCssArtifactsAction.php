<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\GenerateCriticalCssArtifactsResultData;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static GenerateCriticalCssArtifactsResultData run(Collection<int, FrontendCriticalCssArtifact> $artifacts, bool $verifyOnly = false, bool $force = false) */
final class GenerateCriticalCssArtifactsAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly CriticalCssFailureRedactor $failureRedactor,
    ) {}

    /**
     * @param  Collection<int, FrontendCriticalCssArtifact>  $artifacts
     */
    public function handle(Collection $artifacts, bool $verifyOnly = false, bool $force = false): GenerateCriticalCssArtifactsResultData
    {
        $generated = 0;
        $verified = 0;
        $skipped = 0;
        $failures = [];

        foreach ($artifacts as $artifact) {
            $validationFailure = $this->validationFailure($artifact);

            if ($validationFailure === null && ! $force) {
                $verified++;
                $skipped += $verifyOnly ? 0 : 1;

                continue;
            }

            if ($verifyOnly) {
                $failures[] = $validationFailure ?? $this->failure($artifact, 'fresh generation is required for verification');

                continue;
            }

            $profile = $artifact->renderProfiles()->oldest('id')->first();

            if (! $profile instanceof FrontendRenderProfile) {
                $failures[] = $this->failure($artifact, 'has no render profile');

                continue;
            }

            try {
                GenerateCriticalCssAction::run($artifact, $profile, force: $force);
                $generated++;
                $artifact->refresh();

                $validationFailure = $this->validationFailure($artifact);

                if ($validationFailure === null) {
                    $verified++;
                } else {
                    $failures[] = $validationFailure;
                }
            } catch (Throwable $throwable) {
                $message = $this->failureRedactor->redact($throwable->getMessage());
                $failures[] = $this->failure($artifact, $message !== '' ? $message : 'generation failed');
            }
        }

        return new GenerateCriticalCssArtifactsResultData(
            selectedArtifacts: $artifacts->count(),
            generatedArtifacts: $generated,
            verifiedArtifacts: $verified,
            skippedArtifacts: $skipped,
            failures: $failures,
        );
    }

    private function validationFailure(FrontendCriticalCssArtifact $artifact): ?string
    {
        $state = ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        );

        if (! $state->state->isDeliverable()) {
            return $this->failure($artifact, sprintf(
                'generated CSS is %s (%s/%d emitted bytes)',
                $state->state->value,
                $state->bytes === null ? 'unknown' : (string) $state->bytes,
                $state->maxBytes,
            ));
        }

        return null;
    }

    private function failure(FrontendCriticalCssArtifact $artifact, string $message): string
    {
        return sprintf('Artifact [%s] %s.', $artifact->hash, rtrim($message, '.'));
    }
}
