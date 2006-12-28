<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\FrontendResourceHintData;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssReleaseFence;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static FrontendRenderProfile run(OptimizationScope $scope, array<string, mixed> $context, array<int, FrontendAssetSet> $assetSets, string $url, array<int, FrontendResourceHintData> $resourceHints = [], ?string $label = null, array<int, string> $criticalCssUrls = [])
 */
class PrepareRenderProfileAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, FrontendAssetSet>  $assetSets
     * @param  array<int, FrontendResourceHintData>  $resourceHints
     * @param  array<int, string>  $criticalCssUrls
     */
    public function handle(
        OptimizationScope $scope,
        array $context,
        array $assetSets,
        string $url,
        array $resourceHints = [],
        ?string $label = null,
        array $criticalCssUrls = [],
    ): FrontendRenderProfile {
        $profileData = ResolveRenderProfileAction::run(
            scope: $scope,
            context: $context,
            assetSets: $assetSets,
            resourceHints: $resourceHints,
            label: $label,
        );

        $profile = PersistRenderProfileAction::run($profileData);
        $artifactData = ResolveCriticalCssArtifactAction::run(
            scope: $scope,
            context: $context,
            assetSets: $assetSets,
            urls: $criticalCssUrls !== [] ? $criticalCssUrls : [$url],
            label: $label,
        );
        $artifact = PersistCriticalCssArtifactAction::run($artifactData);

        $profile->forceFill([
            'critical_css_artifact_id' => $artifact->getKey(),
            'critical_css_path' => $artifact->critical_css_path,
            'generated_at' => $artifact->generated_at,
            'status' => $artifact->status,
        ]);

        if ($profile->isDirty()) {
            $profile->save();
        }

        $profile->setRelation('criticalCssArtifact', $artifact);

        if ($artifact->status === OptimizationStatus::Generated->value) {
            ForgetSupersededCriticalCssFailedJobsAction::run($artifact);
        }

        if (ClaimCriticalCssGenerationAction::run($artifact, $profile)) {
            $manifestPath = StoreRenderProfileManifestAction::run($profileData);
            $profile->forceFill([
                'manifest' => ['path' => $manifestPath],
                'status' => OptimizationStatus::Queued->value,
            ])->save();

            try {
                dispatch(new GenerateCriticalCssJob(
                    criticalCssArtifactId: $artifact->id,
                    renderProfileId: $profile->id,
                    releaseIdentity: resolve(CriticalCssReleaseFence::class)->workerReleaseIdentity(),
                    renderProfileHash: $profile->hash,
                    criticalCssArtifactHash: $artifact->hash,
                ));
            } catch (Throwable $throwable) {
                RecordCriticalCssGenerationFailureAction::run($artifact);

                throw $throwable;
            }
        }

        return $profile;
    }
}
