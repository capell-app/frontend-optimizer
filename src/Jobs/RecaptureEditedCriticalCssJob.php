<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Jobs;

use Capell\FrontendOptimizer\Actions\RecaptureEditedCriticalCssAction;
use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes the first-screen styles of an edited page, layout or theme again. It waits ten minutes first, and an edit in
 * that time adds nothing, so somebody who saves twenty times costs one capture.
 */
final class RecaptureEditedCriticalCssJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int GATHER_SECONDS = 600;

    private const int PAUSED_SECONDS = 60;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** A job the queue lost must not keep later edits out for good. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly string $modelType, public readonly int|string $modelId, int $delaySeconds = self::GATHER_SECONDS)
    {
        $queue = config('capell-frontend-optimizer.queue', 'default');
        $this->onQueue(is_string($queue) && $queue !== '' ? $queue : 'default');
        $this->delay($delaySeconds);
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->modelType . ':' . $this->modelId;
    }

    public function handle(): void
    {
        $settings = resolve(CriticalCssSettings::class);

        if (! $settings->recapturesAfterEdits() || $settings->generationQueueIsUnsafe()) {
            return;
        }

        if (resolve(CriticalCssGenerationPause::class)->isPaused()) {
            dispatch(new self($this->modelType, $this->modelId, self::PAUSED_SECONDS));

            return;
        }

        $modelClass = Relation::getMorphedModel($this->modelType) ?? $this->modelType;

        // The record can be gone by now, and so can the extension that brought its type.
        if (! is_subclass_of($modelClass, Model::class)) {
            return;
        }

        $model = $modelClass::query()->find($this->modelId);

        if ($model instanceof Model) {
            RecaptureEditedCriticalCssAction::run($model);
        }
    }

    public function failed(?Throwable $throwable): void
    {
        Log::error('The first-screen styles of an edited record were not made again. They stay as they were until its next edit.', [
            'model_type' => $this->modelType,
            'model_id' => $this->modelId,
            'exception_class' => $throwable instanceof Throwable ? $throwable::class : null,
            'exception_message' => $throwable instanceof Throwable ? resolve(CriticalCssFailureRedactor::class)->redact($throwable->getMessage()) : null,
        ]);
    }
}
