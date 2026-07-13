<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Contracts;

use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;

interface CriticalCssGenerator
{
    public function generate(FrontendCriticalCssArtifact $artifact): string;
}
