<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\PruneRenderProfilesResultData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssArtifactValidator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static PruneRenderProfilesResultData run(int $retentionDays = 30, ?int $limit = null, bool $dryRun = false)
 */
final class PruneRenderProfilesAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly FilesystemFactory $filesystems,
        private readonly CriticalCssArtifactValidator $artifactValidator,
    ) {}

    public function handle(int $retentionDays = 30, ?int $limit = null, bool $dryRun = false): PruneRenderProfilesResultData
    {
        $retentionDays = max(1, $retentionDays);
        $limit = $limit === null ? null : max(1, $limit);
        $cutoff = CarbonImmutable::now()->subDays($retentionDays);
        $profiles = $this->profilesOlderThan($cutoff, $limit, $this->failedCutoff())->get();
        $matchedProfiles = $profiles->count();
        $deletedProfiles = 0;
        $deletedFiles = 0;

        if (! $dryRun) {
            foreach ($profiles as $profile) {
                if (! $profile instanceof FrontendRenderProfile) {
                    continue;
                }

                $deletedFiles += $this->deleteProfileFiles($profile);
                $profile->delete();
                $deletedProfiles++;
            }

            foreach ($this->orphanedArtifactsOlderThan($cutoff)->get() as $artifact) {
                if (! $artifact instanceof FrontendCriticalCssArtifact) {
                    continue;
                }

                if (is_string($artifact->critical_css_path)
                    && $artifact->critical_css_path !== ''
                    && $this->filesystems->disk('local')->exists($artifact->critical_css_path)) {
                    $this->filesystems->disk('local')->delete($artifact->critical_css_path);
                    $deletedFiles++;
                }

                if (is_string($artifact->critical_css_path)) {
                    $captureManifestPath = $this->artifactValidator->manifestPath($artifact->critical_css_path);

                    if ($this->filesystems->disk('local')->exists($captureManifestPath)) {
                        $this->filesystems->disk('local')->delete($captureManifestPath);
                        $deletedFiles++;
                    }
                }

                $artifact->delete();
            }
        }

        return new PruneRenderProfilesResultData(
            retentionDays: $retentionDays,
            cutoff: $cutoff,
            matchedProfiles: $matchedProfiles,
            deletedProfiles: $deletedProfiles,
            deletedFiles: $deletedFiles,
            dryRun: $dryRun,
        );
    }

    private function failedCutoff(): CarbonImmutable
    {
        $hours = config('capell-frontend-optimizer.pruning.failed_retention_hours', 24);

        return CarbonImmutable::now()->subHours(max(1, is_int($hours) ? $hours : 24));
    }

    /**
     * @return Builder<FrontendRenderProfile>
     */
    private function profilesOlderThan(CarbonImmutable $cutoff, ?int $limit, CarbonImmutable $failedCutoff): Builder
    {
        $query = FrontendRenderProfile::query()
            ->where(static function (Builder $query) use ($cutoff, $failedCutoff): void {
                $query->where('updated_at', '<', $cutoff)
                    // Failed profiles are debris — typically a target that can
                    // never be captured — so they clear on a much shorter
                    // horizon than healthy ones rather than lingering for the
                    // full retention window.
                    ->orWhere(static function (Builder $query) use ($failedCutoff): void {
                        $query->where('status', OptimizationStatus::Failed->value)
                            ->where('updated_at', '<', $failedCutoff);
                    });
            })
            ->orderBy('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query;
    }

    private function deleteProfileFiles(FrontendRenderProfile $profile): int
    {
        $paths = array_filter([
            $this->manifestPath($profile),
            $profile->critical_css_artifact_id === null ? $profile->critical_css_path : null,
        ], static fn (?string $path): bool => is_string($path) && $path !== '');

        $deletedFiles = 0;

        foreach (array_unique($paths) as $path) {
            if ($this->filesystems->disk('local')->exists($path)) {
                $this->filesystems->disk('local')->delete($path);
                $deletedFiles++;
            }
        }

        return $deletedFiles;
    }

    /** @return Builder<FrontendCriticalCssArtifact> */
    private function orphanedArtifactsOlderThan(CarbonImmutable $cutoff): Builder
    {
        return FrontendCriticalCssArtifact::query()
            ->whereDoesntHave('renderProfiles')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id');
    }

    private function manifestPath(FrontendRenderProfile $profile): ?string
    {
        $path = $profile->manifest['path'] ?? null;

        return is_string($path) ? $path : null;
    }
}
