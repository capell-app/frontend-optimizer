<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\FrontendOptimizer\Filament\Support\CriticalCssScopeFields;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

final class FrontendOptimizerPageSchemaExtender implements PageSchemaExtender
{
    public function extendTabs(Schema $schema, array $tabs): array
    {
        $tabs[] = Tab::make(__('capell-frontend-optimizer::settings.critical_css'))
            ->key('frontend-optimizer-critical-css')
            ->statePath('meta.frontend_optimizer')
            ->columns(2)
            ->schema(CriticalCssScopeFields::make('page', includePageOptions: true));

        return $tabs;
    }

    public function extendRelationManagers(Model $record, array $relationManagers): array
    {
        return $relationManagers;
    }

    /** @return array<int, Component> */
    public function extendTranslationComponentsForHook(Schema $schema, PageTranslationSchemaHookEnum $hook): array
    {
        return [];
    }

    /** @return array<int, Component> */
    public function extendSidebarComponents(Schema $schema): array
    {
        return [];
    }
}
