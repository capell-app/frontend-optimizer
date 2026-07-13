<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Models\SiteDomain;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

class PlaywrightCriticalCssGenerator implements CriticalCssGenerator
{
    public function __construct(
        private readonly Factory $filesystems,
        private readonly CriticalCssSettings $criticalCssSettings,
    ) {}

    public function generate(FrontendRenderProfile $profile, string $url): string
    {
        $target = $this->resolveSafeTarget($url);
        $criticalCssPath = $this->criticalCssPath($profile);
        $payloadPath = $this->payloadPath($profile);
        /** @var FilesystemAdapter $localDisk */
        $localDisk = $this->filesystems->disk('local');

        $localDisk->put($payloadPath, json_encode([
            'eligible_stylesheet_paths' => $this->eligibleStylesheetPaths($profile),
            'manifest' => $profile->manifest,
            'max_inline_css_bytes' => $this->criticalCssSettings->maxInlineCssBytes(),
            'profile_hash' => $profile->hash,
            'render_options' => [
                'extra_fold_pixels' => $this->criticalCssSettings->extraFoldPixels(),
                'fold_multiplier' => $this->criticalCssSettings->foldMultiplier(),
                'wait_strategy' => $this->criticalCssSettings->playwrightWaitStrategy(),
            ],
            'url' => $target['url'],
            'target_address' => $target['address'],
            'target_host' => $target['host'],
            'viewports' => $this->criticalCssSettings->viewports(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $process = new Process([
            config('capell-frontend-optimizer.playwright.node_binary', 'node'),
            config('capell-frontend-optimizer.playwright.script'),
            $localDisk->path($payloadPath),
            $localDisk->path($criticalCssPath),
        ]);
        $process->setTimeout((float) $this->criticalCssSettings->playwrightTimeout());
        $process->run();

        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput() . PHP_EOL . $process->getOutput());

            throw new RuntimeException($message !== '' ? $message : 'Playwright critical CSS generation failed.');
        }

        throw_unless($localDisk->exists($criticalCssPath), RuntimeException::class, 'Playwright critical CSS generation did not create an output file.');

        return $criticalCssPath;
    }

    private function criticalCssPath(FrontendRenderProfile $profile): string
    {
        $directory = trim($this->configString('capell-frontend-optimizer.paths.critical_css', 'capell/frontend-optimizer/critical-css'), '/');

        return sprintf('%s/%s.css', $directory, $profile->hash);
    }

    /** @return array{url: string, host: string, address: string} */
    private function resolveSafeTarget(string $url): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : null;
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? strtolower($parts['host']) : null;

        throw_if(
            ! in_array($scheme, ['https', 'http'], true)
            || $host === null
            || $host === ''
            || ! $this->isRegisteredSiteDomain($host, $scheme),
            InvalidArgumentException::class,
            'Critical CSS generation target is not an enabled registered site domain.',
        );

        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = $records === false ? [] : array_values(array_unique(array_filter(array_map(
            static fn (array $record): ?string => is_string($record['ip'] ?? null)
                ? $record['ip']
                : (is_string($record['ipv6'] ?? null) ? $record['ipv6'] : null),
            $records,
        ))));

        throw_if($addresses === [] || collect($addresses)->contains(fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false), InvalidArgumentException::class, 'Critical CSS generation target is not allowed.');

        return ['url' => $url, 'host' => $host, 'address' => $addresses[0]];
    }

    private function isRegisteredSiteDomain(string $host, string $scheme): bool
    {
        $query = SiteDomain::query()
            ->where('scheme', $scheme)
            ->where('status', true);
        $appUrl = config('app.url');
        $appHost = parse_url(is_string($appUrl) ? $appUrl : '', PHP_URL_HOST);

        return $query
            ->where(function (Builder $query) use ($appHost, $host): void {
                $query->where('domain', $host);

                if ($appHost === $host) {
                    $query->orWhereNull('domain');
                }
            })
            ->exists();
    }

    private function configString(string $key, string $default): string
    {
        $value = config($key, $default);

        return is_string($value) ? $value : $default;
    }

    private function payloadPath(FrontendRenderProfile $profile): string
    {
        return sprintf('capell/frontend-optimizer/payloads/%s.json', $profile->hash);
    }

    /** @return array<int, string> */
    private function eligibleStylesheetPaths(FrontendRenderProfile $profile): array
    {
        $assets = $profile->signature['assets'] ?? [];

        if (! is_array($assets)) {
            return [];
        }

        return collect($assets)
            ->filter(static fn (mixed $asset): bool => is_array($asset))
            ->filter(fn (array $asset): bool => $this->isCriticalEligibleStylesheet($asset))
            ->map(static fn (array $asset): string => is_string($asset['path'] ?? null) ? $asset['path'] : '')
            ->filter(static fn (string $path): bool => $path !== '')
            ->values()
            ->all();
    }

    /** @param array<string, mixed> $asset */
    private function isCriticalEligibleStylesheet(array $asset): bool
    {
        if (AssetKind::tryFrom((string) ($asset['kind'] ?? '')) !== AssetKind::Css) {
            return false;
        }

        if (($asset['critical_eligible'] ?? false) === true) {
            return true;
        }

        $slot = AssetSlot::tryFrom((string) ($asset['slot'] ?? ''));
        $strategy = AssetLoadingStrategy::tryFrom((string) ($asset['loading_strategy'] ?? ''));

        if (in_array($slot, [AssetSlot::Base, AssetSlot::Head, AssetSlot::AboveFold], true)) {
            return ! in_array($strategy, [AssetLoadingStrategy::Lazy, AssetLoadingStrategy::Idle, AssetLoadingStrategy::Interaction], true);
        }

        return in_array($strategy, [AssetLoadingStrategy::Critical, AssetLoadingStrategy::Blocking, AssetLoadingStrategy::Preload], true);
    }
}
