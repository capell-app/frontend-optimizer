<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use Spatie\LaravelData\Data;

final class CriticalCssCoverageData extends Data
{
    /**
     * @param  array<int, string>  $urls
     * @param  array<int, array<string, int|string|null>>  $fingerprint
     */
    public function __construct(
        public array $urls,
        public array $fingerprint,
    ) {}
}
