<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssReleaseFence;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static int run() */
final class RequeueCriticalCssArtifactsAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CriticalCssSettings $criticalCssSettings) {}

    public function handle(): int
    {
        $currentGeneratorFingerprint = $this->criticalCssSettings->generatorFingerprint();
        $activeArtifactIds = ResolveCriticalCssUrlStatusesAction::run()
            ->pluck('artifactId')
            ->unique()
            ->values()
            ->all();
        $queued = 0;

        FrontendCriticalCssArtifact::query()
            ->whereKey($activeArtifactIds)
            ->with(['renderProfiles' => static function (Relation $query): void {
                $query->latest('updated_at')->latest('id');
            }])
            ->get()
            ->each(function (FrontendCriticalCssArtifact $artifact) use (&$queued, $currentGeneratorFingerprint): void {
                $profile = $artifact->renderProfiles->first();

                if (! $profile instanceof FrontendRenderProfile) {
                    return;
                }

                $this->resetExhaustedArtifactAfterRuntimeChange($artifact, $currentGeneratorFingerprint);

                if (! ClaimCriticalCssGenerationAction::run($artifact, $profile)) {
                    return;
                }

                try {
                    dispatch(new GenerateCriticalCssJob(
                        criticalCssArtifactId: $artifact->id,
                        renderProfileId: $profile->id,
                        releaseIdentity: resolve(CriticalCssReleaseFence::class)->workerReleaseIdentity(),
                        renderProfileHash: $profile->hash,
                        criticalCssArtifactHash: $artifact->hash,
                    ));
                    $queued++;
                } catch (Throwable $throwable) {
                    RecordCriticalCssGenerationFailureAction::run($artifact);
                    report($throwable);
                }
            });

        return $queued;
    }

    private function resetExhaustedArtifactAfterRuntimeChange(
        FrontendCriticalCssArtifact $artifact,
        ?string $currentFingerprint,
    ): void {
        $maxAttempts = $this->criticalCssSettings->generationRetryMaxAttempts();

        if ($artifact->generation_attempts < $maxAttempts) {
            return;
        }

        $signatureFingerprint = data_get($artifact->signature, 'critical_css.generator_fingerprint');
        $artifactFingerprint = is_string($artifact->recovery_generator_fingerprint)
            ? $artifact->recovery_generator_fingerprint
            : $signatureFingerprint;

        if ($currentFingerprint === null
            || (is_string($artifactFingerprint) && hash_equals($currentFingerprint, $artifactFingerprint))) {
            return;
        }

        $reset = FrontendCriticalCssArtifact::query()
            ->whereKey($artifact->getKey())
            ->where('generation_attempts', $artifact->generation_attempts)
            ->where('status', $artifact->status)
            ->update([
                'generation_attempts' => 0,
                'last_generation_attempt_at' => null,
                'next_generation_attempt_at' => null,
                'recovery_generator_fingerprint' => $currentFingerprint,
                'status' => OptimizationStatus::Pending->value,
                'updated_at' => now(),
            ]) === 1;

        if ($reset) {
            // A pruned artifact has nothing left to reload; skip it rather than abort.
            try {
                $artifact->refresh();
            } catch (ModelNotFoundException) {
                return;
            }
        }
    }
}
