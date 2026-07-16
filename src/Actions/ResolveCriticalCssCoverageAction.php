<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Data\FrontendResourceContextData;
use Capell\FrontendOptimizer\Data\CriticalCssCoverageData;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static CriticalCssCoverageData run(FrontendResourceContextData $context, OptimizationScope $scope, string $currentUrl) */
final class ResolveCriticalCssCoverageAction
{
    use AsFake;
    use AsObject;

    public function handle(
        FrontendResourceContextData $context,
        OptimizationScope $scope,
        string $currentUrl,
    ): CriticalCssCoverageData {
        if ($scope !== OptimizationScope::Site || $context->site === null) {
            return new CriticalCssCoverageData([$this->normalizeUrl($currentUrl)], []);
        }

        $siteId = $context->site->getKey();

        if (! is_int($siteId) && ! is_string($siteId)) {
            throw new LogicException('Critical CSS site coverage requires a scalar site identifier.');
        }

        $siteUpdatedAt = $context->site->getAttribute('updated_at');
        $cacheKey = sprintf(
            'capell:frontend-optimizer:critical-css-coverage:%s:%s',
            $siteId,
            $siteUpdatedAt instanceof CarbonInterface ? $siteUpdatedAt->getTimestamp() : 'unknown',
        );

        $configuredCacheSeconds = config('capell-frontend-optimizer.coverage_cache_seconds', 60);

        return Cache::remember(
            $cacheKey,
            now()->addSeconds(is_int($configuredCacheSeconds) ? $configuredCacheSeconds : 60),
            fn (): CriticalCssCoverageData => $this->resolveSiteCoverage($context, $currentUrl),
        );
    }

    private function resolveSiteCoverage(
        FrontendResourceContextData $context,
        string $currentUrl,
    ): CriticalCssCoverageData {
        throw_unless($context->site !== null, LogicException::class, 'Site coverage requires a site context.');

        $candidates = PageUrl::query()
            ->where('site_id', $context->site->getKey())
            ->where('status', true)
            ->whereNull('type')
            ->with('pageable')
            ->orderBy('id')
            ->get();

        $siteDomains = [];

        foreach (SiteDomain::query()
            ->where('site_id', $context->site->getKey())
            ->get() as $siteDomain) {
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
                    'id' => $pageUrl->getKey(),
                    'pageable_id' => $pageable->getKey(),
                    'pageable_type' => $pageable->getMorphClass(),
                    'layout_id' => $pageable->getAttribute('layout_id'),
                    'canonical' => $this->isCanonicalRepresentative($pageable),
                    'updated_at' => $pageable->getAttribute('updated_at') instanceof CarbonInterface
                        ? $pageable->getAttribute('updated_at')->toISOString()
                        : null,
                    'unique' => $this->usesUniqueArtifact($pageable),
                    'url' => $url,
                ];
            })
            ->filter(static fn (?array $candidate): bool => $candidate !== null)
            ->values();

        $layouts = Layout::query()
            ->whereKey($candidates->pluck('layout_id')->filter(static fn (mixed $layoutId): bool => is_int($layoutId) || is_string($layoutId))->unique()->all())
            ->get()
            ->keyBy(static fn (Layout $layout): int => $layout->id);

        $candidates = $candidates->map(function (array $candidate) use ($layouts): array {
            $layoutId = $candidate['layout_id'];
            $layout = is_int($layoutId) || is_string($layoutId) ? $layouts->get($layoutId) : null;
            $candidate['layout_updated_at'] = $layout?->updated_at?->toISOString();
            $candidate['render_shape'] = $this->renderShape($candidate['pageable_type'], $layout);

            return $candidate;
        });

        $representatives = $candidates
            ->groupBy(static fn (array $candidate): string => $candidate['render_shape'])
            ->map(static fn (Collection $group): array => $group
                ->sort(static function (array $left, array $right): int {
                    $canonicalOrder = ($left['canonical'] === true ? 0 : 1) <=> ($right['canonical'] === true ? 0 : 1);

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
                    'layout_updated_at' => is_string($candidate['layout_updated_at']) ? $candidate['layout_updated_at'] : null,
                    'pageable_id' => is_numeric($candidate['pageable_id']) ? (int) $candidate['pageable_id'] : null,
                    'pageable_type' => (string) $candidate['pageable_type'],
                    'render_shape' => (string) $candidate['render_shape'],
                    'updated_at' => is_string($candidate['updated_at']) ? $candidate['updated_at'] : null,
                    'url' => (string) $candidate['url'],
                ])
                ->all(),
        );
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
