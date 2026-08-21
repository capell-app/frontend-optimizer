const page = {
    async addInitScript() {},
    async close() {},
    async evaluate() {
        // The rendered document deliberately contains no eligible stylesheet.
        return []
    },
    async goto() {
        return {
            ok: () => true,
            status: () => 200,
        }
    },
    async route() {},
    url: () => 'https://public.example.test/landing',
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
