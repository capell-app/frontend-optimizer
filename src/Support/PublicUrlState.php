<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\ResolvePublicPageRequestAction;
use Capell\Frontend\Data\PageResolutionData;
use Capell\Frontend\Data\PublicPageResolutionInputData;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The application's own answer to "does this URL render a public page right
 * now", recomputed on every call and never stored. A URL is public when a
 * current route render shape declares it, or when the public frontend's own
 * resolution (site domain including path prefixes, then the public page
 * request pipeline with its redirects and wildcards) lands on a page rather
 * than the not-found page. The origin's HTTP status is deliberately not an
 * input: a misrouted loopback or a temporary 404 must not decide this.
 *
 * Any failure to find out counts as public, so a problem here keeps a URL under
 * the status gate instead of hiding it.
 */
final class PublicUrlState
{
    /** @var array<string, true>|null */
    private ?array $representativeUrls = null;

    /** @var Collection<int, Site>|null */
    private ?Collection $sites = null;

    public function __construct(
        private CanonicalPageUrlMatcher $urls,
        private RouteRenderShapeProvider $routeShapes,
    ) {}

    /**
     * Drop the route shapes and site list held for the current scan, so the next
     * scan reads them afresh instead of serving a stale answer.
     */
    public function beginScan(): void
    {
        $this->representativeUrls = null;
        $this->sites = null;
    }

    public function isPublic(string $url): bool
    {
        try {
            $normalized = $this->urls->normalize($url);

            if (isset($this->representativeUrls()[$normalized])) {
                return true;
            }

            $resolution = ResolveSiteDomainAction::run(
                SiteRequestTargetData::fromUrl($url),
                $this->sites ??= Site::query()->excludingPreview()->with('siteDomains')->get(),
            );

            if ($resolution === null) {
                return false;
            }

            $siteDomain = $resolution->siteDomainForRequest();
            $site = $siteDomain->site;
            $language = $siteDomain->language;

            if ($site === null || $language === null) {
                return true;
            }

            $result = $this->withoutRedirectHits(static fn (): PageResolutionData => ResolvePublicPageRequestAction::run(new PublicPageResolutionInputData(
                site: $site,
                language: $language,
                url: $resolution->relativePath,
            )));

            return $result->page instanceof Pageable && ! $result->isErrorPage;
        } catch (Throwable) {
            return true;
        }
    }

    /** @return array<string, true> */
    private function representativeUrls(): array
    {
        if ($this->representativeUrls !== null) {
            return $this->representativeUrls;
        }

        $normalized = [];

        foreach ($this->routeShapes->shapes() as $shape) {
            foreach ($shape->representativeUrls as $representativeUrl) {
                $normalized[$this->urls->normalize($representativeUrl)] = true;
            }
        }

        return $this->representativeUrls = $normalized;
    }

    /**
     * @param  callable(): PageResolutionData  $resolve
     */
    private function withoutRedirectHits(callable $resolve): PageResolutionData
    {
        $previous = resolve(RedirectResolver::class);
        app()->instance(RedirectResolver::class, new ReadOnlyRedirectResolver);

        try {
            return $resolve();
        } finally {
            app()->instance(RedirectResolver::class, $previous);
        }
    }
}
