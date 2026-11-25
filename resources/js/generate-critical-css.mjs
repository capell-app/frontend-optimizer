import fs from 'node:fs/promises'
import { chromium } from 'playwright'
import {
    mergeCriticalCssRules,
    rankCriticalCssRules,
} from './rank-critical-css-rules.mjs'
import { truncateCriticalCssRules } from './truncate-critical-css-rules.mjs'

/**
 * Exit code used when a target can never be captured no matter how often we
 * retry (it 404s, or it redirects away from its validated URL). The PHP side
 * maps this code onto a terminal failure so the queue stops retrying.
 */
const UNREACHABLE_TARGET_EXIT_CODE = 65
const terminateProcess = process.exit.bind(process)

class UnreachableTargetError extends Error {}

const [payloadPath, outputPath] = process.argv.slice(2)

if (!payloadPath || !outputPath) {
    console.error(
        'Usage: node generate-critical-css.mjs <payload-json> <output-css>',
    )

    throw new Error('Missing required critical CSS generator arguments.')
}

const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'))
const captureConcurrency =
    payload.capture_concurrency === undefined ? 4 : payload.capture_concurrency

if (!Number.isInteger(captureConcurrency) || captureConcurrency < 1) {
    throw new Error(
        'Critical CSS capture concurrency must be an integer of at least 1.',
    )
}

const viewports =
    Array.isArray(payload.viewports) && payload.viewports.length > 0
        ? payload.viewports
        : [{ width: 1440, height: 900 }]
const eligibleStylesheetPaths = Array.isArray(payload.eligible_stylesheet_paths)
    ? payload.eligible_stylesheet_paths.filter(
          (path) => typeof path === 'string' && path.length > 0,
      )
    : []
const expectedStylesheetPaths = eligibleStylesheetPaths.map((path) => {
    try {
        return new URL(path, 'http://localhost').pathname
    } catch {
        return path
    }
})
const renderOptions =
    payload.render_options &&
    typeof payload.render_options === 'object' &&
    !Array.isArray(payload.render_options)
        ? payload.render_options
        : {}
const waitStrategy = ['load', 'domcontentloaded', 'networkidle'].includes(
    renderOptions.wait_strategy,
)
    ? renderOptions.wait_strategy
    : 'domcontentloaded'
// A contended host (warm, queue and capture sharing two CPUs) can take longer
// than Playwright's 30 second default to deliver a document, so navigation
// gets its own longer budget and a timed-out navigation is retried.
const navigationTimeoutMilliseconds =
    Number.isInteger(renderOptions.navigation_timeout_seconds) &&
    renderOptions.navigation_timeout_seconds > 0
        ? renderOptions.navigation_timeout_seconds * 1000
        : 60_000
const foldMultiplier =
    typeof renderOptions.fold_multiplier === 'number' &&
    renderOptions.fold_multiplier > 0
        ? renderOptions.fold_multiplier
        : 1
const extraFoldPixels =
    Number.isInteger(renderOptions.extra_fold_pixels) &&
    renderOptions.extra_fold_pixels > 0
        ? renderOptions.extra_fold_pixels
        : 0
const maxInlineCssBytes =
    Number.isInteger(payload.max_inline_css_bytes) &&
    payload.max_inline_css_bytes > 0
        ? payload.max_inline_css_bytes
        : null
const inlineCssOverheadBytes =
    Number.isInteger(payload.inline_css_overhead_bytes) &&
    payload.inline_css_overhead_bytes >= 0
        ? payload.inline_css_overhead_bytes
        : 0
const outputCssBudget =
    maxInlineCssBytes === null
        ? null
        : Math.max(0, maxInlineCssBytes - inlineCssOverheadBytes)
const targets = Array.isArray(payload.targets)
    ? payload.targets.filter(
          (target) =>
              target &&
              typeof target.url === 'string' &&
              typeof target.host === 'string' &&
              typeof target.address === 'string',
      )
    : []
const assetOrigins = Array.isArray(payload.asset_origins)
    ? payload.asset_origins.filter(
          (assetOrigin) =>
              assetOrigin &&
              typeof assetOrigin.origin === 'string' &&
              typeof assetOrigin.host === 'string' &&
              typeof assetOrigin.address === 'string',
      )
    : []
const colorSchemes = Array.isArray(payload.color_schemes)
    ? payload.color_schemes.filter((scheme) =>
          ['light', 'dark'].includes(scheme),
      )
    : ['light', 'dark']
const privateRequestBasicAuth =
    typeof process.env.CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH ===
        'string' &&
    process.env.CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH.length > 0
        ? process.env.CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH
        : null
const privateRequestCacheBypassSecret =
    typeof process.env.CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET === 'string' &&
    process.env.CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET.length > 0
        ? process.env.CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET
        : null

if (targets.length === 0) {
    throw new Error('Missing validated critical CSS generation targets.')
}

const browser = await chromium.launch({
    args: [
        `--host-resolver-rules=${[...targets, ...assetOrigins]
            .map((target) => `MAP ${target.host} ${target.address}`)
            .join(', ')}`,
    ],
})
let browserClosing = false
const closeBrowser = async () => {
    browserClosing = true
    await browser.close()
}
const criticalRuleOccurrences = []
const activatedStylesheetPaths = new Set()
const readableStylesheetPaths = new Set()
let readableStylesheetRuleCount = 0
let successfulCaptures = 0
const captures = targets.map((target) => ({ target }))
const wait = (milliseconds) =>
    new Promise((resolve) => setTimeout(resolve, milliseconds))
const navigate = async (page, targetUrl) => {
    const maximumAttempts = 3

    for (let attempt = 1; attempt <= maximumAttempts; attempt += 1) {
        let response

        try {
            response = await page.goto(targetUrl.toString(), {
                timeout: navigationTimeoutMilliseconds,
                waitUntil: waitStrategy,
            })
        } catch (error) {
            // Only a navigation timeout is transient; anything else (a closed
            // browser, a refused route) is reported as it is.
            if (error?.name !== 'TimeoutError' || attempt === maximumAttempts) {
                throw error
            }

            await wait(attempt * 2000)

            continue
        }

        const status = response?.status()
        const isRetryableResponse =
            status === 429 || (status !== undefined && status >= 500)

        if (!isRetryableResponse || attempt === maximumAttempts) {
            return response
        }

        const retryAfter = Number.parseInt(
            response.headers()['retry-after'] ?? '',
            10,
        )
        const delayMilliseconds = Number.isFinite(retryAfter)
            ? Math.min(Math.max(retryAfter, 1), 60) * 1000
            : attempt * 2000

        await wait(delayMilliseconds)
    }
}
const capture = async ({ target }) => {
    const targetUrl = new URL(target.url)
    const privateRequestUrl = new URL(target.request_url ?? target.url)
    const extraHTTPHeaders =
        target.headers &&
        typeof target.headers === 'object' &&
        !Array.isArray(target.headers)
            ? Object.fromEntries(
                  Object.entries(target.headers).filter(
                      ([header, value]) =>
                          typeof header === 'string' &&
                          header.length > 0 &&
                          typeof value === 'string',
                  ),
              )
            : {}
    const privateRequestAuthorization =
        typeof target.request_url === 'string' &&
        privateRequestBasicAuth !== null
            ? privateRequestBasicAuth
            : null
    const privateRequestHeaders = {
        ...(privateRequestAuthorization === null
            ? {}
            : { Authorization: privateRequestAuthorization }),
        ...(typeof target.request_url !== 'string' ||
        privateRequestCacheBypassSecret === null
            ? {}
            : {
                  'X-Capell-HTML-Cache-Bypass': privateRequestCacheBypassSecret,
              }),
    }
    const browserHTTPHeaders = Object.fromEntries(
        Object.entries(extraHTTPHeaders).filter(
            ([header]) => header.toLowerCase() !== 'host',
        ),
    )
    const page = await browser.newPage({
        colorScheme: colorSchemes[0],
        extraHTTPHeaders: browserHTTPHeaders,
        ignoreHTTPSErrors: payload.ignore_https_errors === true,
        viewport: viewports[0],
    })
    const routeRequest = async (route) => {
        const requestUrl = new URL(route.request().url())
        const allowedOrigins = new Set([
            targetUrl.origin,
            privateRequestUrl.origin,
            ...assetOrigins.map((assetOrigin) => assetOrigin.origin),
        ])

        if (!allowedOrigins.has(requestUrl.origin)) {
            await route.abort()

            return
        }

        if (
            requestUrl.origin === privateRequestUrl.origin &&
            privateRequestUrl.origin === targetUrl.origin
        ) {
            if (Object.keys(privateRequestHeaders).length === 0) {
                await route.continue()

                return
            }

            await route.continue({
                headers: {
                    ...route.request().headers(),
                    ...privateRequestHeaders,
                },
            })

            return
        }

        if (requestUrl.origin === privateRequestUrl.origin) {
            // Private HTML navigation needs fetch/fulfill so the validated Host
            // header survives the loopback request. Requests already on the
            // private origin (no scheme/host rewrite needed) still use plain
            // route.continue below — only cross-origin subresource rewrites
            // (further down) need fetch/fulfill, for the same Host-delivery
            // reason plus route.continue()'s own same-scheme requirement.
            const headers = {
                ...route.request().headers(),
                ...extraHTTPHeaders,
                ...privateRequestHeaders,
                // URL.host keeps a non-default port; the bare hostname would make an
                // origin served on its own port (a local worktree) redirect to itself.
                host: targetUrl.host,
            }
            delete headers.Host

            const request = route.request()
            const isNavigationRequest =
                typeof request.isNavigationRequest === 'function'
                    ? request.isNavigationRequest()
                    : typeof request.resourceType === 'function'
                      ? request.resourceType() === 'document'
                      : request.url() === privateRequestUrl.href

            if (!isNavigationRequest) {
                await route.continue({ headers })

                return
            }

            const response = await route.fetch({ headers, maxRedirects: 0 })
            await route.fulfill({ response })

            return
        }

        if (
            requestUrl.origin === targetUrl.origin &&
            privateRequestUrl.origin !== targetUrl.origin
        ) {
            // route.continue() refuses a URL override that changes the scheme and
            // Chromium drops a Host override on a continued request, so public-origin
            // subresources are refetched from the private origin and fulfilled.
            // Redirects are followed inside the fetch: the browser never sees a 3xx,
            // so Playwright's redirect handling (which bypasses this handler) never runs.
            requestUrl.protocol = privateRequestUrl.protocol
            requestUrl.host = privateRequestUrl.host
            // Assigning a host without a port keeps the old port, so a default-port
            // private origin (http://127.0.0.1:80) must reset it explicitly.
            requestUrl.port = privateRequestUrl.port

            const headers = {
                ...route.request().headers(),
                ...extraHTTPHeaders,
                ...privateRequestHeaders,
                // URL.host keeps a non-default port; the bare hostname would make an
                // origin served on its own port (a local worktree) redirect to itself.
                host: targetUrl.host,
            }
            delete headers.Host

            const response = await route.fetch({
                url: requestUrl.href,
                headers,
            })
            await route.fulfill({ response })

            return
        }

        await route.continue()
    }
    let pageClosing = false

    // The route stays installed until the page closes. Removing it first
    // (unroute/unrouteAll, even with behavior 'wait') lets Playwright settle
    // in-flight requests itself: once its route list is empty, the next
    // handler to finish drops interception and Playwright continues every
    // other in-flight route. A handler still awaiting route.fetch() then hits
    // "route.fulfill: Route is already handled!", an unhandled rejection that
    // kills the generator, and the continued request skips the origin
    // allow-list. Seen with Playwright 1.61.1 against a slow origin, while
    // module chunks were still loading at the end of a capture.
    //
    // Once this capture closes its page, or the run closes the browser, a
    // route's fetch or fulfill can still race the closing target. The capture
    // has finished or the run has already failed by then, so no route outcome
    // can change the result: only those failures are dropped.
    await page.route('**/*', async (route) => {
        try {
            await routeRequest(route)
        } catch (error) {
            if (pageClosing || browserClosing) {
                return
            }

            throw error
        }
    })
    await page.addInitScript((theme) => {
        try {
            window.localStorage.setItem('capell-theme', theme)
        } catch {
            // Storage may be unavailable; the document class below remains authoritative.
        }
    }, colorSchemes[0])
    let targetRules

    try {
        targetRules = await renderTarget(page, targetUrl, privateRequestUrl)
    } finally {
        pageClosing = true
        await page.close()
    }

    criticalRuleOccurrences.push(...targetRules.values())
    successfulCaptures += 1
}
const renderTarget = async (page, targetUrl, privateRequestUrl) => {
    const targetRules = new Map()
    const response = await navigate(page, privateRequestUrl)

    if (!response || !response.ok()) {
        throw new UnreachableTargetError(
            `Critical CSS target returned ${response?.status() ?? 'no'} response: ${targetUrl}`,
        )
    }

    const finalUrl = new URL(page.url())
    const normalizedLocation = (url) =>
        `${url.origin}${url.pathname.replace(/\/$/, '')}`

    if (
        normalizedLocation(finalUrl) !== normalizedLocation(privateRequestUrl)
    ) {
        throw new UnreachableTargetError(
            `Critical CSS target redirected away from its validated URL: ${targetUrl}`,
        )
    }

    const activatedPaths = await page.evaluate((stylesheetPaths) => {
        const normalizePath = (path) => {
            try {
                return new URL(path, window.location.href).pathname
            } catch {
                return path
            }
        }
        const eligiblePaths = stylesheetPaths.map(normalizePath)
        const links = Array.from(
            document.querySelectorAll('link[rel="stylesheet"]'),
        ).filter((link) => {
            if (eligiblePaths.length === 0) {
                return true
            }

            const path = normalizePath(link.href)

            return eligiblePaths.some(
                (eligiblePath) =>
                    path === eligiblePath || path.endsWith(eligiblePath),
            )
        })

        for (const link of links) {
            const href = link.href
            // A stylesheet that fails to load (404, blocked, cross-origin
            // without CORS) never produces a readable sheet, so record it for
            // the wait below to stop at once instead of timing out.
            link.addEventListener(
                'error',
                () => {
                    link.dataset.capellStylesheetState = 'failed'
                },
                { once: true },
            )
            link.removeAttribute('href')
            link.crossOrigin = 'anonymous'
            link.media = 'all'
            link.href = href
        }

        return links.map((link) => normalizePath(link.href))
    }, expectedStylesheetPaths)

    if (expectedStylesheetPaths.length > 0 && activatedPaths.length === 0) {
        throw new Error(
            'Expected eligible stylesheet was absent from the rendered document.',
        )
    }

    for (const stylesheetPath of activatedPaths) {
        try {
            // The wait ends as soon as the stylesheet is readable or can never
            // become readable (its load failed, or it loaded with no rules),
            // so a broken stylesheet is reported at once with its cause. It
            // shares the navigation budget: on a loaded host the stylesheet is
            // as slow as the document and must not fail at Playwright's fixed
            // 30 seconds.
            await page.waitForFunction(
                (path) =>
                    Array.from(
                        document.querySelectorAll('link[rel="stylesheet"]'),
                    ).some((link) => {
                        const linkUrl = new URL(link.href, window.location.href)

                        if (linkUrl.pathname !== path) {
                            return false
                        }

                        if (link.dataset.capellStylesheetState === 'failed') {
                            return true
                        }

                        try {
                            return link.sheet !== null
                        } catch {
                            return false
                        }
                    }),
                stylesheetPath,
                { timeout: navigationTimeoutMilliseconds },
            )
        } catch (error) {
            if (error?.name !== 'TimeoutError') {
                throw error
            }

            throw new Error(
                `Critical CSS stylesheet ${stylesheetPath} did not finish loading within ${navigationTimeoutMilliseconds}ms for ${targetUrl.origin}${targetUrl.pathname}.`,
                { cause: error },
            )
        }
    }

    const readableStylesheets = await page.evaluate((stylesheetPaths) => {
        const expected = new Set(stylesheetPaths)

        return Array.from(document.styleSheets)
            .filter((stylesheet) => stylesheet.href)
            .map((stylesheet) => {
                const path = new URL(stylesheet.href, window.location.href)
                    .pathname

                if (!expected.has(path)) {
                    return null
                }

                try {
                    return { path, ruleCount: stylesheet.cssRules.length }
                } catch {
                    return { path, ruleCount: 0 }
                }
            })
            .filter(
                (stylesheet) => stylesheet !== null && stylesheet.ruleCount > 0,
            )
    }, activatedPaths)

    if (readableStylesheets.length !== activatedPaths.length) {
        const readablePaths = new Set(
            readableStylesheets.map(({ path }) => path),
        )
        const unreadable = activatedPaths.filter(
            (path) => !readablePaths.has(path),
        )
        const states = await page.evaluate(
            (paths) =>
                paths.map((path) => {
                    const link = Array.from(
                        document.querySelectorAll('link[rel="stylesheet"]'),
                    ).find(
                        (candidate) =>
                            new URL(candidate.href, window.location.href)
                                .pathname === path,
                    )

                    return link?.dataset.capellStylesheetState === 'failed'
                        ? 'failed to load'
                        : 'loaded with no readable rules'
                }),
            unreadable,
        )

        throw new Error(
            `An activated eligible stylesheet could not be read through CSSOM: ${unreadable
                .map(
                    (path, index) =>
                        `${path} ${states?.[index] ?? 'unreadable'}`,
                )
                .join(', ')} (${targetUrl.origin}${targetUrl.pathname}).`,
        )
    }

    activatedPaths.forEach((path) => activatedStylesheetPaths.add(path))
    readableStylesheets.forEach(({ path, ruleCount }) => {
        readableStylesheetPaths.add(path)
        readableStylesheetRuleCount += ruleCount
    })

    await page.evaluate(
        () =>
            new Promise((resolve) => {
                document
                    .querySelectorAll('style[data-critical-css]')
                    .forEach((style) => style.remove())
                requestAnimationFrame(resolve)
            }),
    )

    for (const viewport of viewports) {
        await page.setViewportSize(viewport)

        for (const colorScheme of colorSchemes) {
            await page.emulateMedia({ colorScheme })
            await page.evaluate((theme) => {
                try {
                    window.localStorage.setItem('capell-theme', theme)
                } catch {
                    // The document class remains authoritative.
                }

                document.documentElement.classList.toggle(
                    'dark',
                    theme === 'dark',
                )
            }, colorScheme)
            await page.evaluate(
                () => new Promise((resolve) => requestAnimationFrame(resolve)),
            )

            const rules = await page.evaluate(
                (options) => {
                    const { extraFoldPixels, foldMultiplier, stylesheetPaths } =
                        options
                    const collectedRules = []
                    const themeDeclarations = new Map()
                    let ruleSequence = 0
                    const viewportHeight =
                        (window.innerHeight ||
                            document.documentElement.clientHeight) *
                            foldMultiplier +
                        extraFoldPixels
                    const viewportWidth =
                        window.innerWidth ||
                        document.documentElement.clientWidth

                    const normalizePath = (path) => {
                        try {
                            return new URL(path, window.location.href).pathname
                        } catch {
                            return path
                        }
                    }

                    const eligiblePaths = stylesheetPaths.map(normalizePath)

                    const stylesheetIsEligible = (stylesheet) => {
                        if (
                            stylesheet.ownerNode instanceof HTMLStyleElement &&
                            stylesheet.ownerNode.matches(
                                'style[data-critical-css]',
                            )
                        ) {
                            return false
                        }

                        if (eligiblePaths.length === 0) {
                            return true
                        }

                        if (!stylesheet.href) {
                            return true
                        }

                        const stylesheetPath = normalizePath(stylesheet.href)

                        return eligiblePaths.some(
                            (path) =>
                                stylesheetPath === path ||
                                stylesheetPath.endsWith(path),
                        )
                    }

                    const elementIsAboveFold = (element) => {
                        const rectangle = element.getBoundingClientRect()

                        if (
                            rectangle.width > 0 &&
                            rectangle.height > 0 &&
                            rectangle.top < viewportHeight &&
                            rectangle.bottom > 0 &&
                            rectangle.left < viewportWidth * 2 &&
                            rectangle.right > viewportWidth * -1
                        ) {
                            return true
                        }

                        if (
                            window.getComputedStyle(element).display !==
                            'contents'
                        ) {
                            return false
                        }

                        return Array.from(element.children).some(
                            elementIsAboveFold,
                        )
                    }

                    const splitSelectorList = (selectorText) => {
                        const selectors = []
                        let currentSelector = ''
                        let depth = 0
                        let quote = null
                        let escaped = false

                        for (const character of selectorText) {
                            if (escaped) {
                                currentSelector += character
                                escaped = false

                                continue
                            }

                            if (character === '\\') {
                                currentSelector += character
                                escaped = true

                                continue
                            }

                            if (quote !== null) {
                                currentSelector += character

                                if (character === quote) {
                                    quote = null
                                }

                                continue
                            }

                            if (character === '"' || character === "'") {
                                currentSelector += character
                                quote = character

                                continue
                            }

                            if (character === '(' || character === '[') {
                                depth += 1
                            } else if (character === ')' || character === ']') {
                                depth = Math.max(0, depth - 1)
                            }

                            if (character === ',' && depth === 0) {
                                selectors.push(currentSelector)
                                currentSelector = ''

                                continue
                            }

                            currentSelector += character
                        }

                        selectors.push(currentSelector)

                        return selectors
                    }

                    const selectorIsAboveFold = (selectorText) =>
                        splitSelectorList(selectorText).some((selector) => {
                            const hadPseudoElement =
                                /::[a-z-]+|:(?:before|after|first-line|first-letter)\b/i.test(
                                    selector,
                                )
                            const querySelector = selector
                                .replace(/::[a-z-]+(?:\([^)]*\))?/gi, '')
                                .replace(
                                    /:(?:before|after|first-line|first-letter)\b/gi,
                                    '',
                                )
                                .trim()
                            const normalizedQuery =
                                querySelector === '' && hadPseudoElement
                                    ? '*'
                                    : querySelector

                            if (normalizedQuery === '') {
                                return false
                            }

                            if (
                                [':root', 'html', 'body'].includes(
                                    normalizedQuery,
                                )
                            ) {
                                return true
                            }

                            try {
                                return Array.from(
                                    document.querySelectorAll(normalizedQuery),
                                ).some(elementIsAboveFold)
                            } catch {
                                return false
                            }
                        })

                    const selectorMatchesDocument = (selectorText) =>
                        splitSelectorList(selectorText).some((selector) => {
                            const querySelector = selector
                                .replace(/::[a-z-]+(?:\([^)]*\))?/gi, '')
                                .replace(
                                    /:(?:before|after|first-line|first-letter)\b/gi,
                                    '',
                                )
                                .trim()

                            if (querySelector === '') {
                                return false
                            }

                            try {
                                return (
                                    document.querySelector(querySelector) !==
                                    null
                                )
                            } catch {
                                return false
                            }
                        })

                    const collectThemeDeclarations = (rule) => {
                        const selectorDeclarations =
                            themeDeclarations.get(rule.selectorText) ??
                            new Map()

                        for (const property of Array.from(rule.style ?? [])) {
                            if (!property.startsWith('--')) {
                                continue
                            }

                            selectorDeclarations.set(
                                property,
                                rule.style.getPropertyValue(property),
                            )
                        }

                        if (selectorDeclarations.size > 0) {
                            themeDeclarations.set(
                                rule.selectorText,
                                selectorDeclarations,
                            )
                        }
                    }

                    const collectNestedRules = (rules, context = {}) => {
                        const nestedRules = []

                        for (const nestedRule of Array.from(rules ?? [])) {
                            nestedRules.push(
                                ...collectRule(nestedRule, context),
                            )
                        }

                        return nestedRules
                    }

                    const collectRule = (rule, context = {}) => {
                        const sourceOrder = ruleSequence
                        const isActive = context.isActive !== false
                        ruleSequence += 1

                        if (rule instanceof CSSStyleRule) {
                            if (context.layerName === 'theme') {
                                if (isActive) {
                                    collectThemeDeclarations(rule)
                                }

                                return []
                            }

                            if (
                                isActive &&
                                (selectorIsAboveFold(rule.selectorText) ||
                                    (rule.selectorText.includes('.no-js') &&
                                        selectorMatchesDocument(
                                            rule.selectorText.replaceAll(
                                                '.no-js',
                                                'html',
                                            ),
                                        )) ||
                                    (['none', 'hidden'].includes(
                                        rule.style.display,
                                    ) &&
                                        selectorMatchesDocument(
                                            rule.selectorText,
                                        )) ||
                                    (rule.style.visibility === 'hidden' &&
                                        selectorMatchesDocument(
                                            rule.selectorText,
                                        )))
                            ) {
                                return [
                                    { css: rule.cssText, order: sourceOrder },
                                ]
                            }

                            return []
                        }

                        if (
                            rule instanceof CSSFontFaceRule ||
                            rule instanceof CSSKeyframesRule ||
                            (typeof CSSPropertyRule !== 'undefined' &&
                                rule instanceof CSSPropertyRule)
                        ) {
                            return isActive
                                ? [{ css: rule.cssText, order: sourceOrder }]
                                : []
                        }

                        if (
                            typeof CSSLayerBlockRule !== 'undefined' &&
                            rule instanceof CSSLayerBlockRule
                        ) {
                            const layerName = rule.name

                            const nestedRules = collectNestedRules(
                                rule.cssRules,
                                {
                                    ...context,
                                    layerName,
                                },
                            )

                            if (nestedRules.length === 0) {
                                return []
                            }

                            if (layerName === 'theme') {
                                return []
                            }

                            return nestedRules.map((nestedRule) => ({
                                ...nestedRule,
                                css:
                                    layerName === ''
                                        ? `@layer { ${nestedRule.css} }`
                                        : `@layer ${layerName} { ${nestedRule.css} }`,
                            }))
                        }

                        if (rule instanceof CSSMediaRule) {
                            const mediaMatches =
                                isActive &&
                                window.matchMedia(rule.conditionText).matches

                            const nestedRules = collectNestedRules(
                                rule.cssRules,
                                {
                                    ...context,
                                    isActive: mediaMatches,
                                },
                            )

                            if (nestedRules.length > 0) {
                                return nestedRules.map((nestedRule) => ({
                                    ...nestedRule,
                                    css: `@media ${rule.conditionText} { ${nestedRule.css} }`,
                                }))
                            }

                            return []
                        }

                        if (rule instanceof CSSSupportsRule) {
                            const supportsCondition =
                                isActive && CSS.supports(rule.conditionText)
                            const nestedRules = collectNestedRules(
                                rule.cssRules,
                                {
                                    ...context,
                                    isActive: supportsCondition,
                                },
                            )

                            if (nestedRules.length > 0) {
                                return nestedRules.map((nestedRule) => ({
                                    ...nestedRule,
                                    css: `@supports ${rule.conditionText} { ${nestedRule.css} }`,
                                }))
                            }

                            return []
                        }

                        if (
                            typeof CSSContainerRule !== 'undefined' &&
                            rule instanceof CSSContainerRule
                        ) {
                            const nestedRules = collectNestedRules(
                                rule.cssRules,
                                context,
                            )

                            if (nestedRules.length > 0) {
                                return nestedRules.map((nestedRule) => ({
                                    ...nestedRule,
                                    css: `@container ${rule.conditionText} { ${nestedRule.css} }`,
                                }))
                            }

                            return []
                        }

                        if (rule.cssRules) {
                            return collectNestedRules(rule.cssRules, context)
                        }

                        return []
                    }

                    for (const stylesheet of Array.from(document.styleSheets)) {
                        if (!stylesheetIsEligible(stylesheet)) {
                            continue
                        }

                        try {
                            for (const rule of Array.from(
                                stylesheet.cssRules ?? [],
                            )) {
                                collectedRules.push(...collectRule(rule))
                            }
                        } catch {
                            // Cross-origin stylesheets cannot be inspected by the browser.
                        }
                    }

                    const usedThemeVariables = new Set()
                    const findUsedThemeVariables = (text) => {
                        for (const match of text.matchAll(
                            /var\((--[^),\s]+)/g,
                        )) {
                            usedThemeVariables.add(match[1])
                        }
                    }

                    for (const rule of collectedRules) {
                        findUsedThemeVariables(rule.css)
                    }

                    let previousSize = -1

                    while (previousSize !== usedThemeVariables.size) {
                        previousSize = usedThemeVariables.size

                        for (const declarations of themeDeclarations.values()) {
                            for (const variable of Array.from(
                                usedThemeVariables,
                            )) {
                                const value = declarations.get(variable)

                                if (typeof value === 'string') {
                                    findUsedThemeVariables(value)
                                }
                            }
                        }
                    }

                    const themeRules = Array.from(themeDeclarations.entries())
                        .map(([selector, declarations], index) => {
                            const declarationText = Array.from(
                                usedThemeVariables,
                            )
                                .filter((variable) =>
                                    declarations.has(variable),
                                )
                                .map(
                                    (variable) =>
                                        `${variable}: ${declarations.get(variable)};`,
                                )
                                .join(' ')

                            return declarationText === ''
                                ? null
                                : {
                                      css: `${selector} { ${declarationText} }`,
                                      order: index - themeDeclarations.size,
                                      themeDeclarations: Object.fromEntries(
                                          Array.from(usedThemeVariables)
                                              .filter((variable) =>
                                                  declarations.has(variable),
                                              )
                                              .map((variable) => [
                                                  variable,
                                                  declarations.get(variable),
                                              ]),
                                      ),
                                      themeSelector: selector,
                                  }
                        })
                        .filter((rule) => rule !== null)

                    return [...themeRules, ...collectedRules]
                },
                {
                    extraFoldPixels,
                    foldMultiplier,
                    stylesheetPaths: eligibleStylesheetPaths,
                },
            )

            for (const rule of mergeCriticalCssRules(rules)) {
                const occurrenceKey = rule.themeSelector
                    ? `theme\u0000${rule.themeSelector}`
                    : `${rule.order}\u0000${rule.css}`

                const existingRule = targetRules.get(occurrenceKey)
                const [mergedRule] = mergeCriticalCssRules(
                    existingRule ? [existingRule, rule] : [rule],
                )

                targetRules.set(occurrenceKey, mergedRule)
            }
        }
    }

    return targetRules
}

try {
    const concurrency = Math.min(captureConcurrency, captures.length)

    await Promise.all(
        Array.from({ length: concurrency }, async (_, workerIndex) => {
            for (
                let captureIndex = workerIndex;
                captureIndex < captures.length;
                captureIndex += concurrency
            ) {
                await capture(captures[captureIndex])
            }
        }),
    )
} catch (error) {
    if (error instanceof UnreachableTargetError) {
        await closeBrowser()
        console.error(error.message)

        terminateProcess(UNREACHABLE_TARGET_EXIT_CODE)
    }

    throw error
} finally {
    await closeBrowser()
}

if (successfulCaptures !== targets.length) {
    throw new Error(
        `Critical CSS generation captured ${successfulCaptures} of ${targets.length} required targets.`,
    )
}

await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, {
    recursive: true,
})
const mergedRules = mergeCriticalCssRules(criticalRuleOccurrences)
const referencedCustomProperties = new Set(
    mergedRules
        .filter((rule) => !rule.css.trimStart().startsWith('@property '))
        .flatMap((rule) =>
            Array.from(
                rule.css.matchAll(/var\(\s*(--[a-zA-Z0-9_-]+)/g),
                (match) => match[1],
            ),
        ),
)
const rankedRules = rankCriticalCssRules(
    mergedRules.filter((rule) => {
        const propertyMatch = rule.css.match(
            /^\s*@property\s+(--[a-zA-Z0-9_-]+)/,
        )

        return (
            propertyMatch === null ||
            referencedCustomProperties.has(propertyMatch[1])
        )
    }),
)
const {
    outputRules,
    truncated,
    rankedRuleCount,
    outputRuleCount,
    omittedRuleCount,
} = truncateCriticalCssRules(rankedRules, outputCssBudget)

const output = outputRules.join('\n') + '\n'

if (outputRules.length === 0) {
    throw new Error('Critical CSS generation produced no CSS rules.')
}

await fs.writeFile(outputPath, output)
await fs.writeFile(
    `${outputPath}.json`,
    `${JSON.stringify(
        {
            expected_stylesheet_paths: expectedStylesheetPaths,
            activated_stylesheet_paths: Array.from(
                activatedStylesheetPaths,
            ).sort(),
            readable_stylesheet_paths: Array.from(
                readableStylesheetPaths,
            ).sort(),
            stylesheet_rule_count: readableStylesheetRuleCount,
            truncated,
            ranked_rule_count: rankedRuleCount,
            output_rule_count: outputRuleCount,
            omitted_rule_count: omittedRuleCount,
            output_bytes: Buffer.byteLength(output, 'utf8'),
            output_sha256: (await import('node:crypto'))
                .createHash('sha256')
                .update(output)
                .digest('hex'),
        },
        null,
        2,
    )}\n`,
)
