<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

/**
 * The loopback origin that critical CSS capture and the status repair use to
 * reach this host's origin renderer without going through the edge. It is read
 * from an env-backed config key so every process sharing the application
 * environment resolves it; a process-level variable still wins for callers that
 * set one explicitly.
 */
final class PrivateRequestOrigin
{
    public function value(): ?string
    {
        $fromEnvironment = getenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');

        if (is_string($fromEnvironment) && $fromEnvironment !== '') {
            return $fromEnvironment;
        }

        $configured = config('capell-frontend-optimizer.playwright.private_request_origin');

        return is_string($configured) && $configured !== '' ? $configured : null;
    }
}
