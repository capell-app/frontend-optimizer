<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\FrontendOptimizer\Filament\Support\CriticalCssScopeFields;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\SchemaStateHarness;
use Filament\Forms\Components\Placeholder;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

uses(CreatesAdminUser::class);

it('shows the winning inherited scope and responds to unsaved overrides and layout changes', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->create(['name' => 'Main site', 'meta' => ['frontend_optimizer' => ['profile_scope' => 'site']]]);
    $layout = Layout::factory()->create(['name' => 'Landing layout', 'site_id' => $site->id, 'meta' => ['frontend_optimizer' => ['profile_scope' => 'layout']]]);
    $page = Page::factory()->create(['name' => 'Offer page', 'site_id' => $site->id, 'layout_id' => $layout->id]);
    $harness = new SchemaStateHarness;
    $schema = Schema::make($harness)->model($page)->statePath('data')->components([Section::make()->statePath('meta.frontend_optimizer')->schema(CriticalCssScopeFields::make('page'))]);
    $schema->fill(['site_id' => $site->id, 'layout_id' => $layout->id, 'meta' => ['frontend_optimizer' => ['profile_scope' => null]]]);

    $summary = collect($schema->getFlatComponents())->first(fn ($component): bool => $component instanceof Placeholder && $component->getName() === 'effective_scope_source');
    expect($summary)->toBeInstanceOf(Placeholder::class);
    assert($summary instanceof Placeholder);
    expect($summary->getContent())->toContain('Landing layout', __('capell-frontend-optimizer::settings.scope_layout'));
    $harness->data['meta'] = ['frontend_optimizer' => ['profile_scope' => 'page_url']];
    expect($summary->getContent())->toContain('Offer page', __('capell-frontend-optimizer::settings.scope_page'), __('capell-frontend-optimizer::settings.scope_pending'));
    $harness->data['meta'] = ['frontend_optimizer' => ['profile_scope' => null]];
    $harness->data['layout_id'] = null;
    expect($summary->getContent())->toContain('Main site', __('capell-frontend-optimizer::settings.scope_site'));
    $site->update(['meta' => []]);
    expect($summary->getContent())->toContain(__('capell-frontend-optimizer::settings.scope_source_global'));
});
