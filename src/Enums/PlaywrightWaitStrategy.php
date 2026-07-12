<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Enums;

use Filament\Support\Contracts\HasLabel;

enum PlaywrightWaitStrategy: string implements HasLabel
{
    case Load = 'load';
    case DomContentLoaded = 'domcontentloaded';
    case NetworkIdle = 'networkidle';

    public function getLabel(): string
    {
        return __('capell-frontend-optimizer::settings.playwright_wait_strategy_' . $this->value);
    }
}
