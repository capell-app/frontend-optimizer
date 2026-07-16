<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\FrontendResourceHintData;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Builder;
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

    public function __construct(
        private readonly Factory $filesystems,
        private readonly CriticalCssSettings $criticalCssSettings,
    ) {}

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
        ])->save();
        $profile->setRelation('criticalCssArtifact', $artifact);

        if ($this->shouldDispatchGeneration($profile, $artifact) && $this->claimGeneration($artifact)) {
            $manifestPath = StoreRenderProfileManifestAction::run($profileData);
            $profile->forceFill([
                'manifest' => ['path' => $manifestPath],
                'status' => OptimizationStatus::Queued->value,
            ])->save();

            try {
                dispatch(new GenerateCriticalCssJob($artifact->id, $profile->id));
            } catch (Throwable $throwable) {
                $this->releaseFailedClaim($artifact);

                throw $throwable;
            }
        }

        return $profile;
    }

    private function shouldDispatchGeneration(
        FrontendRenderProfile $profile,
        FrontendCriticalCssArtifact $artifact,
    ): bool {
        if (! $this->criticalCssSettings->automaticGenerationEnabled()) {
            return false;
        }

        if ($this->criticalCssSettings->profileDisablesCriticalCss($profile->signature)) {
            return false;
        }

        if (config('queue.default') === 'sync') {
            return false;
        }

        if (in_array($artifact->status, [OptimizationStatus::Queued->value, OptimizationStatus::Running->value], true)) {
            return $artifact->updated_at?->lt($this->claimCutoff()) === true;
        }

        if (! is_string($artifact->critical_css_path) || $artifact->critical_css_path === '') {
            return true;
        }

        if (! $this->filesystems->disk('local')->exists($artifact->critical_css_path)) {
            return true;
        }

        return $artifact->status === OptimizationStatus::Failed->value;
    }

    private function claimGeneration(FrontendCriticalCssArtifact $artifact): bool
    {
        $claimed = FrontendCriticalCssArtifact::query()
            ->whereKey($artifact->getKey())
            ->where(function (Builder $query): void {
                $query->whereNotIn('status', [
                    OptimizationStatus::Queued->value,
                    OptimizationStatus::Running->value,
                ])->orWhere('updated_at', '<', $this->claimCutoff());
            })
            ->update([
                'status' => OptimizationStatus::Queued->value,
                'updated_at' => now(),
            ]) === 1;

        if ($claimed) {
            $artifact->forceFill(['status' => OptimizationStatus::Queued->value]);
            $artifact->renderProfiles()->update(['status' => OptimizationStatus::Queued->value]);
        }

        return $claimed;
    }

    private function releaseFailedClaim(FrontendCriticalCssArtifact $artifact): void
    {
        $artifact->forceFill(['status' => OptimizationStatus::Failed->value])->save();
        $artifact->renderProfiles()->update(['status' => OptimizationStatus::Failed->value]);
    }

    private function claimCutoff(): DateTimeInterface
    {
        $configuredTimeout = config('capell-frontend-optimizer.generation_claim_timeout_seconds', 900);
        $timeout = max(1, is_int($configuredTimeout) ? $configuredTimeout : 900);

        return now()->subSeconds($timeout);
    }
}
