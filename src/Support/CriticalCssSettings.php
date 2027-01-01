<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\PlaywrightWaitStrategy;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CriticalCssSettings
{
    /**
     * The longest any one generation run may take. It stays inside the queued job's
     * timeout (GenerateCriticalCssJob::$timeout, 600 s) with room for the job's own
     * work, so the worker never kills a job mid-capture and leaves its locks held.
     */
    public const int MAX_GENERATION_RUN_SECONDS = 540;

    /** Seconds a generation lock outlives its browser process. */
    public const int GENERATION_LOCK_MARGIN_SECONDS = 30;

    public function __construct(private readonly CriticalCssGeneratorRuntime $generatorRuntime) {}

    public function enabled(): bool
    {
        if (config('capell-frontend-optimizer.enabled', true) !== true) {
            return false;
        }

        return $this->setting('enable_critical_css', true);
    }

    public function automaticGenerationEnabled(): bool
    {
        return $this->enabled() && $this->setting('automatic_generation', true);
    }

    /** Whether an edit to a page, layout or theme makes its styles again. */
    public function recapturesAfterEdits(): bool
    {
        return $this->automaticGenerationEnabled() && $this->setting('recapture_after_edits', true);
    }

    public function scope(): OptimizationScope
    {
        $scope = $this->setting('profile_scope', (string) config('capell-frontend-optimizer.scope', OptimizationScope::PageUrl->value));

        return OptimizationScope::tryFrom((string) $scope) ?? OptimizationScope::PageUrl;
    }

    /** @return array<int, array{width: int, height: int}> */
    public function viewports(): array
    {
        $viewports = $this->setting('viewports', config('capell-frontend-optimizer.playwright.viewports', []));

        if (! is_array($viewports)) {
            return [];
        }

        return collect($viewports)
            ->map(function (mixed $viewport): ?array {
                if (is_string($viewport) && preg_match('/^(?<width>\d+)x(?<height>\d+)$/', $viewport, $matches) === 1) {
                    return ['width' => (int) $matches['width'], 'height' => (int) $matches['height']];
                }

                if (! is_array($viewport)) {
                    return null;
                }

                $width = (int) ($viewport['width'] ?? 0);
                $height = (int) ($viewport['height'] ?? 0);

                return $width > 0 && $height > 0 ? ['width' => $width, 'height' => $height] : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    public function foldMultiplier(): float
    {
        return max(0.1, (float) $this->setting('fold_multiplier', 1.0));
    }

    public function extraFoldPixels(): int
    {
        return max(0, (int) $this->setting('extra_fold_pixels', 0));
    }

    public function playwrightWaitStrategy(): string
    {
        $strategy = (string) $this->setting('playwright_wait_strategy', 'domcontentloaded');

        $waitStrategy = PlaywrightWaitStrategy::tryFrom($strategy);

        return $waitStrategy instanceof PlaywrightWaitStrategy
            ? $waitStrategy->value
            : PlaywrightWaitStrategy::DomContentLoaded->value;
    }

    public function playwrightTimeout(): int
    {
        return max(1, (int) $this->setting('playwright_timeout', config('capell-frontend-optimizer.playwright.timeout', 120)));
    }

    /** Seconds one capture navigation may take; the generator retries a timed-out navigation. */
    public function playwrightNavigationTimeout(): int
    {
        $configured = config('capell-frontend-optimizer.playwright.navigation_timeout', 60);

        return is_numeric($configured) ? max(1, (int) $configured) : 60;
    }

    /** Seconds one navigation may take across the generator's three attempts and the backoff between them (2 s, then 4 s). */
    public function playwrightNavigationBudget(): int
    {
        return $this->playwrightNavigationTimeout() * 3 + 6;
    }

    /**
     * Seconds one generation run may take for this many targets: the saved browser
     * timeout, ten seconds a target, or every capture wave using its whole navigation
     * budget (captures run captureConcurrency() at a time), whichever is longest, capped
     * at MAX_GENERATION_RUN_SECONDS. The browser process is killed after this, and the
     * generation locks outlast it.
     */
    public function generationRunSeconds(int $targetCount): int
    {
        $targetCount = max(1, $targetCount);
        $waves = intdiv($targetCount + $this->captureConcurrency() - 1, $this->captureConcurrency());

        return min(self::MAX_GENERATION_RUN_SECONDS, max(
            $this->playwrightTimeout(),
            $targetCount * 10,
            $waves * $this->playwrightNavigationBudget(),
        ));
    }

    public function captureConcurrency(): int
    {
        $configured = config('capell-frontend-optimizer.playwright.capture_concurrency', 4);
        $concurrency = is_int($configured) || is_string($configured)
            ? filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($concurrency === false) {
            // A bad setting must not fail the job: the job records generation
            // failures as terminal, which would exhaust every artifact it touches.
            Log::warning('Ignoring invalid critical CSS capture concurrency; using the default of 4.', [
                'configured' => is_scalar($configured) ? $configured : get_debug_type($configured),
            ]);

            return 4;
        }

        return $concurrency;
    }

    public function maxInlineCssBytes(): int
    {
        return max(1, (int) $this->setting('max_inline_css_bytes', 20000));
    }

    public function generationRetryMaxAttempts(): int
    {
        $attempts = config('capell-frontend-optimizer.generation_retry.max_attempts', 8);

        return max(1, is_int($attempts) ? $attempts : 8);
    }

    public function generationQueueIsUnsafe(): bool
    {
        if (! $this->automaticGenerationEnabled()) {
            return false;
        }

        $connection = config('queue.default');

        // Deferred and failover drivers can execute in the web process after
        // the response. Only durable worker queues may claim generation.
        return ! is_string($connection) || ! in_array(config('queue.connections.' . $connection . '.driver'), [
            'database', 'redis', 'sqs', 'beanstalkd',
        ], true);
    }

    public function generationRetryDelaySeconds(int $attempt): int
    {
        $configured = config('capell-frontend-optimizer.generation_retry.delays_seconds', [60, 300, 900, 3600]);
        $delays = collect(is_array($configured) ? $configured : [])
            ->filter(static fn (mixed $delay): bool => is_int($delay) && $delay > 0)
            ->values();

        if ($delays->isEmpty()) {
            return 60;
        }

        $delay = $delays->get(min(max(1, $attempt) - 1, $delays->count() - 1));

        return is_int($delay) ? $delay : 60;
    }

    public function blockingWarningTtlSeconds(): int
    {
        $seconds = config('capell-frontend-optimizer.blocking_warning_ttl_seconds', 3600);

        return max(1, is_int($seconds) ? $seconds : 3600);
    }

    public function templateVersion(): string
    {
        $version = config('capell-frontend-optimizer.template_version', '1');

        return is_string($version) && $version !== '' ? $version : '1';
    }

    /** @return array<string, mixed> */
    public function signature(): array
    {
        return [
            'enabled' => $this->enabled(),
            'extra_fold_pixels' => $this->extraFoldPixels(),
            'fold_multiplier' => $this->foldMultiplier(),
            'generator_fingerprint' => $this->generatorFingerprint(),
            'max_inline_css_bytes' => $this->maxInlineCssBytes(),
            'playwright_wait_strategy' => $this->playwrightWaitStrategy(),
            'profile_scope' => $this->scope()->value,
            'template_version' => $this->templateVersion(),
            'viewports' => $this->viewports(),
        ];
    }

    /** @param array<string, mixed> $context */
    public function pageTypeDisablesCriticalCss(array $context): bool
    {
        if (Arr::get($context, 'meta.frontend_optimizer.disable_critical_css') === true) {
            return true;
        }

        if (Arr::get($context, 'page_type.meta.frontend_optimizer.disable_critical_css') === true) {
            return true;
        }

        return Arr::get($context, 'page_type_meta.frontend_optimizer.disable_critical_css') === true;
    }

    public function profileDisablesCriticalCss(mixed $signature): bool
    {
        if (! is_array($signature)) {
            return false;
        }

        $context = $signature['context'] ?? [];

        return is_array($context) && $this->pageTypeDisablesCriticalCss($context);
    }

    public function generatorFingerprint(): ?string
    {
        return $this->generatorRuntime->fingerprint();
    }

    private function settings(): ?FrontendOptimizerSettings
    {
        try {
            return resolve(FrontendOptimizerSettings::class);
        } catch (Throwable) {
            return null;
        }
    }

    private function setting(string $key, mixed $default): mixed
    {
        $settings = $this->settings();

        if ($settings instanceof FrontendOptimizerSettings && property_exists($settings, $key)) {
            return $settings->{$key};
        }

        return $default;
    }
}
