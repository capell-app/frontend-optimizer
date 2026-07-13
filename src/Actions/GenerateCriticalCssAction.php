<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

class GenerateCriticalCssAction
{
    use AsAction;

    public function __construct(
        private readonly CriticalCssGenerator $generator,
        private readonly InvalidateGeneratedCriticalCssCacheAction $invalidateGeneratedCriticalCssCache,
    ) {}

    public function handle(FrontendRenderProfile $profile, string $url): string
    {
        $run = $profile->runs()->create([
            'started_at' => now(),
            'status' => OptimizationStatus::Running->value,
        ]);

        throw_unless($run instanceof FrontendOptimizationRun);

        try {
            $criticalCssPath = $this->generator->generate($profile, $url);

            $profile->forceFill([
                'critical_css_path' => $criticalCssPath,
                'generated_at' => now(),
                'status' => OptimizationStatus::Generated->value,
            ])->save();

            $this->finishRun($run, OptimizationStatus::Generated);
            $this->invalidateGeneratedCriticalCssCache->handle($profile);

            return $criticalCssPath;
        } catch (Throwable $throwable) {
            $profile->forceFill([
                'status' => OptimizationStatus::Failed->value,
            ])->save();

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
