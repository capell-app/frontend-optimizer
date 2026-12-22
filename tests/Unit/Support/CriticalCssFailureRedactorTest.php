<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Support\CriticalCssFailureRedactor;

/**
 * Each case is a failure message a browser or the generator worker can produce, and the secret
 * that must not reach the run message, the log or the queue.
 */
dataset('critical css failure leaks', [
    'https URL with a query token' => ['page.goto: net::ERR_FAILED at https://shop.example.test/cart?token=abc123SECRET', 'abc123SECRET'],
    'http URL' => ['Navigation to http://shop.example.test/a/b?session=abc123SECRET failed', 'abc123SECRET'],
    'ws URL' => ['WebSocket error: ws://shop.example.test:6001/app/abc123SECRET?protocol=7', 'abc123SECRET'],
    'wss URL' => ['wss://shop.example.test/socket/abc123SECRET closed', 'abc123SECRET'],
    'URL with credentials' => ['Failed https://deploy:abc123SECRET@shop.example.test/x', 'abc123SECRET'],
    'scheme-less URL with a path' => ['Request to shop.example.test/checkout/abc123SECRET timed out', 'abc123SECRET'],
    'scheme-less URL with a query' => ['Request to shop.example.test?access=abc123SECRET timed out', 'abc123SECRET'],
    'scheme-less URL with a port' => ['connect ECONNREFUSED staging.example.test:8443/x/abc123SECRET', 'abc123SECRET'],
    'protocol-relative URL' => ['Blocked //cdn.example.test/lib/abc123SECRET.js', 'abc123SECRET'],
    'IP address with a port and path' => ['connect to 10.0.0.12:8080/internal/abc123SECRET failed', 'abc123SECRET'],
    'localhost with a port' => ['connect ECONNREFUSED localhost:8000/preview/abc123SECRET', 'abc123SECRET'],
    'token key' => ['request failed token=abc123SECRET', 'abc123SECRET'],
    'access_token key' => ['request failed access_token=abc123SECRET', 'abc123SECRET'],
    'refresh-token key' => ['request failed refresh-token: abc123SECRET', 'abc123SECRET'],
    'client_secret key' => ['request failed client_secret=abc123SECRET', 'abc123SECRET'],
    'password key' => ['login failed password: abc123SECRET', 'abc123SECRET'],
    'api key' => ['request failed api_key=abc123SECRET', 'abc123SECRET'],
    'signature key' => ['request failed signature=abc123SECRET', 'abc123SECRET'],
    'prefixed signature key' => ['request failed X-Amz-Signature=abc123SECRET&other=1', 'abc123SECRET'],
    'double-quoted JSON key' => ['response {"access_token":"abc123SECRET","expires":3600}', 'abc123SECRET'],
    'double-quoted JSON key with spaces in the value' => ['response {"client_secret": "abc123 SECRET"}', 'SECRET'],
    'single-quoted key' => ["response {'token': 'abc123SECRET'}", 'abc123SECRET'],
    'quoted key with an unquoted value' => ['response {"token": abc123SECRET}', 'abc123SECRET'],
    'Bearer header' => ['Authorization: Bearer abc123SECRET', 'abc123SECRET'],
    'Basic header' => ['Authorization: Basic abc123SECRET', 'abc123SECRET'],
    'other Authorization scheme' => ['Authorization: Token abc123SECRET', 'abc123SECRET'],
    'authorization key' => ['request failed authorization=abc123SECRET', 'abc123SECRET'],
    'Cookie header' => ['Cookie: laravel_session=abc123SECRET; XSRF-TOKEN=other456', 'abc123SECRET'],
    'Cookie header second value' => ['Cookie: laravel_session=abc123; XSRF-TOKEN=other456SECRET', 'other456SECRET'],
    'Set-Cookie header' => ['Set-Cookie: sid=abc123SECRET; Path=/; HttpOnly', 'abc123SECRET'],
    'quoted cookie key' => ['headers {"cookie": "sid=abc123SECRET; a=b"}', 'abc123SECRET'],
    'cookie key' => ['request failed cookie=abc123SECRET', 'abc123SECRET'],
]);

it('keeps a secret out of a failure message', function (string $message, string $secret): void {
    $redacted = (new CriticalCssFailureRedactor)->redact($message);

    expect($redacted)->not->toContain($secret)
        ->and($redacted)->toContain('redacted');
})->with('critical css failure leaks');

it('keeps the readable part of a failure message', function (string $message, string $kept): void {
    expect((new CriticalCssFailureRedactor)->redact($message))->toContain($kept);
})->with([
    'a timeout' => ['page.waitForSelector: Timeout 30000ms exceeded.', 'Timeout 30000ms exceeded.'],
    'a node error' => ["Error: Cannot find module 'puppeteer'", "Cannot find module 'puppeteer'"],
    'a file name' => ['Failed to read critical.css from the build', 'critical.css'],
    'a dotted method' => ['TypeError: page.evaluate is not a function', 'page.evaluate is not a function'],
    'a stack frame with a file and line' => ['at run (/app/worker/capture.js:42:13)', 'capture.js:42:13'],
    'the URL prefix of a failed fetch' => ['page.goto failed at https://shop.example.test/cart?token=abc', 'page.goto failed at'],
]);

it('limits a long failure message', function (): void {
    $redacted = (new CriticalCssFailureRedactor)->redact(str_repeat('x ', 2_000));

    expect(mb_strlen($redacted))->toBeLessThanOrEqual(1_003)
        ->and($redacted)->toEndWith('...');
});

it('redacts a long run of word characters in linear time', function (): void {
    $started = hrtime(true);
    $redacted = (new CriticalCssFailureRedactor)->redact(str_repeat('a', 200_000) . ' token=abc123SECRET');
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($redacted)->not->toContain('abc123SECRET')
        ->and($seconds)->toBeLessThan(1.0);
});

it('redacts a header or address once', function (string $message, string $expected): void {
    expect((new CriticalCssFailureRedactor)->redact($message))->toBe($expected);
})->with([
    'Cookie header' => ['Cookie: laravel_session=abc123; XSRF-TOKEN=other456', 'Cookie: [redacted]'],
    'Set-Cookie header' => ['Set-Cookie: sid=abc123; Path=/', 'Set-Cookie: [redacted]'],
    'Proxy-Authorization header' => ['Proxy-Authorization: Basic abc123', 'Proxy-Authorization: [redacted]'],
    'a token holding an address' => ['token=https://shop.example.test/a?b=c', 'token=[url redacted]'],
]);
