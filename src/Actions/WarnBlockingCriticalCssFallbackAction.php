<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\CriticalCssArtifactStateData;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static bool run(FrontendRenderProfile $profile, CriticalCssArtifactStateData $state) */
final class WarnBlockingCriticalCssFallbackAction
{
    use AsFake;
    use AsObject;

    /** @var array<string, true> */
    private static array $processLatches = [];

    public function __construct(private readonly CriticalCssSettings $criticalCssSettings) {}

    public function handle(FrontendRenderProfile $profile, CriticalCssArtifactStateData $state): bool
    {
        $artifact = $profile->relationLoaded('criticalCssArtifact')
            ? $profile->getRelation('criticalCssArtifact')
            : null;
        $latchIdentity = $artifact instanceof FrontendCriticalCssArtifact ? $artifact->hash : $profile->hash;
        $latchKey = 'capell-frontend-optimizer:blocking-css-warning:' . $latchIdentity;

        try {
            if (! Cache::add($latchKey, true, now()->addSeconds($this->criticalCssSettings->blockingWarningTtlSeconds()))) {
                return false;
            }
        } catch (Throwable $throwable) {
            if (isset(self::$processLatches[$latchKey])) {
                return false;
            }

            self::$processLatches[$latchKey] = true;
            report($throwable);
        }

        Log::warning('Serving a blocking stylesheet because no usable critical CSS artifact exists.', [
            'critical_css_artifact_id' => $artifact instanceof FrontendCriticalCssArtifact ? $artifact->id : null,
            'generation_attempts' => $artifact instanceof FrontendCriticalCssArtifact ? $artifact->generation_attempts : 0,
            'next_generation_attempt_at' => $artifact instanceof FrontendCriticalCssArtifact
                ? $artifact->next_generation_attempt_at?->toISOString()
                : null,
            'state' => $state->state->value,
        ]);

        return true;
    }
}
