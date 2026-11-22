<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Exceptions;

use RuntimeException;

/**
 * Raised before any generation state changes when another critical CSS browser is
 * already running on this installation. Two browsers on a small host each slow the
 * other's navigation past its timeout, so generation waits its turn instead.
 *
 * This is not a failure: callers defer the work without spending an attempt.
 */
final class CriticalCssGeneratorBusyException extends RuntimeException {}
