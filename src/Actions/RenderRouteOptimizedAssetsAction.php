<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Capell\FrontendOptimizer\Support\RouteRenderShapeMatcher;
use Capell\FrontendOptimizer\Support\ViteCssBundle;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static string run(string $bundle, ?string $shapeKey = null) */
final class RenderRouteOptimizedAssetsAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly Router $router,
        private readonly Request $request,
        private readonly AuthFactory $auth,
        private readonly RouteRenderShapeMatcher $matcher,
        private readonly ViteCssBundle $viteBundle,
    ) {}

    public function handle(string $bundle, ?string $shapeKey = null): string
    {
        $fallback = $this->viteBundle->blockingHtml($bundle);

        if (config('capell-frontend-optimizer.route_critical_css', false) !== true
            || $this->viteBundle->isHot()
            || $this->auth->guard()->check()
            || ! $this->request->isMethod('GET')) {
            return $fallback;
        }

        $routeName = $this->router->currentRouteName();

        if (! is_string($routeName)) {
            return $fallback;
        }

        $shape = $this->matcher->match($routeName, $bundle, $shapeKey);

        if ($shape === null) {
            return $fallback;
        }

        try {
            $assetUrl = $this->viteBundle->url($bundle);
            $profile = PrepareRenderProfileAction::run(
                scope: OptimizationScope::PageUrl,
                context: [
                    'route' => [
                        'bundle_digest' => $this->viteBundle->digest($bundle),
                        'host' => strtolower($this->request->getHost()),
                        'key' => $shape->key,
                        'name' => $shape->routeName,
                        'selection_identity' => hash('sha256', json_encode([
                            'host' => strtolower($this->request->getHost()),
                            'key' => $shape->key,
                        ], JSON_THROW_ON_ERROR)),
                        'variants' => $shape->variants,
                    ],
                ],
                assetSets: [FrontendAssetSet::make()->css(
                    handle: $shape->key,
                    path: $assetUrl,
                    loadingStrategy: AssetLoadingStrategy::Deferred,
                    slot: AssetSlot::AboveFold,
                    criticalEligible: true,
                )],
                url: $this->request->url(),
                label: $shape->key,
                criticalCssUrls: $shape->representativeUrls,
            );

            PruneStaleRouteRenderProfilesAction::run($profile);

            if (! ResolveCriticalCssArtifactStateAction::run(
                $profile->critical_css_path,
                $profile->status,
                $profile->signature,
            )->state->isDeliverable()) {
                return $fallback;
            }

            return (string) RenderProfileAssetsAction::run($profile);
        } catch (Throwable $throwable) {
            report($throwable);

            return $fallback;
        }
    }
}
