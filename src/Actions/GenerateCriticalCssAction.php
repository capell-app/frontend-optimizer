<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

class GenerateCriticalCssAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly CriticalCssGenerator $generator,
    ) {}

    public function handle(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile, bool $force = false): string
    {
        if (! app()->runningInConsole()) {
            throw new LogicException('Critical CSS generation requires a console command or queue worker.');
        }

        $configuredTimeout = config('capell-frontend-optimizer.playwright.timeout', 120);
        $lockSeconds = max(
            30,
            (is_int($configuredTimeout) ? $configuredTimeout : 120) + 30,
        );

        $criticalCssPath = Cache::lock('capell-frontend-optimizer:critical-css:' . $artifact->hash, $lockSeconds)
            ->block($lockSeconds, fn (): string => $this->generateWithLock($artifact, $profile, $force));

        if (! is_string($criticalCssPath)) {
            throw new RuntimeException('Critical CSS generation did not return an artifact path.');
        }

        return $criticalCssPath;
    }

    private function generateWithLock(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile, bool $force): string
    {
        $artifact->refresh();

        if (! $force && ResolveCriticalCssArtifactStateAction::run(
            $artifact->critical_css_path,
            $artifact->status,
            $artifact->signature,
        )->state->isDeliverable()) {
            $criticalCssPath = $artifact->critical_css_path;

            if (! is_string($criticalCssPath)) {
                throw new RuntimeException('Existing critical CSS artifact has no storage path.');
            }

            return $criticalCssPath;
        }

        $artifact->forceFill(['status' => OptimizationStatus::Running->value])->save();
        $artifact->renderProfiles()->update(['status' => OptimizationStatus::Running->value]);

        $run = $profile->runs()->create([
            'started_at' => now(),
            'status' => OptimizationStatus::Running->value,
        ]);

        throw_unless($run instanceof FrontendOptimizationRun);

        try {
            $criticalCssPath = $this->generator->generate($artifact);
            $generatedState = ResolveCriticalCssArtifactStateAction::run(
                $criticalCssPath,
                OptimizationStatus::Generated->value,
                $artifact->signature,
            );

            if (! $generatedState->state->isDeliverable()) {
                throw new RuntimeException(sprintf(
                    'Generated critical CSS is %s (%s/%d bytes).',
                    $generatedState->state->value,
                    $generatedState->bytes === null ? 'unknown' : (string) $generatedState->bytes,
                    $generatedState->maxBytes,
                ));
            }

            $artifact->forceFill([
                'critical_css_path' => $criticalCssPath,
                'generated_at' => now(),
                'generation_attempts' => 0,
                'next_generation_attempt_at' => null,
                'status' => OptimizationStatus::Generated->value,
            ])->save();
            $artifact->renderProfiles()->update([
                'critical_css_path' => $criticalCssPath,
                'generated_at' => $artifact->generated_at,
                'status' => OptimizationStatus::Generated->value,
            ]);

            $this->finishRun($run, OptimizationStatus::Generated);
            InvalidateGeneratedCriticalCssCacheAction::run($artifact);
            ForgetSupersededCriticalCssFailedJobsAction::run($artifact);

            return $criticalCssPath;
        } catch (Throwable $throwable) {
            RecordCriticalCssGenerationFailureAction::run($artifact);

            $this->finishRun($run, OptimizationStatus::Failed, $this->redactFailureMessage($throwable->getMessage()));

            throw $throwable;
        }
    }

    private function finishRun(FrontendOptimizationRun $run, OptimizationStatus $status, ?string $message = null): void
    {
        $run->forceFill([
            'finished_at' => now(),
            'message' => $message,
            'status' => $status->value,
        ])->save();
    }

    private function redactFailureMessage(string $message): string
    {
        $redacted = preg_replace('/https?:\/\/[^\s]+/i', '[redacted-url]', $message) ?? 'Critical CSS generation failed.';
        $redacted = preg_replace('/\b(authorization|cookie|key|secret|token)\s*[=:]\s*[^\s,;]+/i', '$1=[redacted]', $redacted) ?? $redacted;
        $redacted = preg_replace('/\b(Bearer|Basic)\s+[^\s,;]+/i', '$1 [redacted]', $redacted) ?? $redacted;

        return mb_substr($redacted, 0, 500);
    }
}
