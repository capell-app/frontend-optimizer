<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static int run() */
final class RequeueCriticalCssArtifactsAction
{
    use AsFake;
    use AsObject;

    public function handle(): int
    {
        $activeArtifactIds = ResolveCriticalCssUrlStatusesAction::run()
            ->pluck('artifactId')
            ->unique()
            ->values()
            ->all();
        $queued = 0;

        FrontendCriticalCssArtifact::query()
            ->whereKey($activeArtifactIds)
            ->with(['renderProfiles' => static function (Relation $query): void {
                $query->latest('updated_at')->latest('id');
            }])
            ->get()
            ->each(function (FrontendCriticalCssArtifact $artifact) use (&$queued): void {
                $profile = $artifact->renderProfiles->first();

                if (! $profile instanceof FrontendRenderProfile
                    || ! ClaimCriticalCssGenerationAction::run($artifact, $profile)) {
                    return;
                }

                try {
                    dispatch(new GenerateCriticalCssJob($artifact->id, $profile->id));
                    $queued++;
                } catch (Throwable $throwable) {
                    RecordCriticalCssGenerationFailureAction::run($artifact);
                    report($throwable);
                }
            });

        return $queued;
    }
}
