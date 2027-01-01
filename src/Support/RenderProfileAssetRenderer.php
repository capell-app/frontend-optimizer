<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Frontend\Support\Assets\StylesheetRecoveryRenderer;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Actions\WarnBlockingCriticalCssFallbackAction;
use Capell\FrontendOptimizer\Data\CriticalCssArtifactStateData;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

class RenderProfileAssetRenderer
{
    public function __construct(
        private readonly Factory $filesystems,
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly CriticalCssArtifactValidator $artifactValidator,
        private readonly CriticalCssInlineFormatter $criticalCssInlineFormatter,
        private readonly StylesheetRecoveryRenderer $stylesheetRecovery,
        private readonly DeferredStylesheetScript $deferredStylesheetScript,
    ) {}

    public function render(FrontendRenderProfile $profile): HtmlString
    {
        $html = [];
        $hasInlineCriticalCss = false;
        $criticalCssState = ResolveCriticalCssArtifactStateAction::run(
            $profile->critical_css_path,
            $profile->status,
            $profile->signature,
        );

        if ($this->profileRequiresStylesheetRecovery($profile)) {
            $html[] = $this->stylesheetRecovery->runtimeTag();
        }

        foreach ($this->resourceHintsFromProfile($profile) as $hint) {
            $html[] = $this->renderResourceHint($hint);
        }

        if ($this->shouldInlineCriticalCss($profile, $criticalCssState)) {
            $hasInlineCriticalCss = true;
            $digest = $this->artifactValidator->digest((string) $profile->critical_css_path);
            $html[] = '<style data-critical-css data-critical-css-digest="' . $this->escape((string) $digest) . '">' . $this->criticalCssContents($profile) . '</style>';
        }

        $assetHtml = [];
        $servesBlockingFallback = false;
        foreach ($this->assetsFromProfile($profile) as $asset) {
            $servesBlockingFallback = $servesBlockingFallback
                || $this->shouldBlockUntilCriticalCssExists($asset, $hasInlineCriticalCss);
            $assetHtml[] = $this->renderAsset($asset, $hasInlineCriticalCss);
        }

        if ($servesBlockingFallback && $this->profileExpectsCriticalCss($profile)) {
            WarnBlockingCriticalCssFallbackAction::run($profile, $criticalCssState);
        }

        $html = [...$html, ...$assetHtml];

        if (array_filter($assetHtml, static fn (string $tag): bool => str_contains($tag, 'data-deferred-stylesheet')) !== []) {
            $html[] = $this->deferredStylesheetScript->tag();
        }

        return new HtmlString(implode(PHP_EOL, array_filter($html, static fn (string $tag): bool => $tag !== '')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resourceHintsFromProfile(FrontendRenderProfile $profile): array
    {
        $resourceHints = $profile->signature['resource_hints'] ?? [];

        if (! is_array($resourceHints)) {
            return [];
        }

        $hints = [];

        foreach ($resourceHints as $resourceHint) {
            if (is_array($resourceHint)) {
                $hints[] = $this->stringKeyMap($resourceHint);
            }
        }

        return $hints;
    }

    /** @param array<string, mixed> $hint */
    private function renderResourceHint(array $hint): string
    {
        $rel = $this->escape($this->stringValue($hint, 'rel'));
        $href = $this->escape($this->safePublicUrl($this->stringValue($hint, 'href')));

        if ($rel === '' || $href === '') {
            return '';
        }

        $attributes = [
            'rel' => $rel,
            'href' => $href,
            'as' => $this->escape($this->stringValue($hint, 'as')),
            'type' => $this->escape($this->stringValue($hint, 'type')),
            'crossorigin' => $this->escape($this->stringValue($hint, 'crossorigin')),
            'fetchpriority' => $this->escape($this->stringValue($hint, 'fetchpriority')),
        ];

        return '<link ' . collect($attributes)
            ->filter(static fn (string $value): bool => $value !== '')
            ->map(static fn (string $value, string $key): string => sprintf('%s="%s"', $key, $value))
            ->implode(' ') . '>';
    }

    private function shouldInlineCriticalCss(
        FrontendRenderProfile $profile,
        CriticalCssArtifactStateData $state,
    ): bool {
        if (! $this->profileEnablesCriticalCss($profile->signature)) {
            return false;
        }

        if ($this->criticalCssSettings->profileDisablesCriticalCss($profile->signature)) {
            return false;
        }

        return $state->state->isDeliverable();
    }

    /** @param array<array-key, mixed> $signature */
    private function profileEnablesCriticalCss(array $signature): bool
    {
        if (config('capell-frontend-optimizer.enabled', true) !== true) {
            return false;
        }

        $criticalCss = $signature['critical_css'] ?? null;

        return ! is_array($criticalCss) || ($criticalCss['enabled'] ?? true) === true;
    }

    private function profileExpectsCriticalCss(FrontendRenderProfile $profile): bool
    {
        return $this->profileEnablesCriticalCss($profile->signature)
            && ! $this->criticalCssSettings->profileDisablesCriticalCss($profile->signature);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assetsFromProfile(FrontendRenderProfile $profile): array
    {
        $assets = $profile->signature['assets'] ?? [];

        if (! is_array($assets)) {
            return [];
        }

        $normalizedAssets = [];

        foreach ($assets as $asset) {
            if (is_array($asset)) {
                $normalizedAssets[] = $this->stringKeyMap($asset);
            }
        }

        return $normalizedAssets;
    }

    /** @param array<string, mixed> $asset */
    private function renderAsset(array $asset, bool $hasInlineCriticalCss): string
    {
        $kind = AssetKind::tryFrom($this->stringValue($asset, 'kind'));

        return match ($kind) {
            AssetKind::Css => $this->renderCss($asset, $hasInlineCriticalCss),
            AssetKind::Js => $this->renderJs($asset),
            default => '',
        };
    }

    /** @param array<string, mixed> $asset */
    private function renderCss(array $asset, bool $hasInlineCriticalCss): string
    {
        $href = $this->escape($this->safePublicUrl($this->stringValue($asset, 'path')));
        $strategy = AssetLoadingStrategy::tryFrom($this->stringValue($asset, 'loading_strategy')) ?? AssetLoadingStrategy::Deferred;
        $recoveryAttributes = ($asset['critical_eligible'] ?? false) === true
            ? $this->stylesheetRecovery->linkAttributes()
            : '';

        if ($href === '') {
            return '';
        }

        if ($this->shouldBlockUntilCriticalCssExists($asset, $hasInlineCriticalCss)) {
            return sprintf('<link rel="stylesheet" href="%s"%s>', $href, $recoveryAttributes);
        }

        return match ($strategy) {
            AssetLoadingStrategy::Critical => $hasInlineCriticalCss ? '' : sprintf('<link rel="stylesheet" href="%s"%s>', $href, $recoveryAttributes),
            AssetLoadingStrategy::Blocking => sprintf('<link rel="stylesheet" href="%s"%s>', $href, $recoveryAttributes),
            AssetLoadingStrategy::Preload => sprintf('<link rel="preload" as="style" href="%s"%s data-deferred-stylesheet><noscript><link rel="stylesheet" href="%s"></noscript>', $href, $recoveryAttributes, $href),
            AssetLoadingStrategy::Deferred,
            AssetLoadingStrategy::Lazy,
            AssetLoadingStrategy::Interaction,
            AssetLoadingStrategy::Idle => sprintf('<link rel="stylesheet" href="%s"%s media="print" data-deferred-stylesheet><noscript><link rel="stylesheet" href="%s"></noscript>', $href, $recoveryAttributes, $href),
        };
    }

    private function profileRequiresStylesheetRecovery(FrontendRenderProfile $profile): bool
    {
        if (! $this->stylesheetRecovery->enabled()) {
            return false;
        }

        return array_any($this->assetsFromProfile($profile), fn (array $asset): bool => ($asset['kind'] ?? null) === AssetKind::Css->value
            && ($asset['critical_eligible'] ?? false) === true);
    }

    /** @param array<string, mixed> $asset */
    private function shouldBlockUntilCriticalCssExists(array $asset, bool $hasInlineCriticalCss): bool
    {
        if ($hasInlineCriticalCss) {
            return false;
        }

        if (($asset['critical_eligible'] ?? false) !== true) {
            return false;
        }

        $strategy = AssetLoadingStrategy::tryFrom($this->stringValue($asset, 'loading_strategy')) ?? AssetLoadingStrategy::Deferred;

        return $strategy === AssetLoadingStrategy::Deferred;
    }

    /** @param array<string, mixed> $asset */
    private function renderJs(array $asset): string
    {
        $src = $this->escape($this->safePublicUrl($this->stringValue($asset, 'path')));
        $strategy = AssetLoadingStrategy::tryFrom($this->stringValue($asset, 'loading_strategy')) ?? AssetLoadingStrategy::Deferred;

        if ($src === '') {
            return '';
        }

        $navigateOnce = $this->stringValue($asset, 'handle') === 'frontend-optimizer:critical-css-navigation'
            ? ' data-navigate-once'
            : '';

        return match ($strategy) {
            AssetLoadingStrategy::Blocking => sprintf('<script src="%s"></script>', $src),
            AssetLoadingStrategy::Interaction => $this->renderIdleScript($src),
            AssetLoadingStrategy::Idle => $this->renderIdleScript($src),
            AssetLoadingStrategy::Lazy,
            AssetLoadingStrategy::Critical,
            AssetLoadingStrategy::Preload,
            AssetLoadingStrategy::Deferred => sprintf('<script type="module" defer src="%s"%s></script>', $src, $navigateOnce),
        };
    }

    private function renderIdleScript(string $src): string
    {
        $jsonSrc = json_encode($src, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

        if (! is_string($jsonSrc)) {
            return '';
        }

        return sprintf(
            '<script type="module">(()=>{const load=()=>import(%s);("requestIdleCallback"in window?window.requestIdleCallback(load,{timeout:1800}):window.setTimeout(load,900));})();</script>',
            $jsonSrc,
        );
    }

    private function pageHost(): string
    {
        return resolve(Request::class)->getHost();
    }

    private function safePublicUrl(string $url): string
    {
        if ($url === '' || str_starts_with($url, '//')) {
            return '';
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme === '') {
            return str_starts_with($url, '/') ? $url : '';
        }

        if (! in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowedHosts = array_filter([
            parse_url((string) config('app.url'), PHP_URL_HOST),
            parse_url((string) config('app.asset_url'), PHP_URL_HOST),
            // An installation can answer for several sites, each at a domain of its own, and a page's files come from the domain it is on.
            $this->pageHost(),
        ], static fn (mixed $allowedHost): bool => is_string($allowedHost) && $allowedHost !== '');

        return in_array($host, array_map(strtolower(...), $allowedHosts), true) ? $url : '';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private function stringKeyMap(array $values): array
    {
        $map = [];

        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $map[$key] = $value;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function stringValue(array $values, string $key): string
    {
        $value = $values[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    private function criticalCssContents(FrontendRenderProfile $profile): string
    {
        return $this->criticalCssInlineFormatter->format(
            (string) $this->filesystems->disk('local')->get((string) $profile->critical_css_path),
        );
    }
}
