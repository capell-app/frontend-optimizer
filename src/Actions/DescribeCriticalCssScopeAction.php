<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class DescribeCriticalCssScopeAction
{
    use AsFake;
    use AsObject;

    public function handle(string $level, ?Model $record, ?string $override, int|string|null $siteId, int|string|null $layoutId): string
    {
        $site = $level === 'site' ? $record : SiteScope::applyForCurrentActor(Site::query(), 'id')->find($siteId);
        $layout = $level === 'layout' ? $record : null;

        if ($level === 'page') {
            $layout = Layout::query()->find($layoutId) ?? ($site instanceof Site && $site->isRelation('layout') ? $site->getRelationValue('layout') : null);

            if (! $layout instanceof Layout) {
                $defaultKey = config('capell-frontend.default_layout', 'default');
                $layout = is_string($defaultKey) && $defaultKey !== '' ? Layout::query()->where('key', $defaultKey)->first() : null;
            }
        }

        // A forged unsaved selector must not expose another site's layout name.
        if ($layout instanceof Layout && $layout->site_id !== null && ! SiteScope::actorCanUseSite(auth()->user(), Site::query()->findOrFail($layout->site_id))) {
            $layout = null;
        }

        $currentScope = is_string($override) ? OptimizationScope::tryFrom($override) : null;
        $pageScope = $level === 'page' ? $currentScope : null;
        $layoutScope = $level === 'layout' ? $currentScope : $this->scope($layout);
        $siteScope = $level === 'site' ? $currentScope : $this->scope($site);
        $globalScope = resolve(CriticalCssSettings::class)->scope();
        $effective = ResolveOptimizationScopeAction::run($layoutScope, $siteScope ?? $globalScope, $pageScope);
        [$source, $model] = match (true) {
            $pageScope !== null => ['page', $record],
            $layoutScope !== null => ['layout', $layout],
            $siteScope !== null => ['site', $site],
            default => ['global', null],
        };
        $name = $model?->getAttribute('name');
        $name = is_string($name) ? $name : '';

        $sourceLabel = $source === 'global'
            ? __('capell-frontend-optimizer::settings.scope_source_global')
            : __('capell-frontend-optimizer::settings.scope_named_source', ['level' => (string) __('capell-frontend-optimizer::settings.scope_level_' . $source), 'name' => $name]);
        $saved = data_get($record?->getAttribute('meta'), 'frontend_optimizer.profile_scope');
        $pending = ($override ?: null) !== ($saved ?: null);

        return __('capell-frontend-optimizer::settings.scope_effective_summary', [
            'scope' => __('capell-frontend-optimizer::settings.' . match ($effective) {
                OptimizationScope::Site => 'scope_site',
                OptimizationScope::Layout => 'scope_layout',
                OptimizationScope::PageUrl => 'scope_page',
                OptimizationScope::RenderProfile => 'scope_render_profile',
            }),
            'source' => $sourceLabel,
        ]) . ($pending ? ' — ' . __('capell-frontend-optimizer::settings.scope_pending') : '');
    }

    private function scope(?Model $model): ?OptimizationScope
    {
        $value = data_get($model?->getAttribute('meta'), 'frontend_optimizer.profile_scope');

        return is_string($value) ? OptimizationScope::tryFrom($value) : null;
    }
}
