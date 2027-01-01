<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Enums\Rendering\FrontendResourceKind;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\RenderedFrontendResourcesData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Actions\PrepareRenderProfileAction;
use Capell\FrontendOptimizer\Actions\RenderProfileAssetsAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssCoverageAction;
use Capell\FrontendOptimizer\Actions\ResolveOptimizationScopeAction;
use Capell\FrontendOptimizer\Contracts\OptimizingFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Arr;
use Throwable;

final class CapellFrontendResourcePlanRenderer implements FrontendResourcePlanRenderer, OptimizingFrontendResourcePlanRenderer
{
    public function __construct(
        private readonly DefaultFrontendResourcePlanRenderer $fallbackRenderer,
        private readonly CanonicalPageUrlMatcher $canonicalPageUrlMatcher,
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly ViteCssBundle $viteBundle,
    ) {}

    public function render(FrontendResourcePlanData $plan, FrontendResourceContextData $context): RenderedFrontendResourcesData
    {
        $fallback = $this->fallbackRenderer->render($plan, $context);

        if (! $context->page instanceof Model) {
            return $fallback;
        }

        if ($this->pageIsExplicitlyInaccessible($context->page)) {
            return $fallback;
        }

        // `npm run dev` serves the files from its own address, which a render profile leaves out.
        if ($this->viteBundle->isHot()) {
            return $fallback;
        }

        try {
            // This renderer is a singleton, while Core binds UrlGenerator to an
            // instance built from the request current when it is resolved. A
            // generator captured at construction kept the first request's URL,
            // so every later page rendered in the same process (the HTML cache
            // refresh renders hundreds) failed the canonical match and silently
            // fell back to the blocking stylesheet without critical CSS.
            $currentUrl = resolve(UrlGenerator::class)->current();

            if (! $this->canonicalPageUrlMatcher->matches($context->page, $currentUrl)) {
                return $fallback;
            }

            $scope = ResolveOptimizationScopeAction::run(
                layoutScope: $this->modelScope($context->layout),
                siteScope: $this->modelScope($context->site) ?? $this->criticalCssSettings->scope(),
                pageScope: $this->modelScope($context->page),
            );
            $switchedOff = $this->criticalCssIsSwitchedOff($context->page);

            if ($switchedOff) {
                // A wider group is shared with pages that keep their first-screen styles.
                $scope = OptimizationScope::PageUrl;
            }

            $coverage = ResolveCriticalCssCoverageAction::run($context, $scope, $currentUrl);
            $profileContext = $this->profileContext($context, $scope, $currentUrl);

            if ($switchedOff) {
                $profileContext['meta'] = ['frontend_optimizer' => ['disable_critical_css' => true]];
            }

            $profileContext['critical_css_coverage'] = $coverage->fingerprint;
            $profileContext['frontend_resource_plan'] = $plan->fingerprint;

            $profile = PrepareRenderProfileAction::run(
                scope: $scope,
                context: $profileContext,
                assetSets: [$this->assetSet($plan)],
                url: $currentUrl,
                label: $this->profileLabel($context),
                criticalCssUrls: $coverage->urls,
            );
            $supplemental = $this->fallbackRenderer->render(new FrontendResourcePlanData(
                headResources: array_values(array_filter(
                    $plan->headResources,
                    static fn (ResolvedFrontendResourceData $resource): bool => $resource->url === null,
                )),
                bodyEndResources: [],
                lazyActivationGraphs: [],
                hints: $plan->hints,
                aliases: [],
                diagnostics: [],
                cspOrigins: [],
                fingerprint: $plan->fingerprint,
            ), $context);

            return new RenderedFrontendResourcesData(
                headHtml: implode(PHP_EOL, array_filter([
                    $supplemental->headHtml,
                    (string) RenderProfileAssetsAction::run($profile),
                ])),
                bodyEndHtml: $fallback->bodyEndHtml,
                lazyRuntimePayload: $fallback->lazyRuntimePayload,
            );
        } catch (Throwable $throwable) {
            report($throwable);

            return $fallback;
        }
    }

    private function assetSet(FrontendResourcePlanData $plan): FrontendAssetSet
    {
        $assetSet = FrontendAssetSet::make()->js(
            handle: 'capell-app/frontend-optimizer:critical-css-navigation',
            path: '/vendor/capell-frontend-optimizer/critical-css-navigation.js',
            loadingStrategy: AssetLoadingStrategy::Deferred,
            packageName: FrontendOptimizerServiceProvider::$packageName,
        );

        foreach ($plan->headResources as $resource) {
            if (! $resource instanceof ResolvedFrontendResourceData || $resource->url === null) {
                continue;
            }

            if ($resource->kind === FrontendResourceKind::Style) {
                $assetSet->css(
                    handle: $resource->handle,
                    path: $resource->url,
                    loadingStrategy: $resource->criticalCssEligible ? AssetLoadingStrategy::Deferred : AssetLoadingStrategy::Blocking,
                    slot: $resource->criticalCssEligible ? AssetSlot::AboveFold : AssetSlot::Base,
                    criticalEligible: $resource->criticalCssEligible,
                    packageName: $resource->package,
                );
            } elseif ($resource->kind->isScript()) {
                $assetSet->js(
                    handle: $resource->handle,
                    path: $resource->url,
                    loadingStrategy: $resource->async ? AssetLoadingStrategy::Lazy : AssetLoadingStrategy::Deferred,
                    packageName: $resource->package,
                );
            }
        }

        return $assetSet;
    }

    /** @return array<string, mixed> */
    private function profileContext(FrontendResourceContextData $context, OptimizationScope $scope, string $url): array
    {
        $profileContext = [
            'site' => ['id' => $context->site?->getKey(), 'updated_at' => $this->modelUpdatedAt($context->site)],
            'layout' => ['id' => $context->layout?->getKey(), 'key' => $context->layout?->key, 'updated_at' => $this->modelUpdatedAt($context->layout)],
            'page' => ['id' => $context->page?->getKey(), 'type' => $context->page?->getMorphClass(), 'updated_at' => $this->modelUpdatedAt($context->page)],
            'theme' => ['id' => $context->theme?->getKey(), 'key' => $context->theme?->key, 'updated_at' => $this->modelUpdatedAt($context->theme)],
        ];

        $page = $context->page;

        if ($page instanceof Model && method_exists($page, 'getBlueprint')) {
            $blueprint = $page->getBlueprint();

            $profileContext['page_type_meta'] = $blueprint->meta;
        }

        if ($scope === OptimizationScope::Site) {
            return Arr::only($profileContext, ['site', 'theme']);
        }

        if ($scope === OptimizationScope::Layout) {
            return Arr::only($profileContext, ['site', 'layout', 'theme']);
        }

        if ($scope === OptimizationScope::PageUrl) {
            $profileContext['url'] = $url;
        }

        return $profileContext;
    }

    private function modelScope(mixed $model): ?OptimizationScope
    {
        if (! $model instanceof Model) {
            return null;
        }

        $scope = data_get($model->getAttribute('meta'), 'frontend_optimizer.profile_scope');

        return is_string($scope) ? OptimizationScope::tryFrom($scope) : null;
    }

    /** Switched off for the page type, or for the page itself in a release that still offered that. */
    private function criticalCssIsSwitchedOff(Model $page): bool
    {
        $switch = 'frontend_optimizer.disable_critical_css';

        if (data_get($page->getAttribute('meta'), $switch) === true) {
            return true;
        }

        return method_exists($page, 'getBlueprint') && data_get($page->getBlueprint()->meta, $switch) === true;
    }

    private function pageIsExplicitlyInaccessible(Model $page): bool
    {
        if (! method_exists($page, 'getBlueprint')) {
            return false;
        }

        return data_get($page->getBlueprint()->meta, 'accessible') === false;
    }

    private function modelUpdatedAt(mixed $model): ?string
    {
        if (! $model instanceof Model) {
            return null;
        }

        $updatedAt = $model->getAttribute('updated_at');

        return $updatedAt instanceof CarbonInterface ? $updatedAt->toISOString() : null;
    }

    private function profileLabel(FrontendResourceContextData $context): ?string
    {
        $layoutKey = $context->layout?->key;
        $themeKey = $context->theme?->key;

        if (! is_string($layoutKey) || $layoutKey === '') {
            return null;
        }

        return is_string($themeKey) && $themeKey !== '' ? $layoutKey . ' / ' . $themeKey : $layoutKey;
    }
}
