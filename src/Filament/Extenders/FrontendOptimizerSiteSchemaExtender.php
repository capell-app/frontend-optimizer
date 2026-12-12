<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Enums\SiteCreateWizardHookEnum;
use Capell\FrontendOptimizer\Filament\Support\CriticalCssScopeFields;
use Capell\FrontendOptimizer\Support\CriticalCssEditors;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

final class FrontendOptimizerSiteSchemaExtender implements SiteSchemaExtender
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
            ->schema(CriticalCssScopeFields::make('site'));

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

    public function extendSiteMetaDetailsComponents(Schema $schema, array $components): array
    {
        return $components;
    }

    /** @return array<int, Component> */
    public function extendCreateWizardComponentsForHook(Schema $schema, SiteCreateWizardHookEnum $hook): array
    {
        return [];
    }
}
