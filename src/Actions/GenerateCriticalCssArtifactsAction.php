<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\GenerateCriticalCssArtifactsResultData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static GenerateCriticalCssArtifactsResultData run(Collection<int, FrontendCriticalCssArtifact> $artifacts, bool $verifyOnly = false) */
final class GenerateCriticalCssArtifactsAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly GenerateCriticalCssAction $generateCriticalCss,
        private readonly Factory $filesystems,
        private readonly CriticalCssSettings $settings,
        private readonly CriticalCssFailureRedactor $failureRedactor,
    ) {}

    /**
     * @param  Collection<int, FrontendCriticalCssArtifact>  $artifacts
     */
    public function handle(Collection $artifacts, bool $verifyOnly = false): GenerateCriticalCssArtifactsResultData
    {
        $generated = 0;
        $verified = 0;
        $skipped = 0;
        $failures = [];

        foreach ($artifacts as $artifact) {
            $validationFailure = $this->validationFailure($artifact);

            if ($validationFailure === null) {
                $verified++;
                $skipped += $verifyOnly ? 0 : 1;

                continue;
            }

            if ($verifyOnly) {
                $failures[] = $validationFailure;

                continue;
            }

            $profile = $artifact->renderProfiles()->oldest('id')->first();

            if (! $profile instanceof FrontendRenderProfile) {
                $failures[] = $this->failure($artifact, 'has no render profile');

                continue;
            }

            try {
                GenerateCriticalCssAction::run($artifact, $profile);
                $generated++;
                $artifact->refresh();

                $validationFailure = $this->validationFailure($artifact);

                if ($validationFailure === null) {
                    $verified++;
                } else {
                    $failures[] = $validationFailure;
                }
            } catch (Throwable $throwable) {
                $message = $this->failureRedactor->redact($throwable->getMessage());
                $failures[] = $this->failure($artifact, $message !== '' ? $message : 'generation failed');
            }
        }

        return new GenerateCriticalCssArtifactsResultData(
            selectedArtifacts: $artifacts->count(),
            generatedArtifacts: $generated,
            verifiedArtifacts: $verified,
            skippedArtifacts: $skipped,
            failures: $failures,
        );
    }

    private function validationFailure(FrontendCriticalCssArtifact $artifact): ?string
    {
        if ($artifact->status !== OptimizationStatus::Generated->value) {
            return $this->failure($artifact, sprintf('has status [%s]', $artifact->status));
        }

        if (! is_string($artifact->critical_css_path) || $artifact->critical_css_path === '') {
            return $this->failure($artifact, 'has no generated CSS path');
        }

        /** @var FilesystemAdapter $disk */
        $disk = $this->filesystems->disk('local');

        if (! $disk->exists($artifact->critical_css_path)) {
            return $this->failure($artifact, 'generated CSS file is missing');
        }

        if (trim((string) $disk->get($artifact->critical_css_path)) === '') {
            return $this->failure($artifact, 'generated CSS file is empty');
        }

        $bytes = $disk->size($artifact->critical_css_path);
        $limit = $this->settings->maxInlineCssBytes();

        if ($bytes > $limit) {
            return $this->failure($artifact, sprintf('generated CSS is %d bytes and exceeds the %d byte inline limit', $bytes, $limit));
        }

        return null;
    }

    private function failure(FrontendCriticalCssArtifact $artifact, string $message): string
    {
        return sprintf('Artifact [%s] %s.', $artifact->hash, rtrim($message, '.'));
    }
}
