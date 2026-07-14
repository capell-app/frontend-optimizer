<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Enums\PresentationLoadingStrategy;
use Capell\Frontend\Contracts\FrontendAssetManifestRenderer;
use Capell\Frontend\Data\FrontendAssetContextData;
use Capell\Frontend\Data\FrontendAssetManifestData;
use Capell\Frontend\Data\FrontendAssetRequirementData;
use Capell\Frontend\Support\Assets\DefaultFrontendAssetManifestRenderer;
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
use Illuminate\Foundation\Vite;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

final class CapellFrontendAssetManifestRenderer implements FrontendAssetManifestRenderer
{
    public function __construct(
        private readonly DefaultFrontendAssetManifestRenderer $fallbackRenderer,
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly UrlGenerator $url,
        private readonly Vite $vite,
    ) {}

    public function render(FrontendAssetManifestData $manifest, ?FrontendAssetContextData $context = null): HtmlString
    {
        if (! $context instanceof FrontendAssetContextData) {
            return $this->fallbackRenderer->render($manifest, $context);
        }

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
                assetSets: [$this->assetSet($manifest)],
                url: $url,
                resourceHints: $this->resourceHints($manifest),
                label: $this->profileLabel($context),
                criticalCssUrls: $coverage->urls,
            );

            return RenderProfileAssetsAction::run($profile);
        } catch (Throwable) {
            return $this->fallbackRenderer->render($manifest, $context);
        }
    }

    private function assetSet(FrontendAssetManifestData $manifest): FrontendAssetSet
    {
        $assetSet = FrontendAssetSet::make();

        $assetSet->js(
            handle: 'frontend-optimizer:critical-css-navigation',
            path: asset('vendor/capell-frontend-optimizer/critical-css-navigation.js'),
            loadingStrategy: AssetLoadingStrategy::Deferred,
            packageName: FrontendOptimizerServiceProvider::$packageName,
        );

        foreach ($manifest->css as $assetRequirement) {
            if (! $assetRequirement instanceof FrontendAssetRequirementData) {
                continue;
            }

            $isCriticalEligible = $this->isCriticalEligible($assetRequirement);

            $assetSet->css(
                handle: $assetRequirement->handle,
                path: $this->assetUrl($assetRequirement),
                loadingStrategy: $this->cssLoadingStrategy($assetRequirement, $isCriticalEligible),
                slot: $isCriticalEligible ? AssetSlot::AboveFold : AssetSlot::Base,
                criticalEligible: $isCriticalEligible,
                packageName: $this->packageName($assetRequirement),
            );
        }

        foreach ($manifest->js as $assetRequirement) {
            if (! $assetRequirement instanceof FrontendAssetRequirementData) {
                continue;
            }

            $assetSet->js(
                handle: $assetRequirement->handle,
                path: $this->assetUrl($assetRequirement),
                loadingStrategy: $this->jsLoadingStrategy($assetRequirement),
                packageName: $this->packageName($assetRequirement),
            );
        }

        return $assetSet;
    }

    private function isCriticalEligible(FrontendAssetRequirementData $assetRequirement): bool
    {
        $hint = $this->booleanHint($assetRequirement, ['criticalEligible', 'critical_eligible', 'frontendOptimizerCriticalEligible']);

        if ($hint !== null) {
            return $hint;
        }

        $handles = config('capell-frontend-optimizer.critical_eligible_handles', ['theme-foundation:css']);

        return is_array($handles) && in_array($assetRequirement->handle, $handles, true);
    }

    private function cssLoadingStrategy(FrontendAssetRequirementData $assetRequirement, bool $isCriticalEligible): AssetLoadingStrategy
    {
        $hint = $this->loadingStrategyHint($assetRequirement, ['frontendOptimizerLoadingStrategy', 'optimizerLoadingStrategy', 'loading_strategy']);

        if ($hint instanceof AssetLoadingStrategy) {
            return $hint;
        }

        if ($assetRequirement->loadingStrategy === PresentationLoadingStrategy::Idle) {
            return AssetLoadingStrategy::Idle;
        }

        if ($assetRequirement->loadingStrategy === PresentationLoadingStrategy::Visible) {
            return AssetLoadingStrategy::Lazy;
        }

        return $isCriticalEligible ? AssetLoadingStrategy::Deferred : AssetLoadingStrategy::Blocking;
    }

    private function jsLoadingStrategy(FrontendAssetRequirementData $assetRequirement): AssetLoadingStrategy
    {
        $hint = $this->loadingStrategyHint($assetRequirement, ['frontendOptimizerLoadingStrategy', 'optimizerLoadingStrategy', 'loading_strategy']);

        if ($hint instanceof AssetLoadingStrategy) {
            return $hint;
        }

        if ($assetRequirement->loadingStrategy === PresentationLoadingStrategy::Idle) {
            return AssetLoadingStrategy::Idle;
        }

        if ($assetRequirement->loadingStrategy === PresentationLoadingStrategy::Interaction) {
            return AssetLoadingStrategy::Interaction;
        }

        if ($assetRequirement->loadingStrategy === PresentationLoadingStrategy::Visible || $assetRequirement->async) {
            return AssetLoadingStrategy::Lazy;
        }

        if ($assetRequirement->handle === 'theme-foundation:runtime') {
            return AssetLoadingStrategy::Idle;
        }

        return AssetLoadingStrategy::Deferred;
    }

    private function assetUrl(FrontendAssetRequirementData $assetRequirement): string
    {
        if ($assetRequirement->isBuildAsset() && config('capell-frontend.asset_build_tool') === 'vite') {
            try {
                return $this->vite->asset($assetRequirement->source, $assetRequirement->buildPath);
            } catch (Throwable) {
                // Build manifests may be absent before assets are published; fall back to the public path.
            }
        }

        $path = trim(($assetRequirement->buildPath !== null ? trim($assetRequirement->buildPath, '/') . '/' : '') . ltrim($assetRequirement->source, '/'), '/');

        return asset($path);
    }

    private function packageName(FrontendAssetRequirementData $assetRequirement): ?string
    {
        $hint = $this->stringHint($assetRequirement, ['packageName', 'package_name', 'composerPackage']);

        if ($hint !== null) {
            return $hint;
        }

        if (Str::startsWith($assetRequirement->handle, 'theme-foundation:')) {
            return 'capell-app/theme-foundation';
        }

        return null;
    }

    /**
     * @return array<int, FrontendResourceHintData>
     */
    private function resourceHints(FrontendAssetManifestData $manifest): array
    {
        $hints = [];

        foreach ($manifest->preloads as $assetRequirement) {
            if (! $assetRequirement instanceof FrontendAssetRequirementData) {
                continue;
            }

            $hints[] = new FrontendResourceHintData(
                rel: $assetRequirement->kind === FrontendAssetRequirementData::KIND_MODULEPRELOAD ? 'modulepreload' : 'preload',
                href: $this->assetUrl($assetRequirement),
                as: $this->stringHint($assetRequirement, ['resourceAs', 'as']) ?? $this->preloadAs($assetRequirement),
                type: $this->stringHint($assetRequirement, ['resourceType', 'type']),
                crossorigin: $this->stringHint($assetRequirement, ['crossorigin', 'crossOrigin']),
                fetchpriority: $this->stringHint($assetRequirement, ['fetchpriority', 'fetchPriority']),
            );
        }

        return $hints;
    }

    private function preloadAs(FrontendAssetRequirementData $assetRequirement): ?string
    {
        if ($assetRequirement->kind === FrontendAssetRequirementData::KIND_MODULEPRELOAD) {
            return null;
        }

        if ($assetRequirement->isCss()) {
            return 'style';
        }

        if ($assetRequirement->isJavaScript()) {
            return 'script';
        }

        return match (strtolower(pathinfo(parse_url($assetRequirement->source, PHP_URL_PATH) ?: $assetRequirement->source, PATHINFO_EXTENSION))) {
            'avif', 'gif', 'jpg', 'jpeg', 'png', 'webp' => 'image',
            'otf', 'ttf', 'woff', 'woff2' => 'font',
            default => null,
        };
    }

    /** @param array<int, string> $keys */
    private function loadingStrategyHint(FrontendAssetRequirementData $assetRequirement, array $keys): ?AssetLoadingStrategy
    {
        $value = $this->propertyHint($assetRequirement, $keys);

        if ($value instanceof AssetLoadingStrategy) {
            return $value;
        }

        return is_string($value) ? AssetLoadingStrategy::tryFrom($value) : null;
    }

    /** @param array<int, string> $keys */
    private function booleanHint(FrontendAssetRequirementData $assetRequirement, array $keys): ?bool
    {
        $value = $this->propertyHint($assetRequirement, $keys);

        return is_bool($value) ? $value : null;
    }

    /** @param array<int, string> $keys */
    private function stringHint(FrontendAssetRequirementData $assetRequirement, array $keys): ?string
    {
        $value = $this->propertyHint($assetRequirement, $keys);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<int, string> $keys */
    private function propertyHint(FrontendAssetRequirementData $assetRequirement, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (property_exists($assetRequirement, $key)) {
                return $assetRequirement->{$key};
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function profileContext(FrontendAssetContextData $context, OptimizationScope $scope, string $url): array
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

    private function profileLabel(FrontendAssetContextData $context): ?string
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
