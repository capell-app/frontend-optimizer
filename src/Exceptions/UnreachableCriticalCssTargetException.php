<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Exceptions;

use RuntimeException;

/**
 * Raised when a critical CSS target can never be captured, however often the
 * generation is retried: the URL returns a non-success status, or it redirects
 * away from its validated location.
 *
 * This is a terminal condition, not a transient fault. Callers must record the
 * failure and stop, rather than releasing the work back onto the retry path.
 */
final class UnreachableCriticalCssTargetException extends RuntimeException {}
