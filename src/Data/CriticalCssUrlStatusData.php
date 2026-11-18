<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Spatie\LaravelData\Data;

final class CriticalCssUrlStatusData extends Data
{
    public function __construct(
        public string $url,
        public int $artifactId,
        public string $artifactHash,
        public CriticalCssArtifactState $state,
        public int $attempts,
        public ?string $nextAttemptAt,
        public ?int $bytes,
        public int $maxBytes,
        public bool $retryExhausted,
        public bool $generationPending = false,
    ) {}
}
