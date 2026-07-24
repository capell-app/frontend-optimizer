<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

final class RenderProfileSelectionKey
{
    /** @param array<array-key, mixed> $signature */
    public function resolve(string $scope, array $signature): string
    {
        $context = $signature['context'] ?? [];

        if (! is_array($context)) {
            $context = [];
        }

        foreach (['site', 'layout', 'page', 'theme'] as $segment) {
            if (is_array($context[$segment] ?? null)) {
                unset($context[$segment]['updated_at']);
            }
        }

        ksort($context);

        return hash('sha256', json_encode([
            'context' => $context,
            'scope' => $scope,
        ], JSON_THROW_ON_ERROR));
    }
}
