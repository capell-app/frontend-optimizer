<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Data\Assets\FrontendResourceHintData as CoreFrontendResourceHintData;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\RenderedFrontendResourcesData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Data\FrontendResourceContextData;
use Capell\Frontend\Enums\FrontendResourceKind;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Actions\PrepareRenderProfileAction;
use Capell\FrontendOptimizer\Actions\RenderProfileAssetsAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssCoverageAction;
use Capell\FrontendOptimizer\Actions\ResolveOptimizationScopeAction;
use Capell\FrontendOptimizer\Data\FrontendResourceHintData;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Arr;
use Throwable;

final class CapellFrontendAssetManifestRenderer implements FrontendResourcePlanRenderer
{
    public function __construct(
        private readonly DefaultFrontendResourcePlanRenderer $fallbackRenderer,
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly UrlGenerator $url,
    ) {}

    public function render(FrontendResourcePlanData $plan, FrontendResourceContextData $context): RenderedFrontendResourcesData
    {
        try {
            $scope = ResolveOptimizationScopeAction::run(
                layoutScope: $this->modelScope($context->layout),
                siteScope: $this->modelScope($context->site) ?? $this->criticalCssSettings->scope(),
                pageScope: $this->modelScope($context->page),
            );
            $url = $this->url->current();
            $coverage = ResolveCriticalCssCoverageAction::run($context, $scope, $url);
            $profileContext = $this->profileContext($context, $scope, $url);
            $profileContext['critical_css_coverage'] = $coverage->fingerprint;

            $profile = PrepareRenderProfileAction::run(
                scope: $scope,
                context: $profileContext,
                assetSets: [$this->assetSet($plan)],
                url: $url,
                resourceHints: $this->resourceHints($plan),
                label: $this->profileLabel($context),
                criticalCssUrls: $coverage->urls,
            );

            $fallback = $this->fallbackRenderer->render($plan, $context);
            $inlineHead = $this->fallbackRenderer->render($this->inlineHeadPlan($plan), $context)->headHtml;

            return new RenderedFrontendResourcesData(
                headHtml: implode(PHP_EOL, array_filter([
                    RenderProfileAssetsAction::run($profile)->toHtml(),
                    $inlineHead,
                ])),
                bodyEndHtml: $fallback->bodyEndHtml,
                lazyRuntimePayload: $fallback->lazyRuntimePayload,
            );
        } catch (Throwable) {
            return $this->fallbackRenderer->render($plan, $context);
        }
    }

    private function assetSet(FrontendResourcePlanData $plan): FrontendAssetSet
    {
        $assetSet = FrontendAssetSet::make();

        $assetSet->js(
            handle: 'frontend-optimizer:critical-css-navigation',
            path: '/vendor/capell-frontend-optimizer/critical-css-navigation.js',
            loadingStrategy: AssetLoadingStrategy::Deferred,
            packageName: FrontendOptimizerServiceProvider::$packageName,
        );

        foreach ($plan->headResources as $resource) {
            if (! $resource instanceof ResolvedFrontendResourceData || ! is_string($resource->url)) {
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
            } elseif (in_array($resource->kind, [FrontendResourceKind::ModuleScript, FrontendResourceKind::ClassicScript], true)) {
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

    private function inlineHeadPlan(FrontendResourcePlanData $plan): FrontendResourcePlanData
    {
        return new FrontendResourcePlanData(
            headResources: array_values(array_filter(
                $plan->headResources,
                static fn (ResolvedFrontendResourceData $resource): bool => $resource->url === null,
            )),
            bodyEndResources: [],
            lazyActivationGraphs: [],
            hints: [],
            aliases: [],
            diagnostics: [],
            cspOrigins: [],
            fingerprint: $plan->fingerprint,
        );
    }

    /**
     * @return array<int, FrontendResourceHintData>
     */
    private function resourceHints(FrontendResourcePlanData $plan): array
    {
        $hints = [];

        foreach ($plan->hints as $hint) {
            if (! $hint instanceof CoreFrontendResourceHintData) {
                continue;
            }

            $hints[] = new FrontendResourceHintData(
                rel: $hint->kind->value,
                href: $hint->href,
                as: $hint->as?->value,
                type: $hint->mimeType,
                crossorigin: $hint->crossOrigin?->value,
                fetchpriority: $hint->fetchPriority?->value,
            );
        }

        return $hints;
    }

    /** @return array<string, mixed> */
    private function profileContext(FrontendResourceContextData $context, OptimizationScope $scope, string $url): array
    {
        $profileContext = [
            'site' => [
                'id' => $context->site?->getKey(),
                'updated_at' => $context->site?->updated_at?->toISOString(),
            ],
            'layout' => [
                'id' => $context->layout?->getKey(),
                'key' => $context->layout?->key,
                'updated_at' => $context->layout?->updated_at?->toISOString(),
            ],
            'page' => [
                'id' => $context->page?->getKey(),
                'type' => $context->page?->getMorphClass(),
                'updated_at' => $context->page?->updated_at?->toISOString(),
            ],
            'theme' => [
                'id' => $context->theme?->getKey(),
                'key' => $context->theme?->key,
                'updated_at' => $context->theme?->updated_at?->toISOString(),
            ],
        ];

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

    private function profileLabel(FrontendResourceContextData $context): ?string
    {
        $layoutKey = $context->layout?->key;
        $themeKey = $context->theme?->key;

        if (! is_string($layoutKey) || $layoutKey === '') {
            return null;
        }

        if (! is_string($themeKey) || $themeKey === '') {
            return $layoutKey;
        }

        return $layoutKey . ' / ' . $themeKey;
    }
}
