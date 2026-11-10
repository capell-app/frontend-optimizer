<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\PersistRenderProfileAction;
use Capell\FrontendOptimizer\Actions\ResolveRenderProfileAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;

it('preserves generated critical css state when the same profile is persisted again', function (): void {
    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('base', '/build/base.css')],
    );

    $profile = PersistRenderProfileAction::run($profileData, 'capell/frontend-optimizer/manifests/old.json');
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/profile.css',
        'generated_at' => now(),
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    $persistedProfile = PersistRenderProfileAction::run($profileData, 'capell/frontend-optimizer/manifests/new.json');

    expect($persistedProfile->critical_css_path)->toBe('capell/frontend-optimizer/critical-css/profile.css')
        ->and($persistedProfile->status)->toBe(OptimizationStatus::Generated->value)
        ->and($persistedProfile->manifest)->toBe(['path' => 'capell/frontend-optimizer/manifests/new.json']);
});

it('preserves an existing manifest path when persistence does not store a new manifest', function (): void {
    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('base', '/build/base.css')],
    );

    PersistRenderProfileAction::run($profileData, 'capell/frontend-optimizer/manifests/profile.json');

    $persistedProfile = PersistRenderProfileAction::run($profileData);

    expect($persistedProfile->manifest)->toBe(['path' => 'capell/frontend-optimizer/manifests/profile.json']);
});

it('refreshes the selection time of the current profile at most once per refresh window', function (): void {
    $this->freezeTime();
    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('base', '/build/base.css')],
    );

    $created = PersistRenderProfileAction::run($profileData);
    $createdAt = $created->last_selected_at?->getTimestamp() ?? 0;

    $this->travel(PersistRenderProfileAction::SelectionRefreshSeconds - 1)->seconds();
    expect(PersistRenderProfileAction::run($profileData)->last_selected_at?->getTimestamp())->toBe($createdAt);

    $this->travel(2)->seconds();
    $refreshed = PersistRenderProfileAction::run($profileData);

    expect($refreshed->last_selected_at?->getTimestamp())->toBeGreaterThan($createdAt)
        ->and($refreshed->fresh()?->last_selected_at?->getTimestamp())->toBe($refreshed->last_selected_at?->getTimestamp());
});
