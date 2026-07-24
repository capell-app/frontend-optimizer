<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

final class CriticalCssInlineFormatter
{
    private const string STABILITY_RESET_CSS = 'body { margin: 0; }';

    public function format(string $css): string
    {
        return str_ireplace(
            '</style',
            '<\\/style',
            self::STABILITY_RESET_CSS . PHP_EOL . $this->sanitize($css),
        );
    }

    private function sanitize(string $css): string
    {
        $css = preg_replace(
            '/\s*\.\\\\@container,\s*\.\\\\\[container-type\\\\:inline-size\\\\\]\s*\{\s*container-type:\s*inline-size;\s*\}/',
            '',
            $css,
        ) ?? $css;

        return preg_replace(
            '/\s+and\s+\(not\s+\(margin-trim:\s*inline\)\)/',
            ' and (not (color:rgb(from red r g b)))',
            $css,
        ) ?? $css;
    }
}
