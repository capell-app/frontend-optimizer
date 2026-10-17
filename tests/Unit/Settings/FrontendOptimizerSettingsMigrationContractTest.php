<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Filament\Forms\Components\Select;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

it('installs page URL defaults and preserves configured settings through repeated upgrades', function (): void {
    $root = dirname(__DIR__, 3);
    DB::table('settings')->where('group', 'frontend_optimizer')->delete();
    $initial = require $root . '/database/settings/2026_05_24_000001_add_frontend_optimizer_settings.php';
    $initial->up();
    $payload = function (string $name): mixed {
        $stored = DB::table('settings')->where('group', 'frontend_optimizer')->where('name', $name)->value('payload');
        if (! is_string($stored)) {
            throw new RuntimeException('Expected a stored settings payload.');
        }

        return json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
    };
    expect($payload('profile_scope'))->toBe(OptimizationScope::PageUrl->value)
        ->and($payload('viewports'))->toContain('768x1024')
        ->and($payload('max_inline_css_bytes'))->toBe(100000);

    foreach (['profile_scope' => 'site', 'viewports' => ['800x600'], 'max_inline_css_bytes' => 32100] as $name => $value) {
        DB::table('settings')->where('group', 'frontend_optimizer')->where('name', $name)->update(['payload' => json_encode($value, JSON_THROW_ON_ERROR)]);
    }
    $initial->up();
    foreach ([
        '2026_07_13_000001_use_site_critical_css_scope.php',
        '2026_07_14_000001_use_page_url_generated_critical_css.php',
        '2026_07_14_000002_add_tablet_critical_css_viewport.php',
    ] as $file) {
        (require $root . '/database/settings/' . $file)->up();
    }
    expect($payload('profile_scope'))->toBe('site')
        ->and($payload('viewports'))->toBe(['800x600'])
        ->and($payload('max_inline_css_bytes'))->toBe(32100)
        ->and(config('capell-frontend-optimizer.scope'))->toBe(OptimizationScope::PageUrl->value);

    $livewire = new class extends Component implements HasSchemas
    {
        use InteractsWithSchemas;
    };
    $schema = Schema::make($livewire);
    $schema->components(FrontendOptimizerSettingsSchema::make($schema));
    $scope = $schema->getComponent('profile_scope', withHidden: true);
    if (! $scope instanceof Select) {
        throw new RuntimeException('Expected the profile scope select.');
    }
    expect($scope->getDefaultState())->toBe(OptimizationScope::PageUrl->value);
});
