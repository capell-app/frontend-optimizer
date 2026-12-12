<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

it('shows Critical CSS on a layout only to someone with developer tools switched on, and keeps its stored setting when someone else saves', function (): void {
    $permissions = ['ViewAny:Layout', 'View:Layout', 'Update:Layout'];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $layout = Layout::factory()->createOne(['meta' => ['frontend_optimizer' => ['profile_scope' => 'site']]]);
    expect(data_get($layout->refresh()->meta, 'frontend_optimizer.profile_scope'))->toBe('site');

    $editor = $this->createUserWithPermission($permissions);
    $this->actingAs($editor);

    Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])
        ->assertSuccessful()
        ->assertDontSeeText(__('capell-frontend-optimizer::settings.critical_css'))
        // A changed value sent by hand is ignored: the stored setting is what saves.
        ->set('data.meta.frontend_optimizer', ['profile_scope' => 'page_url'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(data_get($layout->refresh()->meta, 'frontend_optimizer.profile_scope'))->toBe('site');

    $editor->forceFill([DeveloperTools::COLUMN => true])->save();

    Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeText(__('capell-frontend-optimizer::settings.critical_css'));
});
