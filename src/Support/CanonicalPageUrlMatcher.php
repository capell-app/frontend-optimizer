<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Throwable;

final class CanonicalPageUrlMatcher
{
    /** @var array<string, array{resolution_failed: bool, urls: list<string>}> */
    private array $activeUrlsByIdentity = [];

    /** @var array<string, Model|null> By site and language */
    private array $siteDomains = [];

    public function matches(Model $page, string $url): bool
    {
        $pageId = $page->getKey();

        if (! is_int($pageId) && ! is_string($pageId)) {
            return false;
        }

        return $this->matchesIdentity($pageId, $page->getMorphClass(), $url);
    }

    public function matchesIdentity(int|string $pageId, string $pageType, string $url): bool
    {
        return $this->resolveIdentityMatch($pageId, $pageType, $url) === true;
    }

    public function resolveIdentityMatch(int|string $pageId, string $pageType, string $url): ?bool
    {
        $normalizedUrl = $this->normalize($url);

        if ($pageType === '' || $normalizedUrl === '') {
            return false;
        }

        // An uninstalled extension leaves its addresses behind: its type has no class to load, and no visitor can open them.
        if (! class_exists(Relation::getMorphedModel($pageType) ?? $pageType)) {
            return false;
        }

        $cacheKey = $pageType . ':' . $pageId;

        if (! array_key_exists($cacheKey, $this->activeUrlsByIdentity)) {
            $this->prime([[$pageType, $pageId]]);
        }

        $activeUrls = $this->activeUrlsByIdentity[$cacheKey];

        if (in_array($normalizedUrl, $activeUrls['urls'], true)) {
            return true;
        }

        return $activeUrls['resolution_failed'] ? null : false;
    }

    /**
     * Reads the addresses of many pages together. Asked one page at a time, a site with a thousand pages takes thousands of
     * queries to answer.
     *
     * @param  iterable<array{string, int|string}>  $identities  Page type and page id
     */
    public function prime(iterable $identities): void
    {
        $idsByType = [];

        foreach ($identities as [$pageType, $pageId]) {
            if ($pageType !== ''
                && ! array_key_exists($pageType . ':' . $pageId, $this->activeUrlsByIdentity)
                && class_exists(Relation::getMorphedModel($pageType) ?? $pageType)) {
                $idsByType[$pageType][(string) $pageId] = $pageId;
            }
        }

        foreach ($idsByType as $pageType => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $pageUrls = PageUrl::query()
                    ->with('pageable')
                    ->whereIn('pageable_id', $chunk)
                    ->where('pageable_type', $pageType)
                    ->where('status', true)
                    ->whereNull('type')
                    ->get();
                $pages = [];
                foreach ($pageUrls as $pageUrl) {
                    if ($pageUrl->pageable instanceof Model && $pageUrl->pageable instanceof Blueprintable) {
                        $pages[$pageType . ':' . $pageUrl->pageable_id] = $pageUrl->pageable;
                    }
                }

                new EloquentCollection($pages)->loadMissing('blueprint');
                $urlsByPage = $pageUrls->groupBy('pageable_id');

                foreach ($chunk as $pageId) {
                    $this->activeUrlsByIdentity[$pageType . ':' . $pageId] = $this->activeUrls($urlsByPage->get($pageId) ?? new EloquentCollection);
                }
            }
        }
    }

    public function normalize(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts)
            || ! is_string($parts['scheme'] ?? null)
            || ! is_string($parts['host'] ?? null)) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        $normalizedPort = is_int($port)
            && (($scheme !== 'http' || $port !== 80) && ($scheme !== 'https' || $port !== 443))
                ? ':' . $port
                : '';
        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '';
        $normalizedPath = $path === '' || $path === '/' ? '' : '/' . trim($path, '/');

        return $scheme . '://' . $host . $normalizedPort . $normalizedPath;
    }

    /**
     * @param  Collection<int, PageUrl>  $pageUrls
     * @return array{resolution_failed: bool, urls: list<string>}
     */
    private function activeUrls(Collection $pageUrls): array
    {
        if ($this->pageIsExplicitlyInaccessible($pageUrls->first()?->pageable)) {
            return ['resolution_failed' => false, 'urls' => []];
        }

        $urls = [];
        $resolutionFailed = false;

        foreach ($pageUrls as $pageUrl) {
            $domainKey = $pageUrl->site_id . ':' . $pageUrl->language_id;

            if (! array_key_exists($domainKey, $this->siteDomains)) {
                $this->siteDomains[$domainKey] = $pageUrl->siteDomain()->first();
            }

            try {
                $urls[] = $this->normalize($pageUrl->setRelation('siteDomain', $this->siteDomains[$domainKey])->fullUrl());
            } catch (Throwable) {
                $resolutionFailed = true;
            }
        }

        return [
            'resolution_failed' => $resolutionFailed,
            'urls' => array_values(array_filter(
                array_unique($urls),
                static fn (string $url): bool => $url !== '',
            )),
        ];
    }

    private function pageIsExplicitlyInaccessible(mixed $page): bool
    {
        if (! $page instanceof Model || ! method_exists($page, 'getBlueprint')) {
            return false;
        }

        if ($page instanceof Blueprintable) {
            $page->loadMissing('blueprint');
        }

        return data_get($page->getBlueprint()->meta, 'accessible') === false;
    }
}
