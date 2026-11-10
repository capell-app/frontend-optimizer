<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck;

it('keeps diagnostic identities while naming checks by package and purpose', function (): void {
    $results = FrontendOptimizerHealthCheck::runDiagnostics();
    $existingIds = [
        'legacy.frontend.optimizer.asset.renderer.binding',
        'legacy.frontend.optimizer.manifest.storage',
        'legacy.frontend.optimizer.critical.css.storage',
        'legacy.frontend.optimizer.critical.css.generator',
        'legacy.frontend.optimizer.generation.queue.driver',
        'frontend-optimizer.artifact-storage',
        'frontend-optimizer.artifact-state.disabled',
        'frontend-optimizer.artifact-state.empty',
    ];

    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $displayName = is_array($manifest) && is_string($manifest['displayName'] ?? null) ? $manifest['displayName'] : '';

    expect($displayName)->toBe('Frontend Optimiser');

    expect($results)->not->toBeEmpty();

    foreach ($results as $result) {
        expect($result->label)->toStartWith($displayName . ': ')
            ->not->toMatch('/morph|contributor|registry|binding|runtime surfaces/i');
        expect($existingIds)->toContain($result->id);
    }
});
