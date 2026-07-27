<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssArtifactStateData;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Support\CriticalCssArtifactValidator;
use Capell\FrontendOptimizer\Support\CriticalCssInlineFormatter;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemAdapter;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static CriticalCssArtifactStateData run(?string $criticalCssPath, string $status, array<array-key, mixed> $signature)
 */
final class ResolveCriticalCssArtifactStateAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly Factory $filesystems,
        private readonly CriticalCssArtifactValidator $artifactValidator,
        private readonly CriticalCssInlineFormatter $criticalCssInlineFormatter,
        private readonly CriticalCssSettings $criticalCssSettings,
    ) {}

    /** @param array<array-key, mixed> $signature */
    public function handle(?string $criticalCssPath, string $status, array $signature): CriticalCssArtifactStateData
    {
        $maxBytes = $this->maxInlineCssBytes($signature);

        /** @var FilesystemAdapter $disk */
        $disk = $this->filesystems->disk('local');

        if (! is_string($criticalCssPath) || $criticalCssPath === '' || ! $disk->exists($criticalCssPath)) {
            return new CriticalCssArtifactStateData(CriticalCssArtifactState::Missing, null, $maxBytes);
        }

        $css = $disk->get($criticalCssPath);

        if (! is_string($css)) {
            return new CriticalCssArtifactStateData(CriticalCssArtifactState::Stale, null, $maxBytes);
        }

        $bytes = strlen($this->criticalCssInlineFormatter->format($css));

        if ($bytes > $maxBytes) {
            return new CriticalCssArtifactStateData(CriticalCssArtifactState::Oversize, $bytes, $maxBytes);
        }

        if ($status !== OptimizationStatus::Generated->value
            || ! $this->artifactValidator->validates($criticalCssPath, $this->expectedStylesheetPaths($signature))) {
            return new CriticalCssArtifactStateData(CriticalCssArtifactState::Stale, $bytes, $maxBytes);
        }

        return new CriticalCssArtifactStateData(
            $this->artifactValidator->isTruncated($criticalCssPath)
                ? CriticalCssArtifactState::Truncated
                : CriticalCssArtifactState::Exists,
            $bytes,
            $maxBytes,
        );
    }

    /**
     * @param  array<array-key, mixed>  $signature
     * @return list<string>
     */
    private function expectedStylesheetPaths(array $signature): array
    {
        $assets = $signature['assets'] ?? [];

        return array_values(collect(is_array($assets) ? $assets : [])
            ->filter(static fn (mixed $asset): bool => is_array($asset)
                && ($asset['kind'] ?? null) === AssetKind::Css->value)
            ->filter(static function (array $asset): bool {
                if (($asset['critical_eligible'] ?? false) === true) {
                    return true;
                }

                $slot = is_string($asset['slot'] ?? null) ? AssetSlot::tryFrom($asset['slot']) : null;
                $strategy = is_string($asset['loading_strategy'] ?? null) ? AssetLoadingStrategy::tryFrom($asset['loading_strategy']) : null;

                return in_array($slot, [AssetSlot::Base, AssetSlot::Head, AssetSlot::AboveFold], true)
                    && ! in_array($strategy, [AssetLoadingStrategy::Lazy, AssetLoadingStrategy::Idle, AssetLoadingStrategy::Interaction], true);
            })
            ->map(static fn (array $asset): string => is_string($asset['path'] ?? null) ? $asset['path'] : '')
            ->filter(static fn (string $path): bool => $path !== '')
            ->values()
            ->all());
    }

    /** @param array<array-key, mixed> $signature */
    private function maxInlineCssBytes(array $signature): int
    {
        $configured = data_get($signature, 'critical_css.max_inline_css_bytes');
        $validated = filter_var($configured, FILTER_VALIDATE_INT);

        return max(1, $validated === false ? $this->criticalCssSettings->maxInlineCssBytes() : $validated);
    }
}
