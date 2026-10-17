<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Support;

use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Illuminate\Support\Facades\Storage;
use Override;
use RuntimeException;

final class PausedCriticalCssTestGenerator implements CriticalCssGenerator
{
    public int $calls = 0;

    public bool $fail = false;

    #[Override]
    public function generate(FrontendCriticalCssArtifact $artifact): string
    {
        $this->calls++;

        if ($this->fail) {
            throw new RuntimeException('Critical CSS capture failed.');
        }

        $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
        $css = 'body{color:#111}' . str_repeat('/* capture */', 30);
        Storage::disk('local')->put($path, $css);
        Storage::disk('local')->put($path . '.json', json_encode([
            'expected_stylesheet_paths' => ['/build/frontend.css'],
            'activated_stylesheet_paths' => ['/build/frontend.css'],
            'readable_stylesheet_paths' => ['/build/frontend.css'],
            'stylesheet_rule_count' => 100,
            'output_bytes' => strlen($css),
            'output_sha256' => hash('sha256', $css),
        ], JSON_THROW_ON_ERROR));

        return $path;
    }
}
