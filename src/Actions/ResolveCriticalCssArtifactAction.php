<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssArtifactData;
use Capell\FrontendOptimizer\Data\FrontendAssetDefinitionData;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static CriticalCssArtifactData run(OptimizationScope $scope, array<string, mixed> $context, array<int, FrontendAssetSet> $assetSets, array<int, string> $urls, ?string $label = null)
 */
final class ResolveCriticalCssArtifactAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CriticalCssSettings $criticalCssSettings) {}

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, FrontendAssetSet>  $assetSets
     * @param  array<int, string>  $urls
     */
    public function handle(
        OptimizationScope $scope,
        array $context,
        array $assetSets,
        array $urls,
        ?string $label = null,
    ): CriticalCssArtifactData {
        $stylesheets = collect($assetSets)
            ->reduce(
                static fn (FrontendAssetSet $carry, FrontendAssetSet $assetSet): FrontendAssetSet => $carry->merge($assetSet),
                FrontendAssetSet::make(),
            )
            ->all()
            ->filter(static fn (FrontendAssetDefinitionData $asset): bool => $asset->kind === AssetKind::Css)
            ->map(static fn (FrontendAssetDefinitionData $asset): array => $asset->signature())
            ->values()
            ->all();

        $normalizedUrls = collect($urls)
            ->map(static function (string $url): string {
                $parts = parse_url($url);

                if (! is_array($parts) || ! is_string($parts['scheme'] ?? null) || ! is_string($parts['host'] ?? null)) {
                    return '';
                }

                $port = isset($parts['port']) ? ':' . $parts['port'] : '';
                $path = is_string($parts['path'] ?? null) && $parts['path'] !== '/' ? rtrim($parts['path'], '/') : '';

                return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . $port . $path;
            })
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $signature = [
            'assets' => $stylesheets,
            'context' => $this->normalize($context),
            'critical_css' => $this->criticalCssSettings->signature(),
            'scope' => $scope->value,
            'urls' => $normalizedUrls,
        ];
        $encodedSignature = json_encode($signature, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return new CriticalCssArtifactData(
            hash: hash('sha256', $encodedSignature),
            scope: $scope,
            signature: $signature,
            label: $label,
        );
    }

    private function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];

        foreach ($value as $key => $entry) {
            $normalized[$key] = $this->normalize($entry);
        }

        if (! array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }
}
