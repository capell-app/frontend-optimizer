<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssUrlStatusData;
use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\AwaitingFirstRenderGrace;
use Capell\FrontendOptimizer\Support\CanonicalPageUrlMatcher;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\PublicUrlState;
use Capell\FrontendOptimizer\Support\RenderProfileSelectionKey;
use Capell\FrontendOptimizer\Support\RetiredBuildAssetDetector;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static Collection<int, CriticalCssUrlStatusData> run() */
final class ResolveCriticalCssUrlStatusesAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly CanonicalPageUrlMatcher $canonicalPageUrlMatcher,
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly RenderProfileSelectionKey $selectionKey,
        private readonly RetiredBuildAssetDetector $retiredBuildAssets,
        private readonly PublicUrlState $publicUrlState,
        private readonly AwaitingFirstRenderGrace $grace,
    ) {}

    /** @return Collection<int, CriticalCssUrlStatusData> */
    public function handle(): Collection
    {
        return $this->scan()['statuses'];
    }

    /**
     * Public URLs whose only render profiles belong to a build the running
     * release no longer serves. They have no artifact to judge until the live
     * release renders them once. A URL the application no longer publishes (see
     * PublicUrlState, recomputed on every call) is retired, not awaiting.
     *
     * @return list<string>
     */
    public function awaitingFirstRender(): array
    {
        return $this->scan()['awaiting'];
    }

    /** @return array{statuses: Collection<int, CriticalCssUrlStatusData>, awaiting: list<string>} */
    public function scan(): array
    {
        $this->publicUrlState->beginScan();

        $statuses = collect();
        $retiredUrls = [];
        $seenSelections = [];
        $seenUrls = [];

        $profiles = FrontendRenderProfile::query()
            ->with('criticalCssArtifact')
            ->latest('last_selected_at')
            ->latest('id')
            ->get();
        $this->canonicalPageUrlMatcher->prime($this->pagesOf($profiles));

        $profiles->each(function (FrontendRenderProfile $profile) use ($statuses, &$retiredUrls, &$seenSelections, &$seenUrls): void {
            $artifact = $profile->criticalCssArtifact;

            if (! $artifact instanceof FrontendCriticalCssArtifact) {
                return;
            }

            if ($this->retiredBuildAssets->isRetired($profile)) {
                if (! $this->criticalCssSettings->profileDisablesCriticalCss($profile->signature)) {
                    foreach ($this->urls($artifact) as $url) {
                        if ($this->urlIsCurrentlyPublic($profile, $url)) {
                            $retiredUrls[$url] = true;
                        }
                    }
                }

                return;
            }

            $selectionKey = $profile->selection_key
                ?? $this->selectionKey->resolve($profile->scope, $profile->signature);

            if (isset($seenSelections[$selectionKey])) {
                return;
            }

            $seenSelections[$selectionKey] = true;
            $urls = $this->urls($artifact);

            if ($this->criticalCssSettings->profileDisablesCriticalCss($profile->signature)) {
                foreach ($urls as $url) {
                    $seenUrls[$url] = true;
                }

                return;
            }

            foreach ($urls as $url) {
                if (isset($seenUrls[$url]) || ! $this->urlIsCurrentlyPublic($profile, $url)) {
                    continue;
                }

                $seenUrls[$url] = true;
                $statuses->push($this->status($artifact, $url));
            }
        });

        return [
            'statuses' => $statuses->sortBy('url')->values(),
            'awaiting' => array_values(array_filter(
                array_diff(array_map(strval(...), array_keys($retiredUrls)), array_map(strval(...), array_keys($seenUrls))),
                $this->publicUrlState->isPublic(...),
            )),
        ];
    }

    /**
     * @param  Collection<int, FrontendRenderProfile>  $profiles
     * @return list<array{string, int|string}>
     */
    private function pagesOf(Collection $profiles): array
    {
        $pages = [];

        foreach ($profiles as $profile) {
            $pageId = data_get($profile->signature, 'context.page.id');
            $pageType = data_get($profile->signature, 'context.page.type');

            if (is_string($pageType) && (is_int($pageId) || is_string($pageId))) {
                $pages[] = [$pageType, $pageId];
            }
        }

        return $pages;
    }

    private function urlIsCurrentlyPublic(FrontendRenderProfile $profile, string $url): bool
    {
        $pageId = data_get($profile->signature, 'context.page.id');
        $pageType = data_get($profile->signature, 'context.page.type');

        if (! is_int($pageId) && ! is_string($pageId)) {
            return true;
        }

        if (! is_string($pageType) || $pageType === '') {
            return false;
        }

        return $this->canonicalPageUrlMatcher->matchesIdentity($pageId, $pageType, $url);
    }

    private function status(FrontendCriticalCssArtifact $artifact, string $url): CriticalCssUrlStatusData
    {
        $state = ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        );

        $retryExhausted = $artifact->generation_attempts >= $this->criticalCssSettings->generationRetryMaxAttempts();

        return new CriticalCssUrlStatusData(
            url: $url,
            artifactId: $artifact->id,
            artifactHash: $artifact->hash,
            state: $state->state,
            attempts: $artifact->generation_attempts,
            nextAttemptAt: $artifact->next_generation_attempt_at instanceof CarbonInterface
                ? $artifact->next_generation_attempt_at->toISOString()
                : null,
            bytes: $state->bytes,
            maxBytes: $state->maxBytes,
            retryExhausted: $retryExhausted,
            generationPending: $this->generationIsPending($artifact, $state->state, $retryExhausted),
        );
    }

    /**
     * A release that changes the CSS bundle creates a new artifact for every
     * public URL, and the queue generates them one after another, so each has no
     * usable CSS for a while. That is progress, not a fault, while the artifact is
     * young and still has retries left. An older artifact that lost its CSS, one
     * that has run out of retries, one that was ever generated (it has lost or
     * corrupted output it once had, and a repair claim must not hide that), and one
     * marked generated whose output does not validate are still failures.
     */
    private function generationIsPending(FrontendCriticalCssArtifact $artifact, CriticalCssArtifactState $state, bool $retryExhausted): bool
    {
        return ! $retryExhausted
            && $artifact->status !== OptimizationStatus::Generated->value
            && $artifact->generated_at === null
            && in_array($state, [CriticalCssArtifactState::Missing, CriticalCssArtifactState::Stale], true)
            && $artifact->created_at instanceof CarbonInterface
            && $this->grace->windowOpenSince($artifact->created_at);
    }

    /** @return list<string> */
    private function urls(FrontendCriticalCssArtifact $artifact): array
    {
        $urls = $artifact->signature['urls'] ?? [];

        if (! is_array($urls) || $urls === []) {
            $url = data_get($artifact->signature, 'context.url');
            $urls = is_string($url) ? [$url] : [];
        }

        return array_values(collect($urls)
            ->filter(static fn (mixed $url): bool => is_string($url) && $url !== '')
            ->map(fn (string $url): string => $this->canonicalPageUrlMatcher->normalize($url))
            ->filter(static fn (string $url): bool => $url !== '')
            ->unique()
            ->values()
            ->all());
    }
}
