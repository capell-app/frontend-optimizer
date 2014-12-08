import { writeFile } from 'node:fs/promises'
import { setTimeout } from 'node:timers/promises'

const observations = { active: 0, maximum: 0, urls: [] }

export const chromium = {
    async launch() {
        return {
            async close() {
                await writeFile(
                    process.env.CAPELL_CAPTURE_OBSERVATION_PATH,
                    JSON.stringify(observations),
                )
            },
            async newPage() {
                observations.active += 1
                observations.maximum = Math.max(
                    observations.maximum,
                    observations.active,
                )
                let currentUrl
                let evaluations = 0

                return {
                    async addInitScript() {},
                    async close() {
                        observations.active -= 1
                    },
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
                            return [
                                { css: '.hero { display: grid; }', order: 0 },
                            ]
                        }
                    },
                    async goto(url) {
                        currentUrl = url
                        observations.urls.push(url)
                        await setTimeout(20)

                        return { ok: () => true, status: () => 200 }
                    },
                    async route() {},
                    async setViewportSize() {},
                    async unrouteAll() {},
                    url: () => currentUrl,
                    async waitForFunction() {},
                }
            },
        }
    },
}
