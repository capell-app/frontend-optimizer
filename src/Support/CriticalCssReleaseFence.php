<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;

final class CriticalCssReleaseFence
{
    public function liveReleaseIdentity(): ?string
    {
        $configured = $this->configuredString('capell-frontend-optimizer.release.live_identity');

        if ($configured !== null) {
            return $configured;
        }

        $manifestPath = $this->configuredPath('capell-frontend-optimizer.release.live_manifest_path');

        return $this->identityFromManifest($manifestPath ?? $this->derivedLiveManifestPath());
    }

    public function workerReleaseIdentity(): ?string
    {
        return $this->configuredString('capell-frontend-optimizer.release.worker_identity')
            ?? $this->runtimeReleaseIdentity();
    }

    /**
     * Return a stable classification when a queued job can no longer produce
     * output for the live release. Null means the job is still compatible.
     */
    public function incompatibility(
        GenerateCriticalCssJob $job,
        FrontendCriticalCssArtifact $artifact,
        FrontendRenderProfile $profile,
    ): ?string {
        $liveRelease = $this->liveReleaseIdentity();

        if ($job->releaseIdentity !== null && $liveRelease === null) {
            return 'live_release_identity_unavailable';
        }

        if ($job->releaseIdentity === null) {
            return $liveRelease === null ? null : 'missing_release_identity';
        }

        if ($liveRelease !== null && ! hash_equals($liveRelease, $job->releaseIdentity)) {
            return 'release_superseded';
        }

        $workerRelease = $this->workerReleaseIdentity();

        if ($workerRelease === null) {
            return 'worker_release_identity_unavailable';
        }

        if (! hash_equals($workerRelease, $job->releaseIdentity)) {
            return 'worker_release_mismatch';
        }

        if ($job->renderProfileHash === null || $job->criticalCssArtifactHash === null) {
            return $liveRelease === null ? null : 'missing_generation_plan_identity';
        }

        if (! hash_equals($profile->hash, $job->renderProfileHash)) {
            return 'render_profile_superseded';
        }

        if (! hash_equals($artifact->hash, $job->criticalCssArtifactHash)) {
            return 'asset_plan_superseded';
        }

        $selectionKey = $profile->selection_key;

        if (! is_string($selectionKey) || $selectionKey === '') {
            return null;
        }

        $selectedProfile = FrontendRenderProfile::query()
            ->where('selection_key', $selectionKey)
            ->latest('last_selected_at')
            ->latest('id')
            ->first();

        return $selectedProfile instanceof FrontendRenderProfile
            && $selectedProfile->getKey() !== $profile->getKey()
            ? 'selected_asset_plan_superseded'
            : null;
    }

    private function runtimeReleaseIdentity(): ?string
    {
        $configured = $this->configuredString('capell-frontend-optimizer.release.identity');

        if ($configured !== null) {
            return $configured;
        }

        $manifestPath = $this->configuredPath('capell-frontend-optimizer.release.manifest_path')
            ?? base_path('.capell-release-artifact.json');

        return $this->identityFromManifest($manifestPath);
    }

    private function configuredString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function configuredPath(string $key): ?string
    {
        $value = $this->configuredString($key);

        if ($value === null) {
            return null;
        }

        return str_starts_with($value, '/') ? $value : base_path($value);
    }

    private function derivedLiveManifestPath(): string
    {
        $basePath = realpath(base_path()) ?: base_path();
        $releaseDirectory = dirname($basePath);

        if (basename($releaseDirectory) === 'releases') {
            return dirname($releaseDirectory) . '/current/.capell-release-artifact.json';
        }

        return base_path('.capell-release-artifact.json');
    }

    private function identityFromManifest(string $path): ?string
    {
        // capell-security-scan: local-stream reads the release artifact manifest in the deployment directory
        $contents = @file_get_contents($path);

        if (! is_string($contents) || $contents === '') {
            return null;
        }

        $manifest = json_decode($contents, true);
        $identity = is_array($manifest) ? ($manifest['release'] ?? null) : null;

        return is_string($identity) && trim($identity) !== '' ? trim($identity) : null;
    }
}
