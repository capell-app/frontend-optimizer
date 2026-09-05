<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A fresh artifact row is only created (see {@see PersistCriticalCssArtifactAction})
 * when its content signature genuinely changed for a target — the same URL
 * can accumulate several sibling artifact rows over time as content changes,
 * and an older sibling that never delivered before content moved on again
 * can be left permanently `failed` with a `failed_jobs` entry of its own.
 *
 * Each of those stale entries fires its own operations alert and can block a
 * deploy's zero-tolerance failed-job check, even though the route itself is
 * no longer stuck — a fresh generation attempt for it is already under way.
 * Observed during an incident night: seven-plus distinct
 * artifact ids for the same one or two routes, each failing independently.
 *
 * This action makes a fresh artifact the authoritative attempt for its
 * URL(s): any older, different artifact covering an overlapping URL that
 * still has a `failed_jobs` entry has that entry forgotten, since the fresh
 * attempt now supersedes it. The stale artifact row itself is left alone —
 * age-based retention ({@see PruneRenderProfilesAction}) reclaims it later,
 * now unblocked because its `failed_jobs` reference is gone.
 *
 * @method static int run(FrontendCriticalCssArtifact $freshArtifact)
 */
final class ForgetSupersededCriticalCssFailedJobsAction
{
    use AsFake;
    use AsObject;

    public function handle(FrontendCriticalCssArtifact $freshArtifact): int
    {
        $freshUrls = $this->urls($freshArtifact);

        if ($freshUrls === []) {
            return 0;
        }

        $failedJobs = ResolveFailedCriticalCssGenerationJobsAction::run()
            ->filter(fn ($failedJob): bool => $failedJob->artifactId !== $freshArtifact->id);

        if ($failedJobs->isEmpty()) {
            return 0;
        }

        $staleArtifactIds = $failedJobs->pluck('artifactId')->unique()->values()->all();
        $staleArtifactUrls = FrontendCriticalCssArtifact::query()
            ->whereKey($staleArtifactIds)
            ->get()
            ->mapWithKeys(fn (FrontendCriticalCssArtifact $artifact): array => [$artifact->id => $this->urls($artifact)]);

        $forgotten = 0;

        foreach ($failedJobs as $failedJob) {
            $staleUrls = $staleArtifactUrls->get($failedJob->artifactId);

            if (! is_array($staleUrls) || array_intersect($staleUrls, $freshUrls) === []) {
                continue;
            }

            $deleted = DB::table('failed_jobs')
                ->where('uuid', $failedJob->uuid)
                ->where('payload', $failedJob->payload)
                ->when(
                    $failedJob->failedAt !== null,
                    static fn ($query) => $query->where('failed_at', $failedJob->failedAt),
                )
                ->delete();

            $forgotten += $deleted;
        }

        return $forgotten;
    }

    /** @return list<string> */
    private function urls(FrontendCriticalCssArtifact $artifact): array
    {
        if (! is_array($artifact->signature)) {
            return [];
        }

        $urls = [];
        $listed = data_get($artifact->signature, 'urls', []);

        if (is_array($listed)) {
            foreach ($listed as $url) {
                if (is_string($url) && $url !== '') {
                    $urls[] = $url;
                }
            }
        }

        $contextUrl = data_get($artifact->signature, 'context.url');

        if (is_string($contextUrl) && $contextUrl !== '') {
            $urls[] = $contextUrl;
        }

        return array_values(array_unique($urls));
    }
}
