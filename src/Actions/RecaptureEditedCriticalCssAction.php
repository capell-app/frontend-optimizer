<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Theme;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CriticalCssReleaseFence;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Queues a new capture for the styles in use that were made before the last edit of this page, layout or theme.
 *
 * @method static int run(Model $edited)
 */
final class RecaptureEditedCriticalCssAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $edited): int
    {
        $editedAt = $this->editedAt($edited);
        $addresses = $edited instanceof Pageable ? $this->addresses($edited) : [];
        $queued = 0;

        $this->capturedBefore($edited, $editedAt)->lazyById(100)
            ->filter(fn (FrontendCriticalCssArtifact $artifact): bool => $this->shows($artifact, $edited, $addresses))
            ->each(function (FrontendCriticalCssArtifact $artifact) use (&$queued): void {
                $queued += $this->queue($artifact) ? 1 : 0;
            });

        return $queued;
    }

    private function editedAt(Model $edited): DateTimeInterface
    {
        $times = [$edited->getAttribute('updated_at')];

        if ($edited instanceof Pageable) {
            $times[] = $edited->translations()->max('updated_at');
        }

        $latest = collect($times)
            ->filter(static fn (mixed $time): bool => $time instanceof DateTimeInterface || (is_string($time) && $time !== ''))
            ->map(static fn (mixed $time): CarbonImmutable => CarbonImmutable::parse($time))
            ->max();

        return $latest instanceof CarbonImmutable ? $latest : CarbonImmutable::now();
    }

    /** @return Builder<FrontendCriticalCssArtifact> */
    private function capturedBefore(Model $edited, DateTimeInterface $editedAt): Builder
    {
        return FrontendCriticalCssArtifact::query()
            // Styles that are being made, or failed, are seen to already.
            ->where('status', OptimizationStatus::Generated->value)
            ->where('generated_at', '<=', $editedAt)
            ->where(static function (Builder $query) use ($edited): void {
                // Styles shared by a layout or a site are few. The rest name the records they belong to.
                $query->whereIn('scope', [OptimizationScope::Site->value, OptimizationScope::Layout->value])
                    ->orWhere('signature->context->' . match (true) {
                        $edited instanceof Layout => 'layout',
                        $edited instanceof Theme => 'theme',
                        default => 'page',
                    } . '->id', $edited->getKey());
            })
            ->with(['renderProfiles' => static fn (Relation $profiles): Relation => $profiles->latest('last_selected_at')->latest('id')]);
    }

    /** @param list<string> $addresses */
    private function shows(FrontendCriticalCssArtifact $artifact, Model $edited, array $addresses): bool
    {
        $key = $edited->getKey();
        $id = is_scalar($key) ? (string) $key : '';
        $named = static fn (mixed $value): bool => is_scalar($value) && (string) $value === $id;
        $context = $artifact->signature['context'] ?? [];

        if ($edited instanceof Theme) {
            return $named(data_get($context, 'theme.id'));
        }

        $sampled = collect(is_array($sampled = data_get($context, 'critical_css_coverage')) ? $sampled : []);

        if ($edited instanceof Layout) {
            return $named(data_get($context, 'layout.id'))
                || $sampled->contains(static fn (mixed $page): bool => $named(data_get($page, 'layout_id')));
        }

        $type = $edited->getMorphClass();

        return ($named(data_get($context, 'page.id')) && data_get($context, 'page.type') === $type)
            || $sampled->contains(static fn (mixed $page): bool => $named(data_get($page, 'pageable_id')) && data_get($page, 'pageable_type') === $type)
            || array_intersect($artifact->coverageUrls(), $addresses) !== [];
    }

    /** @return list<string> */
    private function addresses(Pageable $page): array
    {
        return array_values($page->pageUrls()->get()->map(static function (Model $pageUrl): string {
            try {
                return $pageUrl instanceof PageUrl ? rtrim($pageUrl->fullUrl(), '/') : '';
            } catch (Throwable) {
                // An address without a domain is on no page that was captured.
                return '';
            }
        })->filter()->all());
    }

    private function queue(FrontendCriticalCssArtifact $artifact): bool
    {
        $profile = $artifact->renderProfiles->first(fn (FrontendRenderProfile $profile): bool => $this->isInUse($profile));

        if (! $profile instanceof FrontendRenderProfile || ! $this->claim($artifact)) {
            return false;
        }

        $job = new GenerateCriticalCssJob(
            criticalCssArtifactId: $artifact->id,
            renderProfileId: $profile->id,
            releaseIdentity: resolve(CriticalCssReleaseFence::class)->workerReleaseIdentity(),
            renderProfileHash: $profile->hash,
            criticalCssArtifactHash: $artifact->hash,
        );
        $job->recapture = true;
        dispatch($job);

        return true;
    }

    /**
     * An edit of a page and one of its layout must not queue the same capture twice. The styles keep their status, so
     * visitors are given them until the new ones are made. A capture the queue lost can be asked for again.
     */
    private function claim(FrontendCriticalCssArtifact $artifact): bool
    {
        return FrontendCriticalCssArtifact::query()
            ->whereKey($artifact->getKey())
            ->where('status', OptimizationStatus::Generated->value)
            ->where(static fn (Builder $query): Builder => $query
                ->whereNull('last_generation_attempt_at')
                ->orWhereColumn('last_generation_attempt_at', '<=', 'generated_at')
                ->orWhere('last_generation_attempt_at', '<', now()->subHour()))
            ->update(['last_generation_attempt_at' => now()]) === 1;
    }

    /** Profiles of an earlier release or setting stay until the clean-up. No visitor is given their styles. */
    private function isInUse(FrontendRenderProfile $profile): bool
    {
        return $profile->selection_key === null || FrontendRenderProfile::query()
            ->where('selection_key', $profile->selection_key)
            ->latest('last_selected_at')
            ->latest('id')
            ->value('id') === $profile->id;
    }
}
