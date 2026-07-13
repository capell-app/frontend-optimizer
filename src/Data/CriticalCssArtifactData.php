<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Spatie\LaravelData\Data;

final class CriticalCssArtifactData extends Data
{
    /** @param array<string, mixed> $signature */
    public function __construct(
        public string $hash,
        public OptimizationScope $scope,
        public array $signature,
        public ?string $label = null,
    ) {}
}
