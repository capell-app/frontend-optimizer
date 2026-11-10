<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\FrontendOptimizer\Models\FrontendRenderProfile;

/**
 * A render profile records the hashed build assets of the release that rendered
 * it. Once a release switch removes those files from the live public path, the
 * profile (and its artifact) can never be selected by the live renderer again,
 * so it must not be reported on or revived. Selection recency cannot tell the
 * difference: any process still running an older release can re-select an
 * old-bundle profile after the switch.
 */
final class RetiredBuildAssetDetector
{
    private const string BuildPrefix = '/build/assets/';

    private ?bool $servesLocalBuildAssets = null;

    public function isRetired(FrontendRenderProfile $profile): bool
    {
        $assets = data_get($profile->signature, 'assets');

        if (! is_array($assets) || ! $this->releaseServesLocalBuildAssets()) {
            return false;
        }

        foreach ($assets as $asset) {
            $path = is_array($asset) ? ($asset['path'] ?? null) : null;

            if (! is_string($path)) {
                continue;
            }

            $urlPath = parse_url($path, PHP_URL_PATH);

            if (! is_string($urlPath) || ! str_starts_with($urlPath, self::BuildPrefix)) {
                continue;
            }

            if (! is_file(public_path(ltrim($urlPath, '/')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A release whose build assets live on a CDN has nothing under
     * public/build/assets, so a missing file proves nothing about retirement.
     */
    private function releaseServesLocalBuildAssets(): bool
    {
        if ($this->servesLocalBuildAssets === null) {
            $files = glob(public_path('build/assets/*'));
            $this->servesLocalBuildAssets = is_array($files) && $files !== [];
        }

        return $this->servesLocalBuildAssets;
    }
}
