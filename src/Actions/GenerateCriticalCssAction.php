<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

class GenerateCriticalCssAction
{
    use AsAction;

    public function __construct(
        private readonly CriticalCssGenerator $generator,
        private readonly InvalidateGeneratedCriticalCssCacheAction $invalidateGeneratedCriticalCssCache,
    ) {}

    public function handle(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile): string
    {
        $lockSeconds = max(
            30,
            (int) config('capell-frontend-optimizer.playwright.timeout', 120) + 30,
        );

        return Cache::lock('capell-frontend-optimizer:critical-css:' . $artifact->getKey(), $lockSeconds)
            ->block($lockSeconds, fn (): string => $this->generateWithLock($artifact, $profile));
    }

    private function generateWithLock(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile): string
    {
        $artifact->refresh();

        if ($artifact->status === OptimizationStatus::Generated->value
            && is_string($artifact->critical_css_path)
            && $artifact->critical_css_path !== ''
            && Storage::disk('local')->exists($artifact->critical_css_path)) {
            return $artifact->critical_css_path;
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

            $artifact->forceFill([
                'critical_css_path' => $criticalCssPath,
                'generated_at' => now(),
                'status' => OptimizationStatus::Generated->value,
            ])->save();
            $artifact->renderProfiles()->update([
                'critical_css_path' => $criticalCssPath,
                'generated_at' => $artifact->generated_at,
                'status' => OptimizationStatus::Generated->value,
            ]);

            $this->finishRun($run, OptimizationStatus::Generated);
            $this->invalidateGeneratedCriticalCssCache->handle($artifact);

            return $criticalCssPath;
        } catch (Throwable $throwable) {
            $artifact->forceFill([
                'status' => OptimizationStatus::Failed->value,
            ])->save();
            $artifact->renderProfiles()->update(['status' => OptimizationStatus::Failed->value]);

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
