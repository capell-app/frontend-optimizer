<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Tests\Fixtures;

use Capell\FrontendOptimizer\Support\ViteCssBundle;

final class FakeViteCssBundle extends ViteCssBundle
{
    public function __construct(
        private readonly string $assetUrl = 'https://example.test/build/assets/marketplace-abc123.css',
        private readonly string $assetDigest = 'bundle-digest',
        private readonly string $fallback = '<link rel="stylesheet" href="https://example.test/build/assets/marketplace-abc123.css">',
        private readonly bool $hot = false,
    ) {}

    public function url(string $bundle): string
    {
        return $this->assetUrl;
    }

    public function digest(string $bundle): string
    {
        return $this->assetDigest;
    }

    public function blockingHtml(string $bundle): string
    {
        return $this->fallback;
    }

    public function isHot(): bool
    {
        return $this->hot;
    }
}
