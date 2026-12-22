// A Playwright stand-in for the generator's worker mode and request routing.
//
// Each navigation dispatches the document and then the subresources a real
// marketing page asks for, and waits for every route to settle:
//
// - a versioned runtime script named by a relative URL, so it is requested
//   on the private origin, and cacheable for a year;
// - a hashed build asset on the public origin, cacheable for a year;
// - a no-store JSON fetch on the public origin;
// - an activity beacon POSTed to the public origin.
//
// CAPELL_WORKER_STUB_SESSION_GET=1 adds a no-store GET to /shop/session, the
// request a storefront script makes to start a visitor's session.
//
// CAPELL_WORKER_STUB_DOCUMENT_STATUS sets the document's status. Every launch,
// close and route is recorded and written to CAPELL_CAPTURE_OBSERVATION_PATH
// whenever a browser closes.
import { writeFile } from 'node:fs/promises'

const documentStatus = Number(
    process.env.CAPELL_WORKER_STUB_DOCUMENT_STATUS ?? 200,
)
const publicOrigin = 'https://public.example.test'
const privateOrigin = 'http://127.0.0.1:18992'
const observations = { closes: 0, launches: [], routes: [] }
const year = 'public, max-age=31536000, immutable'
const subresources = [
    {
        cacheControl: year,
        method: 'GET',
        type: 'script',
        url: `${privateOrigin}/_capell/runtime.js?v=1`,
    },
    {
        cacheControl: year,
        method: 'GET',
        type: 'script',
        url: `${publicOrigin}/build/app.js`,
    },
    {
        cacheControl: 'no-store',
        method: 'GET',
        type: 'fetch',
        url: `${publicOrigin}/api/policy`,
    },
    {
        cacheControl: null,
        method: 'POST',
        type: 'ping',
        url: `${publicOrigin}/_capell/activity`,
    },
]

if (process.env.CAPELL_WORKER_STUB_SESSION_GET === '1') {
    subresources.push({
        cacheControl: 'no-store',
        method: 'GET',
        type: 'fetch',
        url: `${publicOrigin}/shop/session`,
    })
}

const record = async () => {
    await writeFile(
        process.env.CAPELL_CAPTURE_OBSERVATION_PATH,
        JSON.stringify(observations),
    )
}

const createRoute = (request, navigation) => {
    const entry = {
        action: null,
        fetchedHost: null,
        fetchedUrl: null,
        method: request.method,
        navigation,
        url: request.url,
    }
    observations.routes.push(entry)

    return {
        abort: async () => {
            entry.action = 'abort'
        },
        continue: async () => {
            entry.action = 'continue'
        },
        fetch: async (options = {}) => {
            entry.fetchedHost = options.headers?.host ?? null
            entry.fetchedUrl = options.url ?? request.url
            const status = navigation ? documentStatus : 200
            const headers = { 'content-length': '18' }

            if (request.cacheControl !== null) {
                headers['cache-control'] = request.cacheControl
            }

            return {
                body: async () => Buffer.from('/* stub response */'),
                headers: () => headers,
                status: () => status,
            }
        },
        fulfill: async (options) => {
            entry.action = options.response ? 'fulfill' : 'fulfill-cached'
        },
        request: () => ({
            headers: () => ({}),
            isNavigationRequest: () => navigation,
            method: () => request.method,
            resourceType: () => request.type,
            url: () => request.url,
        }),
    }
}

const createPage = () => {
    let handler
    let currentUrl
    let evaluations = 0

    return {
        async addInitScript() {},
        async close() {},
        async emulateMedia() {},
        async evaluate(_callback, argument) {
            evaluations += 1

            if (evaluations === 1) {
                return ['/build/hero.css']
            }

            if (evaluations === 2) {
                return [{ path: '/build/hero.css', ruleCount: 1 }]
            }

            if (argument?.stylesheetPaths) {
                return [{ css: '.hero { display: grid; }', order: 0 }]
            }
        },
        async goto(url) {
            currentUrl = url
            await handler(
                createRoute({ method: 'GET', type: 'document', url }, true),
            )

            if (documentStatus < 400) {
                await Promise.all(
                    subresources.map((request) =>
                        handler(createRoute(request, false)),
                    ),
                )
            }

            return {
                headers: () => ({}),
                ok: () => documentStatus < 400,
                status: () => documentStatus,
            }
        },
        async route(_pattern, routeHandler) {
            handler = routeHandler
        },
        async setViewportSize() {},
        async unrouteAll() {},
        url: () => currentUrl,
        async waitForFunction() {},
    }
}

export const chromium = {
    async launch(options = {}) {
        observations.launches.push(options.args ?? [])

        return {
            async close() {
                observations.closes += 1
                await record()
            },
            isConnected: () => true,
            async newPage() {
                return createPage()
            },
        }
    },
}
