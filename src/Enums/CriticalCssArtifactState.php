<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Enums;

enum CriticalCssArtifactState: string
{
    case Exists = 'exists';
    case Missing = 'missing';
    case Oversize = 'oversize';
    case Stale = 'stale';
    case Truncated = 'truncated';

    public function isDeliverable(): bool
    {
        return in_array($this, [self::Exists, self::Truncated], true);
    }
}
