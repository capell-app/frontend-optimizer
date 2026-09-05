<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\FailedCriticalCssGenerationJobData;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Reads the core `failed_jobs` table for terminally failed
 * {@see GenerateCriticalCssJob} entries and resolves the artifact/profile ids
 * each one targeted.
 *
 * `failed_jobs` carries no foreign key to `frontend_critical_css_artifacts`
 * (it is a queue-package table, not owned by this package), so the only way
 * to recover what a failed job targeted is to parse its serialized payload —
 * the same technique the App's
 * `App\Actions\Queue\ReconcileRecoveredCriticalCssFailedJobsAction` already
 * relies on in production.
 *
 * @method static Collection<int, FailedCriticalCssGenerationJobData> run()
 */
final class ResolveFailedCriticalCssGenerationJobsAction
{
    use AsFake;
    use AsObject;

    /** @return Collection<int, FailedCriticalCssGenerationJobData> */
    public function handle(): Collection
    {
        if (! Schema::hasTable('failed_jobs')) {
            return collect();
        }

        return DB::table('failed_jobs')
            ->select(['uuid', 'payload', 'failed_at'])
            // Keep the scan bounded without trusting this prefilter alone —
            // parse() still requires the exact displayName below.
            ->where('payload', 'like', '%"displayName"%')
            ->where('payload', 'like', '%GenerateCriticalCssJob%')
            ->orderBy('uuid')
            ->cursor()
            ->map(fn (object $row): ?FailedCriticalCssGenerationJobData => $this->parse(
                is_string($row->uuid ?? null) ? $row->uuid : null,
                is_string($row->payload ?? null) ? $row->payload : null,
                is_string($row->failed_at ?? null) ? $row->failed_at : null,
            ))
            ->filter()
            ->values()
            ->collect();
    }

    private function parse(?string $uuid, ?string $payload, ?string $failedAt): ?FailedCriticalCssGenerationJobData
    {
        if ($uuid === null || $payload === null) {
            return null;
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ($decoded['displayName'] ?? null) !== GenerateCriticalCssJob::class) {
            return null;
        }

        $command = data_get($decoded, 'data.command');

        if (! is_string($command)) {
            return null;
        }

        $artifactId = $this->serializedPositiveInteger($command, 'criticalCssArtifactId');
        $profileId = $this->serializedPositiveInteger($command, 'renderProfileId');

        if ($artifactId === null || $profileId === null) {
            return null;
        }

        return new FailedCriticalCssGenerationJobData(
            uuid: $uuid,
            payload: $payload,
            failedAt: $failedAt,
            artifactId: $artifactId,
            profileId: $profileId,
        );
    }

    private function serializedPositiveInteger(string $command, string $property): ?int
    {
        if (preg_match('/s:\\d+:"' . preg_quote($property, '/') . '";i:([1-9]\\d*);/', $command, $matches) !== 1) {
            return null;
        }

        $value = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }
}
