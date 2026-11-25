// A Playwright stand-in that settles intercepted requests the way Playwright
// 1.61.1 does, so the generator's route teardown can be tested without a
// browser:
//
// - A route settles once. Settling it again, including after Playwright
//   settled it itself, fails with "Route is already handled!".
// - Route events are dispatched without awaiting the handler, so a handler
//   rejection is an unhandled rejection that ends the process.
// - Once the page's route list is empty, the next handler to finish drops
//   interception and Playwright continues every other in-flight route
//   itself (Page._onRoute, then Route.removeHandler on the server).
// - Closing the page or browser rejects in-flight fetches, rejects later
//   settles with a target-closed error, and stalls new route events.
//
// After the document arrives, the page requests two module chunks that the
// slow origin only answers once the capture has finished, as observed in
// production. CAPELL_ROUTE_TEARDOWN_STATUS sets the document's status.
// CAPELL_ROUTE_TEARDOWN_GOTO_TIMEOUTS makes that many navigations fail first
// with Playwright's TimeoutError, as an overloaded origin does.
// CAPELL_ROUTE_TEARDOWN_GOTO_MILLISECONDS models a navigation that takes that
// long to deliver its document: it times out, without sleeping, only when the
// timeout it was given (Playwright's default is 30 seconds) is shorter.
//
// CAPELL_ROUTE_TEARDOWN_STYLESHEET sets how the eligible stylesheet ends up:
// "ready" (default), "failed" (its load errored, so no sheet ever exists) or
// "empty" (it loaded with no rules). waitForFunction runs the generator's real
// predicate against a minimal document in that state and, like Playwright,
// times out when the predicate is still false, so a predicate that can never
// be satisfied is a timeout here too. CAPELL_ROUTE_TEARDOWN_STYLESHEET_MILLISECONDS
// models a stylesheet that takes that long to become readable: it times out,
// without sleeping, only when the timeout it was given (Playwright's default
// is 30 seconds) is shorter.
import { writeFile } from 'node:fs/promises'
import { setImmediate as yieldToEventLoop } from 'node:timers/promises'

const documentStatus = Number(process.env.CAPELL_ROUTE_TEARDOWN_STATUS ?? 200)
const observations = { navigations: [], routes: [] }
const gotoMilliseconds = Number(
    process.env.CAPELL_ROUTE_TEARDOWN_GOTO_MILLISECONDS ?? 0,
)
let remainingGotoTimeouts = Number(
    process.env.CAPELL_ROUTE_TEARDOWN_GOTO_TIMEOUTS ?? 0,
)
// The public origin the stubbed page loads its chunks from; a worktree serves
// it on its own port while the private loopback origin uses the default one.
const publicOrigin =
    process.env.CAPELL_ROUTE_TEARDOWN_PUBLIC_ORIGIN ??
    'https://public.example.test'
const stylesheetState = process.env.CAPELL_ROUTE_TEARDOWN_STYLESHEET ?? 'ready'
const stylesheetMilliseconds = Number(
    process.env.CAPELL_ROUTE_TEARDOWN_STYLESHEET_MILLISECONDS ?? 0,
)
const pages = []

const withFakeDocument = (callback) => {
    const href = 'https://public.example.test/build/hero.css'
    const sheet =
        stylesheetState === 'failed'
            ? null
            : { href, cssRules: stylesheetState === 'empty' ? [] : [{}] }
    const link = {
        dataset:
            stylesheetState === 'failed'
                ? { capellStylesheetState: 'failed' }
                : {},
        href,
        sheet,
    }

    globalThis.window = { location: { href: 'https://public.example.test/' } }
    globalThis.document = {
        querySelectorAll: () => [link],
        styleSheets: sheet === null ? [] : [sheet],
    }

    try {
        return callback()
    } finally {
        delete globalThis.window
        delete globalThis.document
    }
}

const createPage = () => {
    let routeHandlers = []
    let closeCalled = false
    let closed = false
    let currentUrl
    let evaluations = 0
    let ignoreErrors = false
    let startTeardown
    let rejectFetches
    const teardown = new Promise((resolve) => {
        startTeardown = resolve
    })
    const fetchesRejected = new Promise((_resolve, reject) => {
        rejectFetches = reject
    })
    fetchesRejected.catch(() => {})
    const inFlight = new Set()
    const activeInvocations = new Set()

    const createRoute = (url, { isNavigation, respond }) => {
        const record = { url, settles: [], playwrightContinues: 0, fetches: [] }
        let settledByClient = false
        let settledByServer = false
        let markHandled
        const handled = new Promise((resolve) => {
            markHandled = resolve
        })
        observations.routes.push(record)

        const settle = async (action) => {
            if (settledByClient) {
                throw new Error('Route is already handled!')
            }

            record.settles.push(action)
            await yieldToEventLoop()

            if (closed) {
                throw new Error(
                    `route.${action}: Target page, context or browser has been closed`,
                )
            }

            if (settledByServer) {
                throw new Error(`route.${action}: Route is already handled!`)
            }

            settledByServer = true
            settledByClient = true
            inFlight.delete(entry)
            markHandled()
        }
        const route = {
            abort: async () => settle('abort'),
            continue: async () => settle('continue'),
            fetch: async (options = {}) => {
                record.fetches.push({
                    url: options.url ?? null,
                    host: options.headers?.host ?? null,
                    forwardedHost:
                        options.headers?.['X-Forwarded-Host'] ?? null,
                })
                const status = await Promise.race([respond(), fetchesRejected])

                return { headers: () => ({}), status: () => status }
            },
            fulfill: async ({ response }) => {
                await settle('fulfill')
                entry.status = response.status()
            },
            request: () => ({
                headers: () => ({}),
                isNavigationRequest: () => isNavigation,
                url: () => url,
            }),
        }
        const entry = {
            continueByPlaywright() {
                if (settledByServer) {
                    return
                }

                settledByServer = true
                record.playwrightContinues += 1
                inFlight.delete(entry)
            },
            handled,
            route,
            status: undefined,
        }

        return entry
    }

    const dropInterception = () => {
        for (const entry of [...inFlight]) {
            entry.continueByPlaywright()
        }
    }

    const handleRoute = async (entry) => {
        if (closeCalled) {
            return
        }

        const [handler] = routeHandlers

        if (handler === undefined) {
            entry.continueByPlaywright()

            return
        }

        inFlight.add(entry)
        let complete
        const invocation = {
            done: new Promise((resolve) => {
                complete = resolve
            }),
            handlerDone: handler(entry.route),
            threw: false,
        }
        activeInvocations.add(invocation)

        try {
            await Promise.all([entry.handled, invocation.handlerDone])
        } catch (error) {
            invocation.threw = true

            if (ignoreErrors) {
                entry.continueByPlaywright()

                return
            }

            throw error
        } finally {
            complete()
            activeInvocations.delete(invocation)
        }

        if (routeHandlers.length === 0) {
            dropInterception()
        }
    }

    const dispatch = (entry) => {
        // Playwright does not await route handlers.
        void handleRoute(entry)
    }

    const page = {
        async addInitScript() {},
        async close() {
            if (closeCalled) {
                return
            }

            closeCalled = true
            startTeardown()
            rejectFetches(new Error('route.fetch: Request context disposed.'))
            await Promise.all(
                [...activeInvocations].map(
                    (invocation) => invocation.handlerDone,
                ),
            )
            closed = true
        },
        async emulateMedia() {},
        async evaluate(_callback, argument) {
            evaluations += 1

            if (evaluations === 1) {
                return ['/build/hero.css']
            }

            if (evaluations === 2) {
                return stylesheetState === 'ready'
                    ? [{ path: '/build/hero.css', ruleCount: 1 }]
                    : []
            }

            if (evaluations === 3 && stylesheetState !== 'ready') {
                return [
                    stylesheetState === 'failed'
                        ? 'failed to load'
                        : 'loaded with no readable rules',
                ]
            }

            if (argument?.stylesheetPaths) {
                return [{ css: '.hero { display: grid; }', order: 0 }]
            }
        },
        async goto(url, options = {}) {
            observations.navigations.push({ timeout: options.timeout })

            if (
                remainingGotoTimeouts > 0 ||
                gotoMilliseconds > (options.timeout ?? 30_000)
            ) {
                remainingGotoTimeouts = Math.max(0, remainingGotoTimeouts - 1)
                const timeout = new Error(
                    `page.goto: Timeout ${options.timeout ?? 30000}ms exceeded.`,
                )
                timeout.name = 'TimeoutError'

                throw timeout
            }

            currentUrl = url
            const document = createRoute(url, {
                isNavigation: true,
                respond: async () => documentStatus,
            })
            dispatch(document)
            await document.handled

            let firstChunk

            for (const index of [0, 1]) {
                const chunk = createRoute(
                    `${publicOrigin}/build/assets/chunk-${index}.js`,
                    {
                        isNavigation: false,
                        respond: async () => {
                            await teardown

                            if (index === 1) {
                                await firstChunk.handled
                            }

                            await yieldToEventLoop()

                            return 200
                        },
                    },
                )

                if (index === 0) {
                    firstChunk = chunk
                }

                dispatch(chunk)
            }

            await yieldToEventLoop()

            return {
                headers: () => ({}),
                ok: () => document.status < 400,
                status: () => document.status,
            }
        },
        async route(_pattern, handler) {
            routeHandlers = [handler, ...routeHandlers]
        },
        async setViewportSize() {},
        async unrouteAll({ behavior } = {}) {
            routeHandlers = []
            startTeardown()

            if (behavior === 'ignoreErrors') {
                ignoreErrors = true
            } else if (behavior === 'wait') {
                await Promise.all(
                    [...activeInvocations]
                        .filter((invocation) => !invocation.threw)
                        .map((invocation) => invocation.done),
                )
            }

            dropInterception()
        },
        url: () => currentUrl,
        async waitForFunction(predicate, argument, options = {}) {
            const timeout = options.timeout ?? 30_000
            const settled = withFakeDocument(() => predicate(argument))

            if (!settled || stylesheetMilliseconds > timeout) {
                const error = new Error(
                    `page.waitForFunction: Timeout ${timeout}ms exceeded.`,
                )
                error.name = 'TimeoutError'

                throw error
            }
        },
    }

    pages.push(page)

    return page
}

export const chromium = {
    async launch() {
        return {
            async close() {
                await Promise.all(pages.map((page) => page.close()))
                await writeFile(
                    process.env.CAPELL_CAPTURE_OBSERVATION_PATH,
                    JSON.stringify(observations),
                )
            },
            async newPage() {
                return createPage()
            },
        }
    },
}
