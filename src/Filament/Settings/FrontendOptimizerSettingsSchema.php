<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Settings;

use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Admin\Filament\Support\HelperText;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\PlaywrightWaitStrategy;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Override;

final class FrontendOptimizerSettingsSchema implements HasSchema
{
    /** @return list<Component> */
    #[Override]
    public static function make(Schema $configurator): array
    {
        return [
            Section::make(__('capell-frontend-optimizer::settings.critical_css'))
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    HelperText::apply(
                        Toggle::make('enable_critical_css')
                            ->label(__('capell-frontend-optimizer::settings.enable_critical_css')),
                        'capell-frontend-optimizer::settings.enable_critical_css_helper',
                    ),
                    HelperText::apply(
                        Toggle::make('automatic_generation')
                            ->label(__('capell-frontend-optimizer::settings.automatic_generation')),
                        'capell-frontend-optimizer::settings.automatic_generation_helper',
                    ),
                    HelperText::apply(
                        Toggle::make('recapture_after_edits')
                            ->label(__('capell-frontend-optimizer::settings.recapture_after_edits')),
                        'capell-frontend-optimizer::settings.recapture_after_edits_helper',
                    ),
                ]),
            Section::make(__('capell-frontend-optimizer::settings.advanced'))
                ->key('advanced', isInheritable: false)
                ->columnSpanFull()
                ->columns(2)
                ->collapsed()
                ->schema([
                    Select::make('profile_scope')
                        ->label(__('capell-frontend-optimizer::settings.profile_scope'))
                        ->helperText(__('capell-frontend-optimizer::settings.profile_scope_helper'))
                        ->options([
                            OptimizationScope::Site->value => __('capell-frontend-optimizer::settings.scope_site'),
                            OptimizationScope::Layout->value => __('capell-frontend-optimizer::settings.scope_layout'),
                            OptimizationScope::PageUrl->value => __('capell-frontend-optimizer::settings.scope_page'),
                            OptimizationScope::RenderProfile->value => __('capell-frontend-optimizer::settings.scope_render_profile'),
                        ])
                        ->default(OptimizationScope::PageUrl->value),
                    TextInput::make('max_inline_css_bytes')
                        ->label(__('capell-frontend-optimizer::settings.max_inline_css_bytes'))
                        ->helperText(__('capell-frontend-optimizer::settings.max_inline_css_bytes_helper'))
                        ->integer()
                        ->minValue(1),
                    TagsInput::make('viewports')
                        ->label(__('capell-frontend-optimizer::settings.viewports'))
                        ->helperText(__('capell-frontend-optimizer::settings.viewports_helper'))
                        ->columnSpanFull(),
                    TextInput::make('fold_multiplier')
                        ->label(__('capell-frontend-optimizer::settings.fold_multiplier'))
                        ->helperText(__('capell-frontend-optimizer::settings.fold_multiplier_helper'))
                        ->numeric()
                        ->minValue(0.1),
                    TextInput::make('extra_fold_pixels')
                        ->label(__('capell-frontend-optimizer::settings.extra_fold_pixels'))
                        ->helperText(__('capell-frontend-optimizer::settings.extra_fold_pixels_helper'))
                        ->integer()
                        ->minValue(0),
                    Select::make('playwright_wait_strategy')
                        ->label(__('capell-frontend-optimizer::settings.playwright_wait_strategy'))
                        ->helperText(__('capell-frontend-optimizer::settings.playwright_wait_strategy_helper'))
                        ->options(PlaywrightWaitStrategy::class),
                    TextInput::make('playwright_timeout')
                        ->label(__('capell-frontend-optimizer::settings.playwright_timeout'))
                        ->helperText(__('capell-frontend-optimizer::settings.playwright_timeout_helper'))
                        ->integer()
                        ->minValue(1)
                        ->suffix(__('capell-admin::form.seconds')),
                ]),
        ];
    }
}
