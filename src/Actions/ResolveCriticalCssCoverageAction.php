<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\FrontendOptimizer\Contracts\RouteRenderShapeProvider;
use Capell\FrontendOptimizer\Data\CriticalCssCoverageData;
use Capell\FrontendOptimizer\Data\RouteRenderShapeData;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Support\ViteCssBundle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @phpstan-type PageCandidate array{
 *     id: int|string|null,
 *     pageable_id: int|string|null,
 *     pageable_type: string,
 *     layout_id: int|string|null,
 *     canonical: bool,
 *     unique: bool,
 *     url: string,
 * }
 * @phpstan-type CoverageCandidate array{
 *     id: int|string|null,
 *     pageable_id: int|string|null,
 *     pageable_type: string,
 *     layout_id: int|string|null,
 *     canonical: bool,
 *     unique: bool,
 *     route_signature?: string,
 *     render_shape: string,
 *     url: string,
 * }
 *
 * @method static CriticalCssCoverageData run(FrontendResourceContextData $context, OptimizationScope $scope, string $currentUrl)
 */
final class ResolveCriticalCssCoverageAction
{
    use AsFake;
    use AsObject;

    /** @var array<string, string> */
    private array $cssBundleDigests = [];

    public function __construct(
        private readonly RouteRenderShapeProvider $routeRenderShapes,
        private readonly ViteCssBundle $viteBundle,
    ) {}

    public function handle(
        FrontendResourceContextData $context,
        OptimizationScope $scope,
        string $currentUrl,
    ): CriticalCssCoverageData {
        if ($scope !== OptimizationScope::Site || ! $context->site instanceof Site) {
            return new CriticalCssCoverageData([$this->normalizeUrl($currentUrl)], []);
        }

        $siteId = $context->site->getKey();

        if (! is_int($siteId) && ! is_string($siteId)) {
            throw new LogicException('Critical CSS site coverage requires a scalar site identifier.');
        }

        $siteUpdatedAt = $context->site->getAttribute('updated_at');
        $cacheKey = sprintf(
            'capell:frontend-optimizer:critical-css-coverage:v2-array:%s:%s',
            $siteId,
            $siteUpdatedAt instanceof CarbonInterface ? $siteUpdatedAt->getTimestamp() : 'unknown',
        );
        /** @var Collection<int, CoverageCandidate> $routeCoverage */
        $routeCoverage = collect();

        if (config('capell-frontend-optimizer.route_critical_css', false) === true) {
            $siteDomains = $this->siteDomains($siteId, onlyActive: true);
            $routeCoverage = $this->routeCoverage($siteDomains);
            $cacheKey .= ':' . hash('sha256', json_encode($routeCoverage->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        $configuredCacheSeconds = config('capell-frontend-optimizer.coverage_cache_seconds', 60);

        // Plain arrays, not the coverage itself: Laravel's default cache setting cannot read an object back.
        /** @var array{urls: array<int, string>, fingerprint: array<int, array<string, int|string|null>>} $coverage */
        $coverage = Cache::remember(
            $cacheKey,
            now()->addSeconds(is_int($configuredCacheSeconds) ? $configuredCacheSeconds : 60),
            function () use ($context, $currentUrl, $routeCoverage): array {
                $coverage = $this->resolveSiteCoverage($context, $currentUrl, $routeCoverage);

                return ['urls' => $coverage->urls, 'fingerprint' => $coverage->fingerprint];
            },
        );

        return new CriticalCssCoverageData($coverage['urls'], $coverage['fingerprint']);
    }

    /** @param Collection<int, CoverageCandidate> $routeCoverage */
    private function resolveSiteCoverage(
        FrontendResourceContextData $context,
        string $currentUrl,
        Collection $routeCoverage,
    ): CriticalCssCoverageData {
        throw_unless($context->site instanceof Site, LogicException::class, 'Site coverage requires a site context.');

        $candidates = PageUrl::query()
            ->where('site_id', $context->site->getKey())
            ->where('status', true)
            ->whereNull('type')
            // An uninstalled extension leaves its addresses behind, and its type has no class to load.
            ->whereIn('pageable_type', ResolvePublicPageableMorphTypesAction::run())
            ->with('pageable')
            ->orderBy('id')
            ->get();

        $siteId = $context->site->getKey();

        if (! is_int($siteId) && ! is_string($siteId)) {
            throw new LogicException('Critical CSS site coverage requires a scalar site identifier.');
        }

        /** @var array<int, SiteDomain> $siteDomains */
        $siteDomains = [];

        foreach ($this->siteDomains($siteId) as $siteDomain) {
            if (is_int($siteDomain->language_id)) {
                $siteDomains[$siteDomain->language_id] = $siteDomain;
            }
        }

        $candidates->each(static function (PageUrl $pageUrl) use ($siteDomains): void {
            $languageId = $pageUrl->getAttribute('language_id');
            $pageUrl->setRelation(
                'siteDomain',
                is_int($languageId) ? ($siteDomains[$languageId] ?? null) : null,
            );
        });

        $candidates->loadMorph('pageable', [
            Page::class => ['blueprint.roleRestrictions'],
        ]);

        /** @var Collection<int, PageCandidate> $candidates */
        $candidates = $candidates
            ->filter(static fn (PageUrl $pageUrl): bool => $pageUrl->pageable instanceof Model)
            ->map(function (PageUrl $pageUrl): ?array {
                $pageable = $pageUrl->pageable;

                if (! $pageable instanceof Model
                    || ! $this->isPubliclyEligible($pageable)
                    || $this->generationDisabled($pageable)) {
                    return null;
                }

                try {
                    $url = $pageUrl->fullUrl();
                } catch (Throwable) {
                    return null;
                }

                return [
                    'id' => $this->scalarKey($pageUrl->getKey()),
                    'pageable_id' => $this->scalarKey($pageable->getKey()),
                    'pageable_type' => $pageable->getMorphClass(),
                    'layout_id' => $this->scalarKey($pageable->getAttribute('layout_id')),
                    'canonical' => $this->isCanonicalRepresentative($pageable),
                    'unique' => $this->usesUniqueArtifact($pageable),
                    'url' => $url,
                ];
            })
            ->filter(static fn (?array $candidate): bool => $candidate !== null)
            ->values();

        $layouts = Layout::query()
            ->whereKey($candidates->pluck('layout_id')->filter(static fn (mixed $layoutId): bool => is_int($layoutId) || is_string($layoutId))->unique()->all())
            ->get()
            ->keyBy(static fn (Layout $layout): string => 'layout:' . $layout->id);

        /** @var Collection<int, CoverageCandidate> $candidates */
        $candidates = $candidates->map(function (array $candidate) use ($layouts): array {
            $layoutId = $candidate['layout_id'];
            $layout = is_int($layoutId) || is_string($layoutId) ? $layouts->get('layout:' . $layoutId) : null;
            $candidate['render_shape'] = $this->renderShape($candidate['pageable_type'], $layout);

            return $candidate;
        });

        /** @var Collection<int, CoverageCandidate> $representatives */
        $representatives = $candidates
            ->groupBy(static fn (array $candidate): string => $candidate['render_shape'])
            ->map(static fn (Collection $group): array => $group
                ->sort(static function (array $left, array $right): int {
                    $canonicalOrder = ($left['canonical'] === true ? 0 : 1)
                        <=> ($right['canonical'] === true ? 0 : 1);

                    return $canonicalOrder !== 0 ? $canonicalOrder : $left['id'] <=> $right['id'];
                })
                ->firstOrFail())
            ->values();
        $uniquePages = $candidates->filter(static fn (array $candidate): bool => $candidate['unique'] === true);
        $coverage = $representatives
            ->merge($uniquePages)
            ->unique('url')
            ->sortBy('url')
            ->values();
        /** @var Collection<int, CoverageCandidate> $coverage */
        $coverage = $coverage
            ->merge($routeCoverage)
            ->unique('url')
            ->sortBy('url')
            ->values();
        $currentUrlIsKnown = $candidates
            ->pluck('url')
            ->map(fn (mixed $url): string => $this->normalizeUrl(is_string($url) ? $url : ''))
            ->contains($this->normalizeUrl($currentUrl));
        $urls = collect($currentUrlIsKnown ? [] : [$currentUrl])
            ->merge($coverage->pluck('url'))
            ->map(fn (mixed $url): string => $this->normalizeUrl(is_string($url) ? $url : ''))
            ->unique()
            ->values()
            ->all();

        return new CriticalCssCoverageData(
            urls: $urls,
            fingerprint: $coverage
                ->map(static fn (array $candidate): array => [
                    'layout_id' => is_numeric($candidate['layout_id']) ? (int) $candidate['layout_id'] : null,
                    'pageable_id' => is_numeric($candidate['pageable_id']) ? (int) $candidate['pageable_id'] : null,
                    'pageable_type' => (string) $candidate['pageable_type'],
                    'render_shape' => (string) $candidate['render_shape'],
                    ...(is_string($candidate['route_signature'] ?? null)
                        ? ['route_signature' => $candidate['route_signature']]
                        : []),
                    'url' => (string) $candidate['url'],
                ])
                ->all(),
        );
    }

    /**
     * @return Collection<int, SiteDomain>
     */
    private function siteDomains(int|string $siteId, bool $onlyActive = false): Collection
    {
        return SiteDomain::query()
            ->where('site_id', $siteId)
            ->when($onlyActive, static fn (Builder $query): Builder => $query->where('status', true))
            ->get();
    }

    /**
     * @param  Collection<int, SiteDomain>  $siteDomains
     * @return Collection<int, CoverageCandidate>
     */
    private function routeCoverage(Collection $siteDomains): Collection
    {
        /** @var Collection<int, CoverageCandidate> $coverage */
        $coverage = collect($this->routeRenderShapes->shapes())
            ->flatMap(fn (RouteRenderShapeData $shape): array => collect($shape->representativeUrls)
                ->filter(fn (string $url): bool => $this->belongsToSite($url, $siteDomains))
                ->map(
                    /** @return CoverageCandidate */
                    fn (string $url): array => [
                        'id' => null,
                        'layout_id' => null,
                        'pageable_id' => null,
                        'pageable_type' => 'route',
                        'canonical' => false,
                        'unique' => false,
                        'route_signature' => hash('sha256', json_encode([
                            'css_bundle' => $shape->cssBundle,
                            'css_bundle_digest' => $this->cssBundleDigest($shape->cssBundle),
                            'key' => $shape->key,
                            'route_name' => $shape->routeName,
                            'variants' => $shape->variants,
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                        'render_shape' => $shape->key,
                        'url' => $this->normalizeUrl($url),
                    ],
                )
                ->all())
            ->sortBy(static fn (array $candidate): string => $candidate['render_shape'] . "\0" . $candidate['url'])
            ->values();

        return $coverage;
    }

    /**
     * Content digest of the built CSS bundle, so a front-end rebuild that changes
     * the bundle invalidates every route artifact that inlines it.
     *
     * A missing manifest means the bundle cannot be resolved at all; the renderer
     * already falls back to blocking CSS in that state, so a stable marker keeps
     * coverage resolution from throwing rather than masking a live regression.
     */
    private function cssBundleDigest(string $bundle): string
    {
        if (array_key_exists($bundle, $this->cssBundleDigests)) {
            return $this->cssBundleDigests[$bundle];
        }

        try {
            $digest = $this->viteBundle->digest($bundle);
        } catch (Throwable) {
            $digest = 'unresolved';
        }

        return $this->cssBundleDigests[$bundle] = $digest;
    }

    /** @param Collection<int, SiteDomain> $siteDomains */
    private function belongsToSite(string $url, Collection $siteDomains): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($host)) {
            return false;
        }

        $normalizedHost = strtolower($host);
        $normalizedPath = '/' . ltrim(is_string($path) ? $path : '', '/');

        return $siteDomains->contains(static function (SiteDomain $siteDomain) use ($normalizedHost, $normalizedPath): bool {
            if (! is_string($siteDomain->domain) || strtolower($siteDomain->domain) !== $normalizedHost) {
                return false;
            }

            $domainPath = trim((string) $siteDomain->path, '/');

            return $domainPath === ''
                || $normalizedPath === '/' . $domainPath
                || str_starts_with($normalizedPath, '/' . $domainPath . '/');
        });
    }

    private function generationDisabled(Model $pageable): bool
    {
        return data_get($pageable->getAttribute('meta'), 'frontend_optimizer.disable_critical_css') === true;
    }

    private function isPubliclyEligible(Model $pageable): bool
    {
        if (method_exists($pageable, 'isPending') && $pageable->isPending()) {
            return false;
        }

        if (method_exists($pageable, 'isExpired') && $pageable->isExpired()) {
            return false;
        }

        if (! $pageable instanceof Page) {
            return true;
        }

        $blueprint = $pageable->getBlueprint();

        return $blueprint->status === true
            && data_get($blueprint->meta, 'accessible') !== false
            && ! $blueprint->isRoleRestricted();
    }

    private function usesUniqueArtifact(Model $pageable): bool
    {
        return data_get($pageable->getAttribute('meta'), 'frontend_optimizer.unique_critical_css') === true;
    }

    private function scalarKey(mixed $value): int|string|null
    {
        return is_int($value) || is_string($value) ? $value : null;
    }

    private function isCanonicalRepresentative(Model $pageable): bool
    {
        return data_get($pageable->getAttribute('meta'), 'frontend_optimizer.canonical_critical_css') === true;
    }

    private function normalizeUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return rtrim($url, '/') ?: $url;
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = isset($parts['path']) ? '/' . ltrim($parts['path'], '/') : '';
        $normalized = rtrim($parts['scheme'] . '://' . $parts['host'] . $port . $path, '/');

        return $normalized !== '' ? $normalized : $parts['scheme'] . '://' . $parts['host'] . $port;
    }

    private function renderShape(string $pageableType, ?Layout $layout): string
    {
        $signature = [
            'containers' => $this->structuralValue($layout?->getAttribute('containers')),
            'layout_file' => data_get($layout?->getAttribute('meta'), 'layout_file'),
            'master_file' => data_get($layout?->getAttribute('meta'), 'master_file'),
            'pageable_type' => $pageableType,
        ];

        return hash('sha256', json_encode($signature, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function structuralValue(mixed $value, ?string $key = null): mixed
    {
        if (! is_array($value)) {
            return $key !== null && preg_match('/(^|_)(component|handle|key|type|view)$/', $key) === 1
                ? $value
                : null;
        }

        $shape = [];

        foreach ($value as $entryKey => $entry) {
            $normalized = $this->structuralValue($entry, is_string($entryKey) ? $entryKey : null);

            if ($normalized !== null && $normalized !== []) {
                $shape[$entryKey] = $normalized;
            }
        }

        return array_is_list($value) ? array_values($shape) : $shape;
    }
}
