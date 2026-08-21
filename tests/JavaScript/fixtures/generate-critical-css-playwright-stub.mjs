import { writeFile } from 'node:fs/promises'

let routeHandler
let currentUrl = 'https://public.example.test/landing'

const page = {
    async addInitScript() {},
    async close() {},
    async evaluate() {
        // The rendered document deliberately contains no eligible stylesheet.
        return []
    },
    async goto(url) {
        currentUrl = url
        const observations = []
        const requestHeaders = { 'x-fixture-request': '1' }
        const route = {
            request: () => ({
                headers: () => requestHeaders,
                url: () => url,
            }),
            abort: async () => {
                observations.push({ action: 'abort', url })
            },
            continue: async (options = {}) => {
                observations.push({
                    action: 'continue',
                    headers: options.headers ?? requestHeaders,
                    url,
                })
            },
            fetch: async (options = {}) => {
                observations.push({
                    action: 'fetch',
                    headers: options.headers ?? requestHeaders,
                    url: options.url ?? url,
                })

                return { headers: () => ({}) }
            },
            fulfill: async () => {},
        }

        await routeHandler(route)

        if (typeof process.env.CAPELL_CAPTURE_OBSERVATION_PATH === 'string') {
            await writeFile(
                process.env.CAPELL_CAPTURE_OBSERVATION_PATH,
                JSON.stringify(observations),
            )
        }

        return {
            ok: () => true,
            status: () => 200,
        }
    },
    async route(_pattern, handler) {
        routeHandler = handler
    },
    url: () => currentUrl,
}

export const chromium = {
    async launch() {
        return {
            async close() {},
            async newPage() {
                return page
            },
        }
    },
}
