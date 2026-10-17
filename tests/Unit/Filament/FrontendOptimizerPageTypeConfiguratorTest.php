<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\FrontendOptimizer\Filament\Configurators\Types\FrontendOptimizerPageTypeConfigurator;
use Capell\FrontendOptimizer\Tests\Fixtures\FrontendOptimizerSchemaHarness;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

it('adds critical css controls to the page type frontend tab without replacing core rendering controls', function (): void {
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

    $componentNames = frontendOptimizerComponentNames($preparedTab->getChildComponents());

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
