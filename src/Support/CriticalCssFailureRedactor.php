<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Support\Str;

final class CriticalCssFailureRedactor
{
    public function redact(string $message): string
    {
        $redacted = preg_replace('/https?:\/\/[^\s"\']+/', '[url redacted]', $message) ?? '';
        $redacted = preg_replace('/\b(Bearer|Basic)\s+[^\s,;]+/i', '$1 [redacted]', $redacted) ?? '';
        $redacted = preg_replace('/\b(token|secret|password|api[_-]?key)\s*[:=]\s*[^\s,;&]+/i', '$1=[redacted]', $redacted) ?? '';

        return Str::limit(trim($redacted), 1_000, '...');
    }
}
