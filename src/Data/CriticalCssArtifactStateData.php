<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Spatie\LaravelData\Data;

final class CriticalCssArtifactStateData extends Data
{
    public function __construct(
        public CriticalCssArtifactState $state,
        public ?int $bytes,
        public int $maxBytes,
    ) {}
}
