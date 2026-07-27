<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\PruneRenderProfilesResultData;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CanonicalPageUrlMatcher;
use Capell\FrontendOptimizer\Support\CriticalCssArtifactValidator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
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
        private readonly CanonicalPageUrlMatcher $canonicalPageUrlMatcher,
        private readonly FilesystemFactory $filesystems,
        private readonly CriticalCssArtifactValidator $artifactValidator,
    ) {}

    public function handle(int $retentionDays = 30, ?int $limit = null, bool $dryRun = false): PruneRenderProfilesResultData
    {
        $retentionDays = max(1, $retentionDays);
        $limit = $limit === null ? null : max(1, $limit);
        $cutoff = CarbonImmutable::now()->subDays($retentionDays);
        $nonCanonicalProfiles = $this->nonCanonicalPageUrlProfiles();
        $profiles = $limit === null ? $nonCanonicalProfiles : $nonCanonicalProfiles->take($limit);
        $remainingLimit = $limit === null ? null : max(0, $limit - $profiles->count());

        if ($remainingLimit === null || $remainingLimit > 0) {
            $staleProfiles = $this->profilesOlderThan($cutoff, $remainingLimit, $this->failedCutoff())
                ->when(
                    $nonCanonicalProfiles->isNotEmpty(),
                    static fn (Builder $query): Builder => $query->whereNotIn(
                        'id',
                        $nonCanonicalProfiles
                            ->map(static fn (FrontendRenderProfile $profile): int => $profile->id)
                            ->all(),
                    ),
                )
                ->get();
            $profiles = $profiles->concat($staleProfiles);
        }

        $matchedProfiles = $profiles->count();
        $matchedNonCanonicalProfiles = $profiles
            ->filter(fn (FrontendRenderProfile $profile): bool => $this->isNonCanonicalPageUrlProfile($profile))
            ->count();
        $deletedProfiles = 0;
        $deletedNonCanonicalProfiles = 0;
        $deletedFiles = 0;
        $candidateArtifactIds = [];

        if (! $dryRun) {
            foreach ($profiles as $profile) {
                if (! $profile instanceof FrontendRenderProfile) {
                    continue;
                }

                $isNonCanonical = $this->isNonCanonicalPageUrlProfile($profile);

                if ($profile->critical_css_artifact_id !== null) {
                    $candidateArtifactIds[] = $profile->critical_css_artifact_id;
                }

                $deletedFiles += $this->deleteProfileFiles($profile);
                $profile->delete();
                $deletedProfiles++;

                if ($isNonCanonical) {
                    $deletedNonCanonicalProfiles++;
                }
            }

            foreach ($this->orphanedArtifacts($candidateArtifactIds)->get() as $artifact) {
                if ($artifact instanceof FrontendCriticalCssArtifact) {
                    $deletedFiles += $this->deleteArtifact($artifact);
                }
            }

            foreach ($this->orphanedArtifactsOlderThan($cutoff)->get() as $artifact) {
                if ($artifact instanceof FrontendCriticalCssArtifact) {
                    $deletedFiles += $this->deleteArtifact($artifact);
                }
            }
        }

        return new PruneRenderProfilesResultData(
            retentionDays: $retentionDays,
            cutoff: $cutoff,
            matchedProfiles: $matchedProfiles,
            matchedNonCanonicalProfiles: $matchedNonCanonicalProfiles,
            deletedProfiles: $deletedProfiles,
            deletedNonCanonicalProfiles: $deletedNonCanonicalProfiles,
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

    /** @return Collection<int, FrontendRenderProfile> */
    private function nonCanonicalPageUrlProfiles(): Collection
    {
        return FrontendRenderProfile::query()
            ->where('scope', OptimizationScope::PageUrl->value)
            ->orderBy('id')
            ->get()
            ->filter(fn (FrontendRenderProfile $profile): bool => $this->isNonCanonicalPageUrlProfile($profile))
            ->values();
    }

    private function isNonCanonicalPageUrlProfile(FrontendRenderProfile $profile): bool
    {
        if ($profile->scope !== OptimizationScope::PageUrl->value) {
            return false;
        }

        $pageId = data_get($profile->signature, 'context.page.id');
        $pageType = data_get($profile->signature, 'context.page.type');
        $url = data_get($profile->signature, 'context.url');

        if ((! is_int($pageId) && ! is_string($pageId))
            || ! is_string($pageType)
            || $pageType === ''
            || ! is_string($url)
            || $url === '') {
            return false;
        }

        return $this->canonicalPageUrlMatcher->resolveIdentityMatch($pageId, $pageType, $url) === false;
    }

    /**
     * @param  list<int>  $artifactIds
     * @return Builder<FrontendCriticalCssArtifact>
     */
    private function orphanedArtifacts(array $artifactIds): Builder
    {
        return FrontendCriticalCssArtifact::query()
            ->whereKey(array_values(array_unique($artifactIds)))
            ->whereDoesntHave('renderProfiles')
            ->orderBy('id');
    }

    /** @return Builder<FrontendCriticalCssArtifact> */
    private function orphanedArtifactsOlderThan(CarbonImmutable $cutoff): Builder
    {
        return FrontendCriticalCssArtifact::query()
            ->whereDoesntHave('renderProfiles')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id');
    }

    private function deleteArtifact(FrontendCriticalCssArtifact $artifact): int
    {
        $paths = [];

        if (is_string($artifact->critical_css_path) && $artifact->critical_css_path !== '') {
            $paths[] = $artifact->critical_css_path;
            $paths[] = $this->artifactValidator->manifestPath($artifact->critical_css_path);
        }

        $deletedFiles = 0;

        foreach ($paths as $path) {
            if ($this->filesystems->disk('local')->exists($path)) {
                $this->filesystems->disk('local')->delete($path);
                $deletedFiles++;
            }
        }

        $artifact->delete();

        return $deletedFiles;
    }

    private function manifestPath(FrontendRenderProfile $profile): ?string
    {
        $path = $profile->manifest['path'] ?? null;

        return is_string($path) ? $path : null;
    }
}
