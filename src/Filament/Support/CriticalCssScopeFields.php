<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Filament\Support;

use Capell\FrontendOptimizer\Actions\DescribeCriticalCssScopeAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

final class CriticalCssScopeFields
{
    /**
     * @return array<int, Component>
     */
    public static function make(string $level): array
    {
        return [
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
                    // A site has no site_id and a layout no layout_id, so only a stored attribute is read.
                    $stored = $record?->getAttributes() ?? [];
                    $siteId = array_key_exists('site_id', $root) ? $root['site_id'] : ($stored['site_id'] ?? null);
                    $layoutId = array_key_exists('layout_id', $root) ? $root['layout_id'] : ($stored['layout_id'] ?? null);

                    return DescribeCriticalCssScopeAction::run(
                        $level,
                        $record,
                        is_string($override) ? $override : null,
                        is_int($siteId) || is_string($siteId) ? $siteId : null,
                        is_int($layoutId) || is_string($layoutId) ? $layoutId : null,
                    );
                }),
        ];
    }
}
