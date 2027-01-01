<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\FrontendOptimizer\Support\CanonicalPageUrlMatcher;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

it('matches only the exact active canonical URL for a page', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create([
        'url' => '/canonical',
    ]);
    $otherPage = Page::factory()->site($site)->create();
    PageUrl::factory()->site($site)->language($language)->page($otherPage)->create([
        'url' => '/other',
    ]);

    $matcher = resolve(CanonicalPageUrlMatcher::class);

    expect($matcher->matches($page, 'HTTP://LOCALHOST:80/canonical/'))->toBeTrue()
        ->and($matcher->matches($page, 'http://localhost/other'))->toBeFalse()
        ->and($matcher->matches($otherPage, 'http://localhost/canonical'))->toBeFalse();
});

it('does not match an address that an uninstalled extension left behind', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->create();
    $pageUrl = PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/blog/hello']);
    PageUrl::query()->whereKey($pageUrl->getKey())->update(['pageable_type' => 'record_of_an_uninstalled_extension']);

    expect(resolve(CanonicalPageUrlMatcher::class)->resolveIdentityMatch(
        $page->getKey(),
        'record_of_an_uninstalled_extension',
        'http://localhost/blog/hello',
    ))->toBeFalse();
});

it('normalizes host casing default ports and trailing slashes', function (): void {
    $matcher = resolve(CanonicalPageUrlMatcher::class);

    expect($matcher->normalize('HTTPS://Example.TEST:443/path/'))->toBe('https://example.test/path')
        ->and($matcher->normalize('http://Example.TEST:8080/'))->toBe('http://example.test:8080')
        ->and($matcher->normalize('/relative'))->toBe('');
});

it('rejects canonical URLs for explicitly inaccessible page types', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->create();
    $page->getBlueprint()->forceFill([
        'meta' => ['accessible' => false],
    ])->save();
    PageUrl::factory()->site($site)->language($language)->page($page)->create([
        'url' => '/not-found',
    ]);

    expect(resolve(CanonicalPageUrlMatcher::class)->matches(
        $page,
        'http://localhost/not-found',
    ))->toBeFalse();
});

it('distinguishes no active canonical URL from canonical URL resolution failure', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    $pageWithoutUrl = Page::factory()->site($site)->create();
    $pageWithUnresolvableUrl = Page::factory()->site($site)->create();
    PageUrl::factory()->site($site)->language($language)->page($pageWithUnresolvableUrl)->create([
        'status' => true,
        'type' => null,
        'url' => '/unresolvable',
    ]);
    $matcher = resolve(CanonicalPageUrlMatcher::class);

    expect($matcher->resolveIdentityMatch(
        $pageWithoutUrl->getKey(),
        $pageWithoutUrl->getMorphClass(),
        'https://example.test/missing',
    ))->toBeFalse()
        ->and($matcher->resolveIdentityMatch(
            $pageWithUnresolvableUrl->getKey(),
            $pageWithUnresolvableUrl->getMorphClass(),
            'https://example.test/unresolvable',
        ))->toBeNull();
});

it('resolves canonical page accessibility without lazy loading', function (bool $accessible): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->create();
    $page->getBlueprint()->forceFill(['meta' => ['accessible' => $accessible]])->save();
    PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/strict-canonical']);

    $previous = Model::preventsLazyLoading();
    Model::preventLazyLoading();
    // Laravel normally exempts single-row hydration. Enforce the same contract
    // for the single canonical row and the polymorphic page it resolves.
    PageUrl::retrieved(function (PageUrl $url): void {
        $url->preventsLazyLoading = true;
    });
    Page::retrieved(function (Page $page): void {
        $page->preventsLazyLoading = true;
    });

    try {
        expect(resolve(CanonicalPageUrlMatcher::class)->matches($page, 'http://localhost/strict-canonical'))
            ->toBe($accessible);
    } finally {
        Model::preventLazyLoading($previous);
    }
})->with([true, false]);

it('preserves canonical matching for models without a blueprint relation', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $model = User::factory()->create();
    PageUrl::withoutEvents(fn (): PageUrl => PageUrl::factory()->site($site)->language($language)->create([
        'pageable_id' => $model->getKey(),
        'pageable_type' => $model->getMorphClass(),
        'url' => '/generic-canonical',
    ]));

    expect(resolve(CanonicalPageUrlMatcher::class)->matches($model, 'http://localhost/generic-canonical'))
        ->toBeTrue();
});

it('answers for many pages without asking the database about each', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $pages = Page::factory()->count(30)->site($site)->create();
    foreach ($pages as $page) {
        PageUrl::factory()->site($site)->language($language)->page($page)->create(['url' => '/page-' . $page->getKey()]);
    }

    $matcher = resolve(CanonicalPageUrlMatcher::class);
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $matcher->prime($pages->map(static fn (Page $page): array => [$page->getMorphClass(), $page->getKey()])->all());

    foreach ($pages as $page) {
        expect($matcher->matches($page, 'http://localhost/page-' . $page->getKey()))->toBeTrue()
            ->and($matcher->matches($page, 'http://localhost/page-0'))->toBeFalse();
    }

    expect($queries)->toBeLessThan(count($pages));
});
