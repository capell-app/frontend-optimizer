<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\RedirectDecisionData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Override;

/**
 * Stands in for the real redirect resolver while PublicUrlState asks whether a
 * URL renders a page. The real resolvers record a redirect hit every time they
 * match, which would turn a status check into fabricated visits. With no
 * redirects followed, a URL that only redirects resolves to no page, and is
 * correctly not public.
 */
final class ReadOnlyRedirectResolver implements RedirectResolver
{
    #[Override]
    public function resolve(Site $site, Language $language, string $url, ?int $pageId = null, ?PageUrl $pageUrl = null): ?RedirectDecisionData
    {
        return null;
    }
}
