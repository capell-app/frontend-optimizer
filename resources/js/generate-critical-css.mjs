import fs from 'node:fs/promises'
import { chromium } from 'playwright'

const [payloadPath, outputPath] = process.argv.slice(2)

if (!payloadPath || !outputPath) {
    console.error(
        'Usage: node generate-critical-css.mjs <payload-json> <output-css>',
    )

    throw new Error('Missing required critical CSS generator arguments.')
}

const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'))
const viewports =
    Array.isArray(payload.viewports) && payload.viewports.length > 0
        ? payload.viewports
        : [{ width: 1440, height: 900 }]
const eligibleStylesheetPaths = Array.isArray(payload.eligible_stylesheet_paths)
    ? payload.eligible_stylesheet_paths.filter(
          (path) => typeof path === 'string' && path.length > 0,
      )
    : []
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
const targets = Array.isArray(payload.targets)
    ? payload.targets.filter(
          (target) =>
              target &&
              typeof target.url === 'string' &&
              typeof target.host === 'string' &&
              typeof target.address === 'string',
      )
    : []
const colorSchemes = Array.isArray(payload.color_schemes)
    ? payload.color_schemes.filter((scheme) =>
          ['light', 'dark'].includes(scheme),
      )
    : ['light', 'dark']

if (targets.length === 0) {
    throw new Error('Missing validated critical CSS generation targets.')
}

const browser = await chromium.launch({
    args: [
        `--host-resolver-rules=${targets
            .map((target) => `MAP ${target.host} ${target.address}`)
            .join(', ')}`,
    ],
})
const criticalRuleCounts = new Map()
const criticalRuleOrder = new Map()
const captures = targets.map((target) => ({ target }))
const wait = (milliseconds) =>
    new Promise((resolve) => setTimeout(resolve, milliseconds))
const navigate = async (page, targetUrl) => {
    const maximumAttempts = 3

    for (let attempt = 1; attempt <= maximumAttempts; attempt += 1) {
        const response = await page.goto(targetUrl.toString(), {
            waitUntil: waitStrategy,
        })

        if (response?.status() !== 429 || attempt === maximumAttempts) {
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
    const page = await browser.newPage({
        colorScheme: colorSchemes[0],
        ignoreHTTPSErrors: payload.ignore_https_errors === true,
        viewport: viewports[0],
    })
    const targetRules = new Set()

    await page.route('**/*', async (route) => {
        const requestUrl = new URL(route.request().url())

        if (requestUrl.origin !== targetUrl.origin) {
            await route.abort()

            return
        }

        await route.continue()
    })
    await page.addInitScript((theme) => {
        try {
            window.localStorage.setItem('capell-theme', theme)
        } catch {
            // Storage may be unavailable; the document class below remains authoritative.
        }
    }, colorSchemes[0])
    const response = await navigate(page, targetUrl)

    if (response && [401, 403, 404, 410].includes(response.status())) {
        await page.close()

        return
    }

    if (!response || !response.ok()) {
        throw new Error(
            `Critical CSS target returned ${response?.status() ?? 'no'} response: ${targetUrl}`,
        )
    }

    const finalUrl = new URL(page.url())
    const normalizedLocation = (url) =>
        `${url.origin}${url.pathname.replace(/\/$/, '')}`

    if (normalizedLocation(finalUrl) !== normalizedLocation(targetUrl)) {
        await page.close()

        return
    }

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

                        return (
                            rectangle.width > 0 &&
                            rectangle.height > 0 &&
                            rectangle.top < viewportHeight &&
                            rectangle.bottom > 0 &&
                            rectangle.left < viewportWidth * 2 &&
                            rectangle.right > viewportWidth * -1
                        )
                    }

                    const selectorIsAboveFold = (selectorText) => {
                        for (const selector of selectorText.split(',')) {
                            const normalizedSelector = selector.trim()

                            if (
                                normalizedSelector === '' ||
                                normalizedSelector.includes('::')
                            ) {
                                continue
                            }

                            try {
                                const elements = Array.from(
                                    document.querySelectorAll(
                                        normalizedSelector,
                                    ),
                                )

                                if (
                                    elements.length > 0 &&
                                    /(contents|hidden|invisible|translate|fixed|absolute)/.test(
                                        normalizedSelector,
                                    )
                                ) {
                                    return true
                                }

                                if (
                                    [':root', 'html', 'body'].includes(
                                        normalizedSelector,
                                    )
                                ) {
                                    return true
                                }

                                for (const element of elements) {
                                    if (elementIsAboveFold(element)) {
                                        return true
                                    }
                                }
                            } catch {
                                continue
                            }
                        }

                        return false
                    }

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
                        if (rule instanceof CSSStyleRule) {
                            if (context.layerName === 'theme') {
                                collectThemeDeclarations(rule)

                                return []
                            }

                            if (selectorIsAboveFold(rule.selectorText)) {
                                return [rule.cssText]
                            }

                            return []
                        }

                        if (
                            rule instanceof CSSFontFaceRule ||
                            rule instanceof CSSKeyframesRule
                        ) {
                            return [rule.cssText]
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

                            return nestedRules.map((nestedRule) =>
                                layerName === ''
                                    ? `@layer { ${nestedRule} }`
                                    : `@layer ${layerName} { ${nestedRule} }`,
                            )
                        }

                        if (rule instanceof CSSMediaRule) {
                            if (
                                !window.matchMedia(rule.conditionText).matches
                            ) {
                                return []
                            }

                            const nestedRules = collectNestedRules(
                                rule.cssRules,
                                context,
                            )

                            if (nestedRules.length > 0) {
                                return [
                                    `@media ${rule.conditionText} { ${nestedRules.join(' ')} }`,
                                ]
                            }

                            return []
                        }

                        if (rule instanceof CSSSupportsRule) {
                            const nestedRules = collectNestedRules(
                                rule.cssRules,
                                context,
                            )

                            if (nestedRules.length > 0) {
                                return [
                                    `@supports ${rule.conditionText} { ${nestedRules.join(' ')} }`,
                                ]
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
                        findUsedThemeVariables(rule)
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
                        .map(([selector, declarations]) => {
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
                                : `${selector} { ${declarationText} }`
                        })
                        .filter((rule) => typeof rule === 'string')

                    return [...themeRules, ...collectedRules]
                },
                {
                    extraFoldPixels,
                    foldMultiplier,
                    stylesheetPaths: eligibleStylesheetPaths,
                },
            )

            for (const rule of rules) {
                targetRules.add(rule)
            }
        }
    }

    await page.close()

    for (const rule of targetRules) {
        if (!criticalRuleOrder.has(rule)) {
            criticalRuleOrder.set(rule, criticalRuleOrder.size)
        }

        criticalRuleCounts.set(rule, (criticalRuleCounts.get(rule) ?? 0) + 1)
    }
}

try {
    const concurrency = Math.min(4, captures.length)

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
} finally {
    await browser.close()
}

await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, {
    recursive: true,
})
const outputRules = []
let outputBytes = 0

const themePriority = (rule) =>
    /^\s*(?::root|\.dark(?:\s|,|\{)|\[data-theme)/.test(rule) ? 1 : 0
const rankedRules = Array.from(criticalRuleCounts.keys()).sort(
    (left, right) => {
        const priorityDifference = themePriority(right) - themePriority(left)

        if (priorityDifference !== 0) {
            return priorityDifference
        }

        const frequencyDifference =
            criticalRuleCounts.get(right) - criticalRuleCounts.get(left)

        return frequencyDifference !== 0
            ? frequencyDifference
            : criticalRuleOrder.get(left) - criticalRuleOrder.get(right)
    },
)

for (const rule of rankedRules) {
    const ruleBytes = Buffer.byteLength(`${rule}\n`, 'utf8')

    if (
        maxInlineCssBytes !== null &&
        outputBytes + ruleBytes > maxInlineCssBytes
    ) {
        throw new Error(
            `Generated critical CSS exceeds the configured ${maxInlineCssBytes}-byte inline budget. Narrow the optimization scope or raise the budget.`,
        )
    }

    outputRules.push(rule)
    outputBytes += ruleBytes
}

const output = outputRules.join('\n') + '\n'

await fs.writeFile(outputPath, output)
