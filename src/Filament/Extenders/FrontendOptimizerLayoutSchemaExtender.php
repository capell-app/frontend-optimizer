<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\LayoutSchemaExtender;
use Capell\FrontendOptimizer\Filament\Support\CriticalCssScopeFields;
use Capell\FrontendOptimizer\Support\CriticalCssEditors;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

final class FrontendOptimizerLayoutSchemaExtender implements LayoutSchemaExtender
{
    public function extendTabs(Schema $schema, array $tabs): array
    {
        if (! CriticalCssEditors::allows()) {
            // Not shown, but the stored settings are carried through a save unchanged.
            $tabs[] = Tab::make(__('capell-frontend-optimizer::settings.critical_css'))
                ->key('frontend-optimizer-critical-css')
                ->hidden()
                ->dehydratedWhenHidden()
                ->statePath('meta')
                ->schema([CriticalCssEditors::keepStored('frontend_optimizer', 'frontend_optimizer')]);

            return $tabs;
        }

        $tabs[] = Tab::make(__('capell-frontend-optimizer::settings.critical_css'))
            ->key('frontend-optimizer-critical-css')
            ->statePath('meta.frontend_optimizer')
            ->columns(2)
            ->schema(CriticalCssScopeFields::make('layout'));

        return $tabs;
    }

    public function extendRelationManagers(Model $record, array $relationManagers): array
    {
        return $relationManagers;
    }
}
