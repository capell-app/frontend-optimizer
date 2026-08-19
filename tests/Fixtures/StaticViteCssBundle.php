<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Fixtures;

use Capell\FrontendOptimizer\Support\ViteCssBundle;

/**
 * Stands in for the real Vite manifest so tests can vary a bundle's built
 * digest without running a front-end build.
 */
final class StaticViteCssBundle extends ViteCssBundle
{
    public function __construct(private readonly string $digest) {}

    public function url(string $bundle): string
    {
        return '/build/assets/' . $this->digest . '.css';
    }

    public function digest(string $bundle): string
    {
        return $this->digest;
    }

    public function blockingHtml(string $bundle): string
    {
        return '<link rel="stylesheet" href="' . $this->url($bundle) . '">';
    }

    public function isHot(): bool
    {
        return false;
    }
}
