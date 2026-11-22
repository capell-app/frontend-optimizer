<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Exceptions\CriticalCssGeneratorBusyException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendOptimizationRun;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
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

    /** One browser at a time across every worker and command sharing this cache. */
    public const string GENERATOR_SLOT_LOCK = 'capell-frontend-optimizer:critical-css:generator';

    public function __construct(
        private readonly CriticalCssGenerator $generator,
    ) {}

    /**
     * @param  bool  $waitForGenerator  Wait for another running browser to finish; when false a busy generator
     *                                  or held artifact throws CriticalCssGeneratorBusyException before any state changes.
     */
    public function handle(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile, bool $force = false, bool $waitForGenerator = true): string
    {
        if (! app()->runningInConsole()) {
            throw new LogicException('Critical CSS generation requires a console command or queue worker.');
        }

        // Outlasts the browser process, whose timeout comes from the same saved settings and
        // target count and covers every navigation retry, so a slow capture keeps the generator
        // to itself until it ends.
        $slotSeconds = resolve(CriticalCssSettings::class)->generationRunSeconds(count($artifact->coverageUrls()))
            + CriticalCssSettings::GENERATION_LOCK_MARGIN_SECONDS;
        // Another holder's run may be longer than this one's, so a waiting command waits for
        // the longest slot any run can hold. The artifact lock covers that wait, the run and a
        // margin, so it never expires before the generator slot it guards.
        $longestSlotSeconds = CriticalCssSettings::MAX_GENERATION_RUN_SECONDS + CriticalCssSettings::GENERATION_LOCK_MARGIN_SECONDS;
        $waitSeconds = $waitForGenerator ? $longestSlotSeconds : 0;
        $lockSeconds = $waitSeconds + $slotSeconds + CriticalCssSettings::GENERATION_LOCK_MARGIN_SECONDS;
        $lock = Cache::lock('capell-frontend-optimizer:critical-css:' . $artifact->hash, $lockSeconds);

        if ($waitForGenerator) {
            $criticalCssPath = $lock->block($lockSeconds, fn (): string => $this->generateWithLock($artifact, $profile, $force, $waitSeconds, $slotSeconds));
        } else {
            // A queued job never waits inside its own timeout: a held artifact means a command
            // or another worker is on it, so the job defers instead of spending an attempt.
            throw_unless($lock->get(), CriticalCssGeneratorBusyException::class, 'Another critical CSS generator holds this artifact.');

            try {
                $criticalCssPath = $this->generateWithLock($artifact, $profile, $force, $waitSeconds, $slotSeconds);
            } finally {
                $lock->release();
            }
        }

        if (! is_string($criticalCssPath)) {
            throw new RuntimeException('Critical CSS generation did not return an artifact path.');
        }

        return $criticalCssPath;
    }

    private function generateWithLock(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile, bool $force, int $waitSeconds, int $slotSeconds): string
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

        $slot = Cache::lock(self::GENERATOR_SLOT_LOCK, $slotSeconds);

        try {
            $acquired = $waitSeconds > 0 ? $slot->block($waitSeconds) : $slot->get();
        } catch (LockTimeoutException) {
            $acquired = false;
        }

        throw_unless($acquired, CriticalCssGeneratorBusyException::class, 'Another critical CSS generator is running.');

        try {
            return $this->generateInSlot($artifact, $profile);
        } finally {
            $slot->release();
        }
    }

    private function generateInSlot(FrontendCriticalCssArtifact $artifact, FrontendRenderProfile $profile): string
    {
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
