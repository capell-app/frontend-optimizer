<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Throwable;

final class CanonicalPageUrlMatcher
{
    /** @var array<string, array{resolution_failed: bool, urls: list<string>}> */
    private array $activeUrlsByIdentity = [];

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
            $urls = [];
            $resolutionFailed = false;
            $pageUrls = PageUrl::query()
                ->with('pageable')
                ->where('pageable_id', $pageId)
                ->where('pageable_type', $pageType)
                ->where('status', true)
                ->whereNull('type')
                ->get();

            if ($this->pageIsExplicitlyInaccessible($pageUrls->first()?->pageable)) {
                $this->activeUrlsByIdentity[$cacheKey] = [
                    'resolution_failed' => false,
                    'urls' => [],
                ];

                return false;
            }

            foreach ($pageUrls as $pageUrl) {
                try {
                    $urls[] = $this->normalize($pageUrl->fullUrl());
                } catch (Throwable) {
                    $resolutionFailed = true;
                }
            }

            $this->activeUrlsByIdentity[$cacheKey] = [
                'resolution_failed' => $resolutionFailed,
                'urls' => array_values(array_filter(
                    array_unique($urls),
                    static fn (string $url): bool => $url !== '',
                )),
            ];
        }

        $activeUrls = $this->activeUrlsByIdentity[$cacheKey];

        if (in_array($normalizedUrl, $activeUrls['urls'], true)) {
            return true;
        }

        return $activeUrls['resolution_failed'] ? null : false;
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
