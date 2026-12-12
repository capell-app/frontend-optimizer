<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\FrontendOptimizer\Filament\Configurators\Types\FrontendOptimizerPageTypeConfigurator;
use Capell\FrontendOptimizer\Tests\Fixtures\FrontendOptimizerSchemaHarness;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

uses(CreatesAdminUser::class);

function frontendOptimizerPageTypeFrontendTab(): Tab
{
    $schema = Schema::make(new FrontendOptimizerSchemaHarness)->operation('edit')->model(new Blueprint);
    $schema->components(array_map(static function (mixed $component): Component {
        if (! $component instanceof Component) {
            throw new RuntimeException('The configured form must contain schema components.');
        }

        return $component;
    }, (new FrontendOptimizerPageTypeConfigurator)->make($schema)));
    $preparedTab = collect($schema->getFlatComponents(withHidden: true))
        ->first(fn (mixed $component): bool => $component instanceof Tab && $component->getKey() === 'frontend');
    expect($preparedTab)->toBeInstanceOf(Tab::class);
    assert($preparedTab instanceof Tab);

    return $preparedTab;
}

/** @return array<int, string> */
function frontendOptimizerPageTypeFieldNames(): array
{
    return frontendOptimizerComponentNames(frontendOptimizerPageTypeFrontendTab()->getChildComponents());
}

it('adds critical css controls to the page type frontend tab for someone with developer tools switched on, without replacing core rendering controls', function (): void {
    $this->actingAs($this->createUser([DeveloperTools::COLUMN => true]));

    $componentNames = frontendOptimizerPageTypeFieldNames();

    expect($componentNames)->toContain(
        'component',
        'meta.cache_time',
        'meta.cache_frequency',
        'disable_visit_logs',
        'frontend_optimizer.disable_critical_css',
        'accessible',
        'listable',
        'sitemap',
        'with_next_prev',
        'layout_editable',
    );
});

it('replaces the critical css control on the page type with a hidden stored value for someone who is not a developer', function (): void {
    $this->actingAsUser();

    $optOut = collect(frontendOptimizerFlattenComponents(frontendOptimizerPageTypeFrontendTab()->getChildComponents()))
        ->first(static fn (mixed $component): bool => $component instanceof Field && $component->getName() === 'frontend_optimizer.disable_critical_css');

    expect($optOut)->toBeInstanceOf(Hidden::class)
        ->and(frontendOptimizerPageTypeFieldNames())->toContain('disable_visit_logs');
});

/**
 * @param  array<int, mixed>  $components
 * @return array<int, string>
 */
function frontendOptimizerComponentNames(array $components): array
{
    /** @var array<int, string> $componentNames */
    $componentNames = collect(frontendOptimizerFlattenComponents($components))
        ->map(static function (mixed $component): ?string {
            if (! is_object($component) || ! method_exists($component, 'getName')) {
                return null;
            }

            $name = $component->getName();

            return is_string($name) ? $name : null;
        })
        ->filter(static fn (?string $name): bool => is_string($name))
        ->values()
        ->all();

    return $componentNames;
}

/**
 * @param  array<int, mixed>  $components
 * @return array<int, mixed>
 */
function frontendOptimizerFlattenComponents(array $components): array
{
    $flattened = [];

    foreach ($components as $component) {
        $flattened[] = $component;
        if (! is_object($component)) {
            continue;
        }

        if (! method_exists($component, 'getChildComponents')) {
            continue;
        }

        array_push($flattened, ...frontendOptimizerFlattenComponents($component->getChildComponents()));
    }

    return $flattened;
}
