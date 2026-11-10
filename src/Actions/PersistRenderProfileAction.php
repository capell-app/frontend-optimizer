<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Data\RenderProfileData;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\RenderProfileSelectionKey;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static FrontendRenderProfile run(RenderProfileData $profile, ?string $manifestPath = null)
 */
class PersistRenderProfileAction
{
    use AsFake;
    use AsObject;

    /**
     * Live renders refresh a profile's selection time at most this often, so the
     * most recently selected profile is the one the live release is serving
     * without a write on every request.
     */
    public const int SelectionRefreshSeconds = 600;

    public function __construct(private readonly RenderProfileSelectionKey $selectionKey) {}

    public function handle(RenderProfileData $profile, ?string $manifestPath = null): FrontendRenderProfile
    {
        $selectionKey = $this->selectionKey->resolve($profile->scope->value, $profile->signature);
        $values = [
            'critical_css_path' => null,
            'label' => $profile->label,
            'last_selected_at' => now(),
            'manifest' => $manifestPath === null ? null : ['path' => $manifestPath],
            'scope' => $profile->scope->value,
            'selection_key' => $selectionKey,
            'signature' => $profile->signature,
            'status' => OptimizationStatus::Pending->value,
        ];

        $renderProfile = FrontendRenderProfile::query()->firstOrCreate(
            ['hash' => $profile->hash],
            $values,
        );

        if ($renderProfile->wasRecentlyCreated) {
            return $renderProfile;
        }

        $isCurrentSelection = FrontendRenderProfile::query()
            ->where('selection_key', $selectionKey)
            ->latest('last_selected_at')
            ->latest('id')
            ->value('id') === $renderProfile->getKey();

        if ($isCurrentSelection) {
            $this->refreshSelection($renderProfile);
        }

        $values = [
            'label' => $profile->label,
            'last_selected_at' => $isCurrentSelection ? $renderProfile->last_selected_at : now(),
            'scope' => $profile->scope->value,
            'selection_key' => $selectionKey,
            'signature' => $profile->signature,
        ];

        if ($manifestPath !== null) {
            $values['manifest'] = ['path' => $manifestPath];
        }

        $renderProfile->fill($values);

        if ($renderProfile->isDirty()) {
            $renderProfile->save();
        }

        return $renderProfile;
    }

    private function refreshSelection(FrontendRenderProfile $renderProfile): void
    {
        $refreshedAt = now();
        $threshold = $refreshedAt->copy()->subSeconds(self::SelectionRefreshSeconds);

        if ($renderProfile->last_selected_at !== null && $renderProfile->last_selected_at->greaterThan($threshold)) {
            return;
        }

        $updated = FrontendRenderProfile::query()
            ->whereKey($renderProfile->getKey())
            ->where(static function (Builder $query) use ($threshold): void {
                $query->whereNull('last_selected_at')
                    ->orWhere('last_selected_at', '<=', $threshold);
            })
            ->update(['last_selected_at' => $refreshedAt]);

        if ($updated === 1) {
            $renderProfile->last_selected_at = $refreshedAt;
            $renderProfile->syncOriginalAttribute('last_selected_at');
        }
    }
}
