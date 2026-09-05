<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Spatie\LaravelData\Data;

/**
 * A parsed row from the core `failed_jobs` table identified as a terminally
 * failed {@see GenerateCriticalCssJob}.
 *
 * `uuid`/`payload`/`failedAt` are kept verbatim so a caller can delete the
 * exact row (matching on all three, as `failed_jobs` has no natural key)
 * without re-querying.
 */
final class FailedCriticalCssGenerationJobData extends Data
{
    public function __construct(
        public string $uuid,
        public string $payload,
        public ?string $failedAt,
        public int $artifactId,
        public int $profileId,
    ) {}
}
