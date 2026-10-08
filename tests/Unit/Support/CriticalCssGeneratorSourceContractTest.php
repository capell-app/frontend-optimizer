<?php

declare(strict_types=1);

it('retries transient rate-limit and server responses', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain('status === 429')
        ->toContain('status >= 500')
        ->toContain('attempt === maximumAttempts');
});

it('preserves responsive container query wrappers', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain("typeof CSSPropertyRule !== 'undefined'")
        ->toContain('rule instanceof CSSPropertyRule')
        ->toContain("rule.css.trimStart().startsWith('@property ')")
        ->toContain('referencedCustomProperties.has(propertyMatch[1])')
        ->toContain("rule.selectorText.includes('.no-js')")
        ->toContain('rule instanceof CSSContainerRule')
        ->toContain('rule.conditionText')
        ->toContain('@container ${rule.conditionText}')
        ->not->toContain('rule.containerName');
});

it('activates the full eligible stylesheet before replacing an existing artifact', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain("'link[rel=\"stylesheet\"]'")
        ->toContain("link.media = 'all'")
        ->toContain("'style[data-critical-css]'")
        ->toContain('style.remove()');
});

it('records canonical stylesheet paths when generation receives absolute asset urls', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain("new URL(path, 'http://localhost').pathname")
        ->toContain('expected_stylesheet_paths: expectedStylesheetPaths');
});

it('requires complete non-empty captures and permits only validated asset origins', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain('successfulCaptures !== targets.length')
        ->toContain('produced no CSS rules')
        ->toContain('assetOrigins.map')
        ->toContain('allowedOrigins.has')
        ->toContain('const privateRequestUrl = new URL(target.request_url ?? target.url)')
        ->toContain('const extraHTTPHeaders =')
        ->toContain('process.env.CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH')
        ->toContain("typeof target.request_url === 'string'")
        ->toContain('privateRequestAuthorization === null')
        ->toContain('Authorization: privateRequestAuthorization')
        ->toContain('const browserHTTPHeaders = Object.fromEntries(')
        ->toContain('privateRequestUrl.origin !== targetUrl.origin')
        ->toContain('...route.request().headers()')
        ->toContain('...extraHTTPHeaders')
        ->toContain('process.env.CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET')
        ->toContain("'X-Capell-HTML-Cache-Bypass'")
        ->toContain('privateRequestHeaders')
        ->toContain('host: target.host')
        ->toContain("typeof request.isNavigationRequest === 'function'")
        ->toMatch('/await\s+route\.continue\s*\(\s*\{\s*headers\s*,?\s*\}\s*\)/')
        ->toContain('maxRedirects: 0')
        ->toContain('const response = await navigate(page, privateRequestUrl)')
        ->toContain("link.crossOrigin = 'anonymous'")
        ->toContain("link.removeAttribute('href')")
        ->not->toContain('[401, 403, 404, 410].includes');
});

it('keeps capture routes installed until the page closes', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    // Removing routes while proxied requests are still in flight lets
    // Playwright continue those requests itself, so the handler's later
    // fulfill fails with "Route is already handled!" and kills the generator.
    // tests/JavaScript/generate-critical-css-route-teardown.test.mjs proves the
    // teardown behaviour; this guards against reintroducing an unroute call.
    expect($source)->not->toMatch('/\.unroute(All)?\s*\(/');
});

it('records deterministic whole-rule truncation metadata instead of rejecting an over-budget capture', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain('Math.max(0, maxInlineCssBytes - inlineCssOverheadBytes)')
        ->toContain('truncateCriticalCssRules(rankedRules, outputCssBudget)')
        ->toContain('truncated,')
        ->toContain('ranked_rule_count: rankedRuleCount')
        ->toContain('output_rule_count: outputRuleCount')
        ->toContain('omitted_rule_count: omittedRuleCount')
        ->not->toContain('Generated critical CSS exceeds the configured');
});

it('continues canonical same origin requests without refetching an intercepted route', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    expect($source)
        ->toContain('privateRequestUrl.origin === targetUrl.origin')
        ->toContain('await route.continue()');
});

it('refetches rewritten asset requests instead of continuing a cross-protocol override', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    if (! is_string($source)) {
        throw new RuntimeException('Unable to read the critical CSS generator source.');
    }

    $matched = preg_match(
        '/if\s*\(\s*requestUrl\.origin\s*===\s*targetUrl\.origin\s*&&\s*privateRequestUrl\.origin\s*!==\s*targetUrl\.origin\s*\)\s*\{(?<branch>.*?)\}\s*await\s+route\.continue\s*\(\s*\)/s',
        $source,
        $matches,
    );

    if ($matched !== 1 || ! isset($matches['branch']) || ! is_string($matches['branch'])) {
        throw new RuntimeException('Unable to locate the rewritten asset route branch.');
    }

    // route.continue() has never supported overriding a request's protocol, and
    // this branch always crosses https -> http (the public target origin to the
    // private loopback origin), so it must refetch and fulfil like the
    // navigation branch below rather than continue with a rewritten url. Unlike
    // navigation, nothing here checks page.url()/response.ok() afterwards, so
    // redirects are left to resolve inside the fetch (no maxRedirects: 0).
    expect($matches['branch'])
        ->toMatch('/const\s+response\s*=\s*await\s+route\.fetch\s*\(\s*\{\s*url\s*:\s*requestUrl\.href\s*,\s*headers\s*,?\s*\}\s*\)/')
        ->toMatch('/await\s+route\.fulfill\s*\(\s*\{\s*response\s*,?\s*\}\s*\)/')
        ->not->toMatch('/await\s+route\.continue\s*\(/')
        ->not->toContain('maxRedirects');

    expect($source)
        ->toContain('const isNavigationRequest')
        ->toMatch('/const\s+response\s*=\s*await\s+route\.fetch\s*\(\s*\{\s*headers\s*,\s*maxRedirects\s*:\s*0\s*,?\s*\}\s*\)/')
        ->toMatch('/await\s+route\.fulfill\s*\(\s*\{\s*response\s*,?\s*\}\s*\)/');
});

it('uses rendered geometry instead of selector-name shortcuts for fold detection', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    if (! is_string($source)) {
        throw new RuntimeException('Unable to read the critical CSS generator source.');
    }

    $normalizedSource = preg_replace('/\s+/', ' ', $source);

    expect($normalizedSource)
        ->toContain("window.getComputedStyle(element).display !== 'contents'")
        ->toContain('splitSelectorList(selectorText)')
        ->toContain("? '*'")
        ->toContain('.replace(/::[a-z-]+')
        ->toContain('document.querySelectorAll(normalizedQuery)')
        ->not->toContain('/(contents|hidden|invisible|translate|fixed|absolute)/');
});

it('preserves active hide rules for rendered nodes to prevent layout flashes', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs');

    if (! is_string($source)) {
        throw new RuntimeException('Unable to read the critical CSS generator source.');
    }

    $normalizedSource = preg_replace('/\s+/', ' ', $source);

    expect($normalizedSource)
        ->toContain('const selectorMatchesDocument = (selectorText) =>')
        ->toContain("['none', 'hidden'].includes( rule.style.display")
        ->toContain("rule.style.visibility === 'hidden'");
});
