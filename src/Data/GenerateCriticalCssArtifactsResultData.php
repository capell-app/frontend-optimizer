<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use Spatie\LaravelData\Data;

final class GenerateCriticalCssArtifactsResultData extends Data
{
    /** @param list<string> $failures */
    public function __construct(
        public int $selectedArtifacts,
        public int $generatedArtifacts,
        public int $verifiedArtifacts,
        public int $skippedArtifacts,
        public array $failures,
    ) {}

    public function successful(): bool
    {
        return $this->selectedArtifacts > 0 && $this->failures === [];
    }
}
