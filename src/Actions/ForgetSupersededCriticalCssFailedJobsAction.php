<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\FailedCriticalCssGenerationJobData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\RenderProfileSelectionKey;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use ErrorException;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * A fresh artifact row is only created (see {@see PersistCriticalCssArtifactAction})
 * when its content signature genuinely changed for a target — the same URL
 * can accumulate several sibling artifact rows over time as content changes,
 * and an older sibling that never delivered before content moved on again
 * can be left permanently `failed` with a `failed_jobs` entry of its own.
 *
 * Each of those stale entries fires its own operations alert and can block a
 * deploy's zero-tolerance failed-job check, even though the route itself is
 * no longer stuck — a later generation attempt may already exist.
 * Observed during an incident night: seven-plus distinct artifact ids for the
 * same one or two routes, each failing independently.
 *
 * A pending or merely overlapping artifact is not proof that the failed run
 * was superseded. This action forgets an older entry only after the current
 * selection points to the fresh artifact, the generated file passes the
 * deliverability validator, its timestamp is later than the failure, and the
 * fresh coverage fully contains the failed coverage. The stale artifact row
 * itself is left alone — age-based retention ({@see PruneRenderProfilesAction})
 * reclaims it later, once its failed-job reference is safe to remove.
 *
 * @method static int run(FrontendCriticalCssArtifact $freshArtifact)
 */
final class ForgetSupersededCriticalCssFailedJobsAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly RenderProfileSelectionKey $selectionKey) {}

    public function handle(FrontendCriticalCssArtifact $freshArtifact): int
    {
        $freshArtifact = FrontendCriticalCssArtifact::query()->find($freshArtifact->getKey());

        if (! $freshArtifact instanceof FrontendCriticalCssArtifact) {
            return 0;
        }

        if (! $this->deliverable($freshArtifact)) {
            return 0;
        }

        $freshUrls = $this->urls($freshArtifact);

        if ($freshUrls === []) {
            return 0;
        }

        // Asked first: what follows reads every page's profile and file, after each capture.
        $failedJobs = ResolveFailedCriticalCssGenerationJobsAction::run();

        if ($failedJobs->isEmpty()) {
            return 0;
        }

        $profiles = FrontendRenderProfile::query()->get();
        $profilesById = $profiles->keyBy('id');
        $currentProfiles = $profiles
            ->groupBy(fn (FrontendRenderProfile $profile): string => $profile->selection_key
                ?? $this->selectionKey->resolve($profile->scope, $profile->signature))
            ->map(fn ($profiles): ?FrontendRenderProfile => $profiles
                ->sort(static function (FrontendRenderProfile $left, FrontendRenderProfile $right): int {
                    $leftSelectedAt = $left->last_selected_at?->getTimestamp() ?? 0;
                    $rightSelectedAt = $right->last_selected_at?->getTimestamp() ?? 0;

                    return $leftSelectedAt !== $rightSelectedAt
                        ? $rightSelectedAt <=> $leftSelectedAt
                        : $right->getKey() <=> $left->getKey();
                })
                ->first());

        $currentUrls = [];
        foreach (ResolveCriticalCssUrlStatusesAction::run() as $status) {
            if ($status->artifactId === $freshArtifact->id && $status->state->isDeliverable()) {
                $currentUrls[] = $status->url;
            }
        }

        $staleArtifactIds = $failedJobs->pluck('artifactId')->unique()->values()->all();
        $staleArtifacts = FrontendCriticalCssArtifact::query()
            ->whereKey($staleArtifactIds)
            ->get()
            ->keyBy('id');

        $forgotten = 0;

        foreach ($failedJobs as $failedJob) {
            if ($failedJob->artifactId === $freshArtifact->id
                || ! $this->hasDecodedProfileEvidence($failedJob)) {
                continue;
            }

            $staleArtifact = $staleArtifacts->get($failedJob->artifactId);

            if (! $staleArtifact instanceof FrontendCriticalCssArtifact) {
                continue;
            }

            $staleUrls = $this->urls($staleArtifact);
            $failedProfile = $profilesById->get($failedJob->profileId);
            $failedAt = $this->failedAt($failedJob->failedAt);
            $selectionKey = $failedProfile instanceof FrontendRenderProfile
                ? $failedProfile->selection_key
                    ?? $this->selectionKey->resolve($failedProfile->scope, $failedProfile->signature)
                : null;
            $currentProfile = $selectionKey === null ? null : $currentProfiles->get($selectionKey);

            if ($staleUrls === []
                || ! $failedProfile instanceof FrontendRenderProfile
                || $failedProfile->critical_css_artifact_id !== $staleArtifact->id
                || ! $failedAt instanceof CarbonImmutable
                || ! $currentProfile instanceof FrontendRenderProfile
                || $currentProfile->critical_css_artifact_id !== $freshArtifact->id
                || $currentProfile->status !== OptimizationStatus::Generated->value
                || $currentProfile->last_selected_at === null
                || ! $freshArtifact->generated_at instanceof CarbonInterface
                || ! $freshArtifact->generated_at->isAfter($failedAt)
                || array_diff($staleUrls, $freshUrls) !== []
                || array_diff($staleUrls, $currentUrls) !== []) {
                continue;
            }

            $deleted = DB::table('failed_jobs')
                ->where('uuid', $failedJob->uuid)
                ->where('payload', $failedJob->payload)
                ->where('failed_at', $failedJob->failedAt)
                ->delete();

            $forgotten += $deleted;
        }

        return $forgotten;
    }

    private function hasDecodedProfileEvidence(FailedCriticalCssGenerationJobData $failedJob): bool
    {
        // failed_jobs is local queue persistence, but its payload is still
        // treated as untrusted data. Never instantiate a class while checking
        // the serialized command identity.
        set_error_handler(static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        });

        try {
            $payload = json_decode($failedJob->payload, true, 512, JSON_THROW_ON_ERROR);
            $command = data_get($payload, 'data.command');

            if (! is_string($command)) {
                return false;
            }

            $decoded = unserialize($command, ['allowed_classes' => false]);
            $properties = is_object($decoded) ? (array) $decoded : [];

            return ($properties['__PHP_Incomplete_Class_Name'] ?? null) === GenerateCriticalCssJob::class
                && ($properties['criticalCssArtifactId'] ?? null) === $failedJob->artifactId
                && ($properties['renderProfileId'] ?? null) === $failedJob->profileId
                && serialize($decoded) === $command;
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    private function deliverable(FrontendCriticalCssArtifact $artifact): bool
    {
        if ($artifact->status !== OptimizationStatus::Generated->value
            || ! is_array($artifact->signature)) {
            return false;
        }

        return ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        )->state->isDeliverable();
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
                if (! is_string($url) || $url === '') {
                    return [];
                }

                $urls[] = rtrim($url, '/');
            }
        } elseif ($listed !== []) {
            return [];
        }

        $contextUrl = data_get($artifact->signature, 'context.url');

        if ($contextUrl !== null && (! is_string($contextUrl) || $contextUrl === '')) {
            return [];
        }

        if (is_string($contextUrl)) {
            $urls[] = rtrim($contextUrl, '/');
        }

        return array_values(array_unique($urls));
    }

    private function failedAt(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $value);

            return $date instanceof CarbonImmutable && $date->format('Y-m-d H:i:s') === $value ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }
}
