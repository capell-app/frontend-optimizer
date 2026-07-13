<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Support;

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;

final class CriticalCssScopeFields
{
    /**
     * @return array<int, Component>
     */
    public static function make(string $level, bool $includePageOptions = false): array
    {
        $fields = [
            Select::make('profile_scope')
                ->label(__('capell-frontend-optimizer::settings.profile_scope'))
                ->options([
                    OptimizationScope::Site->value => __('capell-frontend-optimizer::settings.scope_site'),
                    OptimizationScope::Layout->value => __('capell-frontend-optimizer::settings.scope_layout'),
                    OptimizationScope::PageUrl->value => __('capell-frontend-optimizer::settings.scope_page'),
                ])
                ->placeholder(__('capell-frontend-optimizer::settings.scope_inherit'))
                ->helperText(__('capell-frontend-optimizer::settings.scope_inherit_helper'))
                ->native(false),
            Placeholder::make('effective_scope_source')
                ->label(__('capell-frontend-optimizer::settings.effective_scope_source'))
                ->content(static function (?Model $record) use ($level): string {
                    $scope = data_get($record?->getAttribute('meta'), 'frontend_optimizer.profile_scope');

                    if (is_string($scope) && OptimizationScope::tryFrom($scope) instanceof OptimizationScope) {
                        return __('capell-frontend-optimizer::settings.scope_source_override', ['level' => $level]);
                    }

                    return __('capell-frontend-optimizer::settings.scope_source_inherited', [
                        'source' => match ($level) {
                            'page' => __('capell-frontend-optimizer::settings.scope_source_layout_site_global'),
                            'layout' => __('capell-frontend-optimizer::settings.scope_source_site_global'),
                            default => __('capell-frontend-optimizer::settings.scope_source_global'),
                        },
                    ]);
                }),
        ];

        if ($includePageOptions) {
            $fields[] = Toggle::make('canonical_critical_css')
                ->label(__('capell-frontend-optimizer::settings.canonical_critical_css'))
                ->helperText(__('capell-frontend-optimizer::settings.canonical_critical_css_helper'));
            $fields[] = Toggle::make('unique_critical_css')
                ->label(__('capell-frontend-optimizer::settings.unique_critical_css'))
                ->helperText(__('capell-frontend-optimizer::settings.unique_critical_css_helper'));
            $fields[] = Toggle::make('disable_critical_css')
                ->label(__('capell-frontend-optimizer::settings.disable_critical_css'))
                ->helperText(__('capell-frontend-optimizer::settings.disable_critical_css_helper'));
        }

        return $fields;
    }
}
