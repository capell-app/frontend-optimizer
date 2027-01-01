<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssArtifactData;
use Capell\FrontendOptimizer\Data\FrontendAssetDefinitionData;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Illuminate\Support\Arr;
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
            'context' => $this->normalizeContentContext($context),
            'critical_css' => $this->criticalCssSettings->signature(),
            'scope' => $scope->value,
            'urls' => $normalizedUrls,
        ];
        // One set of styles per layout: its first page is where they are captured, not what they are for.
        $identity = $scope === OptimizationScope::Layout ? Arr::except($signature, 'urls') : $signature;
        $encodedSignature = json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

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

    /**
     * Artifact identities must change with rendered content inputs, never with
     * persistence timestamps that may move while the content remains identical.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function normalizeContentContext(array $context): array
    {
        $content = [];

        foreach ($context as $key => $value) {
            if (in_array($key, ['site', 'layout', 'page', 'theme'], true) && is_array($value)) {
                unset($value['updated_at']);
            }

            $content[$key] = $value;
        }

        /** @var array<string, mixed> $normalized */
        $normalized = $this->normalize($content);

        return $normalized;
    }
}
