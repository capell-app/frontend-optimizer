<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Override;

/**
 * Applies deferred stylesheets: a preload link becomes a stylesheet at once (it never has a
 * sheet, and its load event may already have fired), and a print-media link switches to all
 * media once it has loaded. An inline onload attribute would need
 * 'unsafe-hashes' or 'unsafe-inline' in a CSP, so one fixed inline script does it instead,
 * and its hash is offered to hosts that build a hash-based policy.
 */
final readonly class DeferredStylesheetScript implements ProvidesCspHashSources
{
    public const string CONTENT = "(()=>{for(const l of document.querySelectorAll('link[data-deferred-stylesheet]:not([data-deferred-stylesheet-applied])')){l.setAttribute('data-deferred-stylesheet-applied','');if(l.rel==='preload'){l.rel='stylesheet';continue}const a=()=>{l.media='all'};l.sheet?a():l.addEventListener('load',a,{once:true})}})()";

    public function tag(): string
    {
        return '<script data-deferred-stylesheets-runtime>' . self::CONTENT . '</script>';
    }

    #[Override]
    public function scriptHashSources(): array
    {
        return [CspHashSource::forContent(self::CONTENT)];
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [];
    }
}
