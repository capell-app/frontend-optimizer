<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Core\Models\PageUrl;
use Capell\FrontendOptimizer\Data\CriticalCssUrlStatusData;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\RenderProfileSelectionKey;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static Collection<int, CriticalCssUrlStatusData> run() */
final class ResolveCriticalCssUrlStatusesAction
{
    use AsFake;
    use AsObject;

    /** @var array<string, list<string>> */
    private array $currentPageUrls = [];

    public function __construct(
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly RenderProfileSelectionKey $selectionKey,
    ) {}

    /** @return Collection<int, CriticalCssUrlStatusData> */
    public function handle(): Collection
    {
        $statuses = collect();
        $seenSelections = [];
        $seenUrls = [];

        FrontendRenderProfile::query()
            ->with('criticalCssArtifact')
            ->latest('last_selected_at')
            ->latest('id')
            ->get()
            ->each(function (FrontendRenderProfile $profile) use ($statuses, &$seenSelections, &$seenUrls): void {
                $artifact = $profile->criticalCssArtifact;

                if (! $artifact instanceof FrontendCriticalCssArtifact) {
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

        return $statuses->sortBy('url')->values();
    }

    private function urlIsCurrentlyPublic(FrontendRenderProfile $profile, string $url): bool
    {
        $pageId = data_get($profile->signature, 'context.page.id');
        $pageType = data_get($profile->signature, 'context.page.type');

        if (! is_int($pageId) && ! is_string($pageId)) {
            return true;
        }

        $cacheKey = (is_string($pageType) ? $pageType : '') . ':' . $pageId;

        if (! array_key_exists($cacheKey, $this->currentPageUrls)) {
            $query = PageUrl::query()
                ->where('pageable_id', $pageId)
                ->where('status', true)
                ->whereNull('type');

            if (is_string($pageType) && $pageType !== '') {
                $query->where('pageable_type', $pageType);
            }

            $this->currentPageUrls[$cacheKey] = array_values($query->get()
                ->map(function (PageUrl $pageUrl): ?string {
                    try {
                        return $this->normalizeUrl($pageUrl->fullUrl());
                    } catch (Throwable) {
                        return null;
                    }
                })
                ->filter(static fn (?string $pageUrl): bool => is_string($pageUrl) && $pageUrl !== '')
                ->values()
                ->all());
        }

        return in_array($url, $this->currentPageUrls[$cacheKey], true);
    }

    private function status(FrontendCriticalCssArtifact $artifact, string $url): CriticalCssUrlStatusData
    {
        $state = ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        );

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
            retryExhausted: $artifact->generation_attempts >= $this->criticalCssSettings->generationRetryMaxAttempts(),
        );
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
            ->map(fn (string $url): string => $this->normalizeUrl($url))
            ->filter(static fn (string $url): bool => $url !== '')
            ->unique()
            ->values()
            ->all());
    }

    private function normalizeUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! is_string($parts['scheme'] ?? null) || ! is_string($parts['host'] ?? null)) {
            return '';
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = is_string($parts['path'] ?? null) && $parts['path'] !== '/' ? rtrim($parts['path'], '/') : '';

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . $port . $path;
    }
}
