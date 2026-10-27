<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Support;

use Capell\FrontendOptimizer\Actions\DescribeCriticalCssScopeAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

final class CriticalCssScopeFields
{
    /**
     * @return array<int, Component>
     */
    public static function make(string $level, bool $includePageOptions = false): array
    {
        $fields = [
            Select::make('profile_scope')->live()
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
                ->content(static function (Get $get, ?Model $record) use ($level): string {
                    $root = $get('../../');
                    $root = is_array($root) ? $root : [];

                    $override = $get('profile_scope');
                    $siteId = array_key_exists('site_id', $root) ? $root['site_id'] : $record?->getAttribute('site_id');
                    $layoutId = array_key_exists('layout_id', $root) ? $root['layout_id'] : $record?->getAttribute('layout_id');

                    return DescribeCriticalCssScopeAction::run(
                        $level,
                        $record,
                        is_string($override) ? $override : null,
                        is_int($siteId) || is_string($siteId) ? $siteId : null,
                        is_int($layoutId) || is_string($layoutId) ? $layoutId : null,
                    );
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
