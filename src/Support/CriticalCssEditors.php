<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Support\Permissions\DeveloperTools;
use Filament\Forms\Components\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Critical CSS settings are for developers: people with developer tools shown on their account,
 * and the super admin. Everyone else does not see them, and saving a form keeps their stored values.
 */
final class CriticalCssEditors
{
    public static function allows(): bool
    {
        return DeveloperTools::shownTo(auth()->user());
    }

    /**
     * For everyone else: a hidden field that always saves the stored value at the meta path, so
     * saving the form neither drops nor changes a developer's Critical CSS settings.
     */
    public static function keepStored(string $name, string $metaPath): Hidden
    {
        return Hidden::make($name)
            ->dehydratedWhenHidden()
            ->dehydrateStateUsing(static fn (?Model $record): mixed => $record instanceof Model
                ? data_get($record->getAttribute('meta'), $metaPath)
                : null);
    }
}
