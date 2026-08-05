<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Data;

use InvalidArgumentException;
use Spatie\LaravelData\Data;

final class RouteRenderShapeData extends Data
{
    /**
     * @param  list<string>  $representativeUrls
     * @param  array<string, string|int|float|bool|null>  $variants
     */
    public function __construct(
        public string $key,
        public string $routeName,
        public array $representativeUrls,
        public string $cssBundle,
        public array $variants = [],
    ) {
        if (! str_starts_with($this->key, 'route:')) {
            throw new InvalidArgumentException('Route render shape keys must start with "route:".');
        }

        if ($this->routeName === '' || $this->cssBundle === '' || $this->representativeUrls === []) {
            throw new InvalidArgumentException('Route render shapes require a route name, CSS bundle, and representative URL.');
        }

        foreach ($this->representativeUrls as $representativeUrl) {
            $parts = parse_url($representativeUrl);

            if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
                throw new InvalidArgumentException('Route render shape representative URLs must be absolute.');
            }
        }
    }
}
