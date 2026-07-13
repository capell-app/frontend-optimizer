<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;

final class FrontendOptimizerSchemaExtendersContribution implements ExtensionContribution
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
