<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Filament\Settings\FrontendOptimizerSettingsSchema;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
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
