<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\FrontendOptimizer\Actions\RequestAwaitingFirstRenderUrlsAction;
use Capell\FrontendOptimizer\Support\AwaitingFirstRenderRequestLog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('capell-html-cache.internal_bypass.header', 'X-Test-Bypass');
    config()->set('capell-html-cache.internal_bypass.secret', 'bypass-secret');
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.private_target_address', '127.0.0.1');
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN=http://127.0.0.1:18992');
    SiteDomain::factory()->create(['domain' => 'example.com', 'scheme' => 'https']);
});

afterEach(function (): void {
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
});

it('renders a registered site url through the private origin with the bypass header and without following redirects', function (): void {
    $options = [];
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options[] = $requestOptions;

        return Http::response('', 302, ['Location' => 'https://attacker.test/steal']);
    });

    RequestAwaitingFirstRenderUrlsAction::run(['https://example.com/about']);

    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), 'http://127.0.0.1:18992/about')
        && $request->hasHeader('X-Test-Bypass', 'bypass-secret')
        && $request->hasHeader('Host', 'example.com'));
    expect($options[0]['allow_redirects'] ?? null)->toBeFalse();
});

it('stops requesting once the repair time budget is spent', function (): void {
    $this->freezeTime();
    config()->set('capell-frontend-optimizer.awaiting_first_render.repair_time_budget_seconds', 900);
    Http::fake(function () {
        $this->travel(400)->seconds();

        return Http::response('ok');
    });

    $requested = RequestAwaitingFirstRenderUrlsAction::run([
        'https://example.com/a',
        'https://example.com/b',
        'https://example.com/c',
        'https://example.com/d',
        'https://example.com/e',
    ]);

    expect($requested)->toBe(3);
    Http::assertSentCount(3);
});

it('requests urls it has not requested before ahead of ones it has', function (): void {
    $this->freezeTime();
    config()->set('capell-frontend-optimizer.awaiting_first_render.repair_time_budget_seconds', 1);
    resolve(AwaitingFirstRenderRequestLog::class)->record('https://example.com/seen');
    Http::fake(function () {
        $this->travel(2)->seconds();

        return Http::response('ok');
    });

    RequestAwaitingFirstRenderUrlsAction::run(['https://example.com/seen', 'https://example.com/fresh']);

    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), 'http://127.0.0.1:18992/fresh'));
});

it('reads the private origin from config when the process has no variable', function (): void {
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
    config()->set('capell-frontend-optimizer.playwright.private_request_origin', 'http://127.0.0.1:18993');
    Http::fake(['*' => Http::response('ok')]);

    expect(RequestAwaitingFirstRenderUrlsAction::run(['https://example.com/about']))->toBe(1);
    Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), 'http://127.0.0.1:18993/about'));
});
