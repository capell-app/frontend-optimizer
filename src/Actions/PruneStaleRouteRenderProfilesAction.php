<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\FailedCriticalCssGenerationJobData;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssArtifactValidator;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static int run(FrontendRenderProfile $currentProfile) */
final class PruneStaleRouteRenderProfilesAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly FilesystemFactory $filesystems,
        private readonly CriticalCssArtifactValidator $artifactValidator,
    ) {}

    public function handle(FrontendRenderProfile $currentProfile): int
    {
        $selectionIdentity = data_get($currentProfile->signature, 'context.route.selection_identity');

        if (! is_string($selectionIdentity) || $selectionIdentity === '') {
            return 0;
        }

        // This runs on every anonymous render. Match the route in SQL and load
        // only the columns the prune uses: after a deploy every route gets a new
        // profile, and hydrating the whole table per request exhausted memory.
        $staleProfiles = FrontendRenderProfile::query()
            ->select(['id', 'manifest', 'critical_css_artifact_id'])
            ->whereKeyNot($currentProfile->getKey())
            ->where('last_selected_at', '<=', $currentProfile->last_selected_at)
            ->where('signature->context->route->selection_identity', $selectionIdentity)
            ->get();
        $artifactIds = $staleProfiles
            ->pluck('critical_css_artifact_id')
            ->filter(static fn (mixed $artifactId): bool => is_int($artifactId))
            ->values()
            ->all();

        foreach ($staleProfiles as $staleProfile) {
            $this->deleteIfPresent(data_get($staleProfile->manifest, 'path'));
            $staleProfile->delete();
        }

        // This runs on every anonymous render of a route_critical_css-enabled
        // route (RenderRouteOptimizedAssetsAction). Skip the failed_jobs scan
        // entirely when there's nothing to protect — the overwhelming common
        // case — rather than paying an unindexed payload LIKE scan per request.
        $referencedByFailedJobs = $artifactIds === []
            ? []
            : array_values(ResolveFailedCriticalCssGenerationJobsAction::run()
                ->map(static fn (FailedCriticalCssGenerationJobData $failedJob): int => $failedJob->artifactId)
                ->unique()
                ->all());

        FrontendCriticalCssArtifact::query()
            ->whereKey($artifactIds)
            ->whereDoesntHave('renderProfiles')
            ->when(
                $referencedByFailedJobs !== [],
                static fn (Builder $query): Builder => $query->whereNotIn('id', $referencedByFailedJobs),
            )
            ->get()
            ->each(function (FrontendCriticalCssArtifact $artifact): void {
                if (is_string($artifact->critical_css_path) && $artifact->critical_css_path !== '') {
                    $this->deleteIfPresent($artifact->critical_css_path);
                    $this->deleteIfPresent($this->artifactValidator->manifestPath($artifact->critical_css_path));
                }

                $artifact->delete();
            });

        return $staleProfiles->count();
    }

    private function deleteIfPresent(mixed $path): void
    {
        if (is_string($path) && $path !== '' && $this->filesystems->disk('local')->exists($path)) {
            $this->filesystems->disk('local')->delete($path);
        }
    }
}
