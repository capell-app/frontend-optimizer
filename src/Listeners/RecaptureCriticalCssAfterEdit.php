<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Listeners;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\FrontendOptimizer\Jobs\RecaptureEditedCriticalCssJob;
use Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** Leaves a job for later whenever a page, its words, its layout or its theme were edited. */
final readonly class RecaptureCriticalCssAfterEdit
{
    public function __construct(private CriticalCssSettings $settings) {}

    /** @param array<int, mixed> $payload */
    public function handle(string $eventName, array $payload): void
    {
        $edited = $payload[0] ?? null;

        if (! $edited instanceof Model || ! $this->showsOnPages($edited) || $this->onlyItsTimeChanged($edited)) {
            return;
        }

        try {
            if (! CapellCore::isPackageEnabled(FrontendOptimizerServiceProvider::$packageName)
                || ! $this->settings->recapturesAfterEdits()
                || $this->settings->generationQueueIsUnsafe()) {
                return;
            }

            $subject = $edited instanceof Translation ? $edited->translatable()->getResults() : $edited;
            $key = $subject instanceof Model && $this->isSubject($subject) ? $subject->getKey() : null;

            if ($subject instanceof Model && (is_int($key) || is_string($key))) {
                dispatch(new RecaptureEditedCriticalCssJob($subject->getMorphClass(), $key));
            }
        } catch (Throwable $throwable) {
            // The person's edit is saved. A queue that is down must not make it look lost.
            report($throwable);
        }
    }

    private function showsOnPages(Model $model): bool
    {
        return $model instanceof Translation || $this->isSubject($model);
    }

    private function isSubject(Model $model): bool
    {
        return $model instanceof Pageable || $model instanceof Layout || $model instanceof Theme;
    }

    private function onlyItsTimeChanged(Model $model): bool
    {
        return array_diff(array_keys($model->getChanges()), [$model->getUpdatedAtColumn()]) === [];
    }
}
