<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Http\PublicAddressPolicy;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Exceptions\UnreachableCriticalCssTargetException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

class PlaywrightCriticalCssGenerator implements CriticalCssGenerator
{
    /**
     * Exit code the generator script uses for targets that can never be
     * captured. Kept in sync with resources/js/generate-critical-css.mjs.
     */
    private const int UNREACHABLE_TARGET_EXIT_CODE = 65;

    private readonly CriticalCssGeneratorWorker $worker;

    public function __construct(
        private readonly Factory $filesystems,
        private readonly CriticalCssSettings $criticalCssSettings,
        private readonly CriticalCssInlineFormatter $criticalCssInlineFormatter,
        ?CriticalCssGeneratorWorker $worker = null,
    ) {
        $this->worker = $worker ?? new CriticalCssGeneratorWorker;
    }

    public function generate(FrontendCriticalCssArtifact $artifact): string
    {
        $captureConcurrency = $this->criticalCssSettings->captureConcurrency();
        $targets = collect($artifact->coverageUrls())
            ->map(fn (string $url): array => $this->resolveSafeTarget($url))
            ->values()
            ->all();
        $assetOrigins = $this->safeAssetOrigins();
        throw_if($targets === [], InvalidArgumentException::class, 'Critical CSS generation requires at least one public target URL.');

        $criticalCssPath = $this->criticalCssPath($artifact);
        $payloadPath = $this->payloadPath($artifact);
        /** @var FilesystemAdapter $localDisk */
        $localDisk = $this->filesystems->disk('local');

        $localDisk->put($payloadPath, json_encode([
            'capture_concurrency' => $captureConcurrency,
            'color_schemes' => ['light', 'dark'],
            'asset_origins' => $assetOrigins,
            'blocked_request_paths' => $this->blockedRequestPaths(),
            'eligible_stylesheet_paths' => $this->eligibleStylesheetPaths($artifact),
            'ignore_https_errors' => config('capell-frontend-optimizer.playwright.allow_private_network_targets') === true,
            'inline_css_overhead_bytes' => strlen($this->criticalCssInlineFormatter->format('')),
            'max_inline_css_bytes' => $this->criticalCssSettings->maxInlineCssBytes(),
            'profile_hash' => $artifact->hash,
            'render_options' => [
                'extra_fold_pixels' => $this->criticalCssSettings->extraFoldPixels(),
                'fold_multiplier' => $this->criticalCssSettings->foldMultiplier(),
                'navigation_timeout_seconds' => $this->criticalCssSettings->playwrightNavigationTimeout(),
                'wait_strategy' => $this->criticalCssSettings->playwrightWaitStrategy(),
            ],
            'targets' => $targets,
            'viewports' => $this->criticalCssSettings->viewports(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $configuredNodeBinary = config('capell-frontend-optimizer.playwright.node_binary', 'node');
        $nodeBinary = is_string($configuredNodeBinary) && $configuredNodeBinary !== ''
            ? $configuredNodeBinary
            : 'node';
        // Room for every capture wave to use each navigation attempt and its backoff, so
        // the generator's own retry runs before the process is killed.
        $timeoutSeconds = (float) $this->criticalCssSettings->generationRunSeconds(count($targets));
        $startedAt = microtime(true);

        if ($this->usesWorker()) {
            $result = $this->worker->run(
                [$nodeBinary, $this->scriptPath()],
                [
                    ...$this->playwrightEnvironment() ?? [],
                    'CAPELL_FRONTEND_OPTIMIZER_WORKER_IDLE_SECONDS' => (string) $this->workerIdleSeconds(),
                ],
                $localDisk->path($payloadPath),
                $localDisk->path($criticalCssPath),
                $timeoutSeconds,
                $this->workerMaxJobs(),
            );

            if (! $result->workerExited) {
                if (! $result->successful) {
                    $message = $result->message !== '' ? $result->message : 'Playwright critical CSS generation failed.';

                    throw_if($result->unreachable, UnreachableCriticalCssTargetException::class, $message);

                    throw new RuntimeException($message);
                }

                return $this->validatedOutput($artifact, $localDisk, $criticalCssPath);
            }

            // The worker ended without answering (it crashed, or idled out as the job
            // arrived). A single run in the time that is left settles this artifact.
            Log::warning('The critical CSS generator worker ended without answering; running this artifact once on its own.', [
                'reason' => $result->message === '' ? 'It printed nothing.' : resolve(CriticalCssFailureRedactor::class)->redact($result->message),
            ]);
            $timeoutSeconds = max(1.0, $timeoutSeconds - (microtime(true) - $startedAt));
        }

        $process = new Process(
            [
                $nodeBinary,
                $this->scriptPath(),
                $localDisk->path($payloadPath),
                $localDisk->path($criticalCssPath),
            ],
            env: $this->playwrightEnvironment(),
        );
        $process->setTimeout($timeoutSeconds);
        $process->run();

        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput() . PHP_EOL . $process->getOutput());
            $message = $message !== '' ? $message : 'Playwright critical CSS generation failed.';

            throw_if(
                $process->getExitCode() === self::UNREACHABLE_TARGET_EXIT_CODE,
                UnreachableCriticalCssTargetException::class,
                $message,
            );

            throw new RuntimeException($message);
        }

        return $this->validatedOutput($artifact, $localDisk, $criticalCssPath);
    }

    /**
     * Called between queue jobs: collects a worker that idled out, so no defunct
     * process outlives it.
     */
    public function reapIdleWorker(): void
    {
        $this->worker->reap();
    }

    /** @return array{url: string, host: string, address: string, request_url?: string, headers?: array<string, string>} */
    public function resolveSafeTarget(string $url): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : null;
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? strtolower($parts['host']) : null;
        $siteDomain = $host !== null ? $this->registeredSiteDomain($host) : null;

        throw_if(
            ! in_array($scheme, ['https', 'http'], true)
            || $host === null
            || $host === ''
            || ! $siteDomain instanceof SiteDomain,
            InvalidArgumentException::class,
            'Critical CSS generation target is not an enabled registered site domain.',
        );

        $privateTargetsAllowed = config('capell-frontend-optimizer.playwright.allow_private_network_targets') === true;
        $configuredAddress = $privateTargetsAllowed
            ? config('capell-frontend-optimizer.playwright.private_target_address')
            : null;
        $resolvedConfiguredAddress = is_string($configuredAddress) && $configuredAddress !== ''
            ? gethostbyname($configuredAddress)
            : null;
        $records = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [['ip' => $host]]
            : dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = $records === false ? [] : array_values(array_unique(array_filter(array_map(
            static fn (array $record): ?string => is_string($record['ip'] ?? null)
                ? $record['ip']
                : (is_string($record['ipv6'] ?? null) ? $record['ipv6'] : null),
            $records,
        ))));

        if ($privateTargetsAllowed && is_string($resolvedConfiguredAddress) && filter_var($resolvedConfiguredAddress, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$resolvedConfiguredAddress];
        }

        throw_if(
            $addresses === [] || (! $privateTargetsAllowed && ! resolve(PublicAddressPolicy::class)->allPublic($addresses)),
            InvalidArgumentException::class,
            'Critical CSS generation target is not allowed.',
        );

        $targetUrl = $url;
        $configuredScheme = config('capell-frontend-optimizer.playwright.private_target_scheme');

        if ($privateTargetsAllowed && in_array($configuredScheme, ['http', 'https'], true)) {
            $targetUrl = preg_replace('/^https?:/i', $configuredScheme . ':', $url) ?? $url;
        }

        $configuredHeaders = $this->configuredTargetHeaders();
        $target = ['url' => $targetUrl, 'host' => $host, 'address' => $addresses[0]];

        if ($configuredHeaders !== []) {
            $target['headers'] = $configuredHeaders;
        }

        $privateRequestOrigin = resolve(PrivateRequestOrigin::class)->value();

        if (is_string($privateRequestOrigin) && $privateRequestOrigin !== '') {
            $privateParts = parse_url($privateRequestOrigin);
            $privateScheme = is_array($privateParts) ? ($privateParts['scheme'] ?? null) : null;
            $privateHost = is_array($privateParts) ? ($privateParts['host'] ?? null) : null;

            throw_unless(
                $privateScheme === 'http'
                && in_array($privateHost, ['127.0.0.1', 'localhost'], true)
                && is_int($privateParts['port'] ?? null),
                InvalidArgumentException::class,
                'Critical CSS private request origin must be an HTTP loopback origin with an explicit port.',
            );

            $targetParts = parse_url($url);
            $path = is_array($targetParts) && is_string($targetParts['path'] ?? null) ? $targetParts['path'] : '/';
            $query = is_array($targetParts) && is_string($targetParts['query'] ?? null) ? '?' . $targetParts['query'] : '';
            $target['request_url'] = rtrim($privateRequestOrigin, '/') . '/' . ltrim($path, '/') . $query
                . ($query === '' ? '?' : '&') . 'without_html_cache=1';
            // The public authority keeps a non-default port: an origin served on its
            // own port (a local worktree) would otherwise redirect to itself.
            $port = is_array($targetParts) && is_int($targetParts['port'] ?? null) ? $targetParts['port'] : null;
            $authority = $port === null || $port === ($scheme === 'https' ? 443 : 80) ? $host : $host . ':' . $port;
            $target['headers'] = array_merge($configuredHeaders, [
                'Host' => $authority,
                'X-Forwarded-Host' => $authority,
                'X-Forwarded-Proto' => $scheme,
            ]);
        }

        return $target;
    }

    private function validatedOutput(FrontendCriticalCssArtifact $artifact, FilesystemAdapter $localDisk, string $criticalCssPath): string
    {
        throw_unless($localDisk->exists($criticalCssPath), RuntimeException::class, 'Playwright critical CSS generation did not create an output file.');
        throw_if(trim((string) $localDisk->get($criticalCssPath)) === '', RuntimeException::class, 'Playwright critical CSS generation created an empty output file.');
        throw_unless(
            resolve(CriticalCssArtifactValidator::class)->validates($criticalCssPath, $this->eligibleStylesheetPaths($artifact)),
            RuntimeException::class,
            'Playwright critical CSS generation created an invalid capture artifact.',
        );

        return $criticalCssPath;
    }

    /** @return array<string, string>|null */
    private function playwrightEnvironment(): ?array
    {
        $environment = [];
        $browsersPath = config('capell-frontend-optimizer.playwright.browsers_path');

        if (is_string($browsersPath) && $browsersPath !== '') {
            $environment['PLAYWRIGHT_BROWSERS_PATH'] = $browsersPath;
        }

        $privateRequestBasicAuth = $this->privateRequestBasicAuth();

        if ($privateRequestBasicAuth !== null) {
            $environment['CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH'] = $privateRequestBasicAuth;
        }

        $privateRequestOrigin = resolve(PrivateRequestOrigin::class)->value();
        $privateRequestBypassSecret = getenv('CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET');

        if (
            is_string($privateRequestOrigin)
            && $privateRequestOrigin !== ''
            && is_string($privateRequestBypassSecret)
            && $privateRequestBypassSecret !== ''
        ) {
            $environment['CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET'] = $privateRequestBypassSecret;
        }

        return $environment !== [] ? $environment : null;
    }

    private function privateRequestBasicAuth(): ?string
    {
        if (config('capell-frontend-optimizer.playwright.private_request_basic_auth.enabled', false) !== true) {
            return null;
        }

        $username = config('capell-frontend-optimizer.playwright.private_request_basic_auth.username');
        $password = config('capell-frontend-optimizer.playwright.private_request_basic_auth.password');

        throw_if(
            ! is_string($username) || $username === '' || ! is_string($password) || $password === '',
            InvalidArgumentException::class,
            'Critical CSS private request Basic authentication requires a username and password.',
        );

        return 'Basic ' . base64_encode($username . ':' . $password);
    }

    private function criticalCssPath(FrontendCriticalCssArtifact $artifact): string
    {
        $directory = trim($this->configString('capell-frontend-optimizer.paths.critical_css', 'capell/frontend-optimizer/critical-css'), '/');

        return sprintf('%s/%s.css', $directory, $artifact->hash);
    }

    /** @return array<string, string> */
    private function configuredTargetHeaders(): array
    {
        $configuredHeaders = config('capell-frontend-optimizer.playwright.target_headers', []);

        if (! is_array($configuredHeaders)) {
            return [];
        }

        $headers = [];

        foreach ($configuredHeaders as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    private function registeredSiteDomain(string $host): ?SiteDomain
    {
        $query = SiteDomain::query()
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
            ->first();
    }

    /** @return array<int, array{origin: string, host: string, address: string}> */
    private function safeAssetOrigins(): array
    {
        $assetUrl = config('app.asset_url');

        if (! is_string($assetUrl) || $assetUrl === '') {
            return [];
        }

        $parts = parse_url($assetUrl);
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : null;
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? strtolower($parts['host']) : null;

        throw_if(! in_array($scheme, ['https', 'http'], true) || $host === null || $host === '', InvalidArgumentException::class, 'Configured asset URL is not a valid HTTP origin.');

        $records = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [['ip' => $host]]
            : dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = $records === false ? [] : array_values(array_filter(array_map(
            static fn (array $record): ?string => is_string($record['ip'] ?? null)
                ? $record['ip']
                : (is_string($record['ipv6'] ?? null) ? $record['ipv6'] : null),
            $records,
        )));
        $privateTargetsAllowed = config('capell-frontend-optimizer.playwright.allow_private_network_targets') === true;

        throw_if(
            $addresses === [] || (! $privateTargetsAllowed && ! resolve(PublicAddressPolicy::class)->allPublic($addresses)),
            InvalidArgumentException::class,
            'Configured asset URL is not allowed.',
        );

        $port = is_int($parts['port'] ?? null) ? ':' . $parts['port'] : '';

        return [[
            'origin' => $scheme . '://' . $host . $port,
            'host' => $host,
            'address' => $addresses[0],
        ]];
    }

    private function configString(string $key, string $default): string
    {
        $value = config($key, $default);

        return is_string($value) ? $value : $default;
    }

    /**
     * A custom script keeps the single-run contract: only the bundled generator
     * understands the worker protocol.
     */
    private function usesWorker(): bool
    {
        $configuredPath = config('capell-frontend-optimizer.playwright.script');

        return filter_var(config('capell-frontend-optimizer.playwright.reuse_worker', true), FILTER_VALIDATE_BOOL)
            && (! is_string($configuredPath) || $configuredPath === '');
    }

    private function workerIdleSeconds(): int
    {
        $configured = filter_var(config('capell-frontend-optimizer.playwright.worker_idle_seconds', 60), FILTER_VALIDATE_INT);

        return is_int($configured) && $configured > 0 ? $configured : 60;
    }

    /** Jobs one worker takes before a fresh one replaces it; 0 keeps it until it idles out. */
    private function workerMaxJobs(): int
    {
        $configured = filter_var(config('capell-frontend-optimizer.playwright.worker_max_jobs', 50), FILTER_VALIDATE_INT);

        return is_int($configured) && $configured >= 0 ? $configured : 50;
    }

    /**
     * Path patterns (`*` matches anything) a capture never requests, because a
     * GET to them has side effects such as starting a session or setting a cookie.
     * Packages declare their own in the config; the generator adds none.
     *
     * @return list<string>
     */
    private function blockedRequestPaths(): array
    {
        $configured = config('capell-frontend-optimizer.playwright.blocked_request_paths', []);

        return is_array($configured)
            ? array_values(array_unique(array_filter($configured, static fn (mixed $path): bool => is_string($path) && $path !== '')))
            : [];
    }

    private function scriptPath(): string
    {
        $configuredPath = config('capell-frontend-optimizer.playwright.script');

        return is_string($configuredPath) && $configuredPath !== ''
            ? $configuredPath
            : dirname(__DIR__, 2) . '/resources/js/generate-critical-css.mjs';
    }

    private function payloadPath(FrontendCriticalCssArtifact $artifact): string
    {
        return sprintf('capell/frontend-optimizer/payloads/%s.json', $artifact->hash);
    }

    /** @return array<int, string> */
    private function eligibleStylesheetPaths(FrontendCriticalCssArtifact $artifact): array
    {
        if ($artifact->scope === OptimizationScope::Site->value) {
            return [];
        }

        $assets = $artifact->signature['assets'] ?? [];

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
