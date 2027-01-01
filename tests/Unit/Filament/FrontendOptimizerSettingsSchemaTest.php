<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component as LivewireComponent;
use PHPUnit\Framework\Assert;

it('adds translated helper text to technical optimizer settings', function (): void {
    $livewire = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;
    };
    $schema = Schema::make($livewire);
    $schema->components(FrontendOptimizerSettingsSchema::make($schema));

    $components = array_values(array_filter(
        $schema->getComponents(),
        static fn (mixed $component): bool => $component instanceof Component,
    ));
    $components = flattenFrontendOptimizerSettingsComponents($components);

    $helperTranslations = [
        'profile_scope' => __('capell-frontend-optimizer::settings.profile_scope_helper'),
        'max_inline_css_bytes' => __('capell-frontend-optimizer::settings.max_inline_css_bytes_helper'),
        'fold_multiplier' => __('capell-frontend-optimizer::settings.fold_multiplier_helper'),
        'extra_fold_pixels' => __('capell-frontend-optimizer::settings.extra_fold_pixels_helper'),
        'playwright_wait_strategy' => __('capell-frontend-optimizer::settings.playwright_wait_strategy_helper'),
        'playwright_timeout' => __('capell-frontend-optimizer::settings.playwright_timeout_helper'),
    ];

    foreach ($helperTranslations as $field => $translation) {
        expect($translation)
            ->toBeString()
            ->not->toBeEmpty()
            ->not->toBe("capell-frontend-optimizer::settings.{$field}_helper");

        $component = collect($components)
            ->first(fn (mixed $component): bool => $component instanceof Component
                && method_exists($component, 'getName')
                && $component->getName() === $field);

        Assert::assertInstanceOf(Component::class, $component);

        if ($field === 'profile_scope' || $field === 'playwright_wait_strategy') {
            Assert::assertInstanceOf(Select::class, $component);
        } else {
            Assert::assertInstanceOf(TextInput::class, $component);
        }

        expect(frontendOptimizerHelperText($component))->toBe($translation);
    }
});

it('names every way of grouping pages in the language of the reader', function (): void {
    app()->setLocale('de');
    $livewire = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;
    };
    $schema = Schema::make($livewire);
    $schema->components(FrontendOptimizerSettingsSchema::make($schema));

    $select = collect(flattenFrontendOptimizerSettingsComponents(array_values(array_filter(
        $schema->getComponents(),
        static fn (mixed $component): bool => $component instanceof Component,
    ))))->first(static fn (Component $component): bool => $component instanceof Select && $component->getName() === 'profile_scope');

    Assert::assertInstanceOf(Select::class, $select);
    $options = $select->getOptions();

    foreach (OptimizationScope::cases() as $scope) {
        expect($options)->toHaveKey($scope->value)
            ->and($options[$scope->value])->not->toBe($scope->name)->not->toContain('::');
    }

    expect($options[OptimizationScope::Layout->value])->toBe(__('capell-frontend-optimizer::settings.scope_layout', locale: 'de'));
});

it('keeps the generator tuning fields in a collapsed Advanced section at the end', function (): void {
    $livewire = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;
    };
    $schema = Schema::make($livewire);
    $schema->components(FrontendOptimizerSettingsSchema::make($schema));

    $topLevel = array_values(array_filter(
        $schema->getComponents(),
        static fn (mixed $component): bool => $component instanceof Component,
    ));
    $advanced = end($topLevel);

    Assert::assertInstanceOf(Section::class, $advanced);
    expect($advanced->getHeading())->toBe(__('capell-frontend-optimizer::settings.advanced'))
        ->and($advanced->getKey(isAbsolute: false))->toBe('advanced')
        ->and($advanced->isCollapsed())->toBeTrue();

    $fieldNames = collect(flattenFrontendOptimizerSettingsComponents(array_values(array_filter(
        $advanced->getChildComponents(),
        static fn (mixed $child): bool => $child instanceof Component,
    ))))
        ->filter(static fn (Component $component): bool => $component instanceof Field)
        ->map(static fn (Field $field): string => $field->getName())
        ->values()
        ->all();

    expect($fieldNames)->toBe([
        'profile_scope',
        'max_inline_css_bytes',
        'viewports',
        'fold_multiplier',
        'extra_fold_pixels',
        'playwright_wait_strategy',
        'playwright_timeout',
    ]);
});

function frontendOptimizerHelperText(Component $component): string
{
    $belowContent = $component->getChildComponents('below_content');

    Assert::assertCount(1, $belowContent);
    Assert::assertInstanceOf(Text::class, $belowContent[0]);

    $content = $belowContent[0]->getContent();
    Assert::assertIsString($content);

    return $content;
}

/**
 * @param  array<array-key, Component>  $components
 * @return list<Component>
 */
function flattenFrontendOptimizerSettingsComponents(array $components): array
{
    /** @var list<Component> $flattenedComponents */
    $flattenedComponents = [];

    foreach ($components as $component) {
        $flattenedComponents[] = $component;
        $childComponents = array_values(array_filter(
            $component->getChildComponents(),
            static fn (mixed $childComponent): bool => $childComponent instanceof Component,
        ));

        array_push($flattenedComponents, ...flattenFrontendOptimizerSettingsComponents($childComponents));
    }

    return $flattenedComponents;
}
