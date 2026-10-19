<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Foundation\Vite;

class ViteCssBundle
{
    public function __construct(private readonly Vite $vite) {}

    public function url(string $bundle): string
    {
        return $this->vite->asset($bundle);
    }

    public function digest(string $bundle): string
    {
        $url = $this->url($bundle);
        $path = parse_url($url, PHP_URL_PATH);

        if (is_string($path)) {
            $publicPath = public_path(ltrim($path, '/'));

            if (is_file($publicPath)) {
                $digest = MemoisedFileHash::hash('sha256', $publicPath);

                if (is_string($digest)) {
                    return $digest;
                }
            }
        }

        return hash('sha256', $url);
    }

    public function blockingHtml(string $bundle): string
    {
        return $this->vite->__invoke([$bundle])->toHtml();
    }

    public function isHot(): bool
    {
        return $this->vite->isRunningHot();
    }
}
