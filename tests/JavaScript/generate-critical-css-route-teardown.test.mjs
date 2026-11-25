import assert from 'node:assert/strict'
import { execFile } from 'node:child_process'
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises'
import os from 'node:os'
import path from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { promisify } from 'node:util'

const execFileAsync = promisify(execFile)
const directory = path.dirname(fileURLToPath(import.meta.url))
const generatorPath = path.resolve(
    directory,
    '../../resources/js/generate-critical-css.mjs',
)
const loaderPath = path.join(
    directory,
    'fixtures/generate-critical-css-route-teardown-loader.mjs',
)

const defaultTarget = {
    address: '127.0.0.1',
    headers: {
        Host: 'public.example.test',
        'X-Forwarded-Host': 'public.example.test',
        'X-Forwarded-Proto': 'https',
    },
    host: 'public.example.test',
    request_url: 'http://127.0.0.1:18992/landing?without_html_cache=1',
    url: 'https://public.example.test/landing',
}

const runGenerator = async (
    documentStatus,
    target = defaultTarget,
    {
        gotoTimeouts = 0,
        navigationMilliseconds = 0,
        renderOptions = {},
        stylesheet = 'ready',
        stylesheetMilliseconds = 0,
    } = {},
) => {
    const temporaryDirectory = await mkdtemp(
        path.join(os.tmpdir(), 'capell-critical-css-teardown-'),
    )
    const payloadPath = path.join(temporaryDirectory, 'payload.json')
    const outputPath = path.join(temporaryDirectory, 'critical.css')
    const observationPath = path.join(temporaryDirectory, 'observations.json')

    await writeFile(
        payloadPath,
        JSON.stringify({
            eligible_stylesheet_paths: ['/build/hero.css'],
            render_options: renderOptions,
            targets: [target],
        }),
    )

    const result = await execFileAsync(
        process.execPath,
        ['--loader', loaderPath, generatorPath, payloadPath, outputPath],
        {
            env: {
                ...process.env,
                CAPELL_CAPTURE_OBSERVATION_PATH: observationPath,
                CAPELL_ROUTE_TEARDOWN_STATUS: String(documentStatus),
                CAPELL_ROUTE_TEARDOWN_GOTO_TIMEOUTS: String(gotoTimeouts),
                CAPELL_ROUTE_TEARDOWN_GOTO_MILLISECONDS: String(
                    navigationMilliseconds,
                ),
                CAPELL_ROUTE_TEARDOWN_STYLESHEET: stylesheet,
                CAPELL_ROUTE_TEARDOWN_STYLESHEET_MILLISECONDS: String(
                    stylesheetMilliseconds,
                ),
                CAPELL_ROUTE_TEARDOWN_PUBLIC_ORIGIN: new URL(target.url).origin,
            },
        },
    ).then(
        ({ stderr }) => ({ code: 0, stderr }),
        (error) => ({ code: error.code, stderr: error.stderr }),
    )

    const readObservations = async () =>
        JSON.parse(await readFile(observationPath, 'utf8'))
    const readOutput = async () => readFile(outputPath, 'utf8')

    return {
        ...result,
        readObservations,
        readOutput,
        cleanUp: () => rm(temporaryDirectory, { force: true, recursive: true }),
    }
}

const assertNoRouteSettledTwiceOrByPlaywright = (observations) => {
    assert.ok(observations.routes.length >= 3)

    for (const route of observations.routes) {
        assert.ok(
            route.settles.length <= 1,
            `${route.url} was settled ${route.settles.length} times`,
        )
        assert.equal(
            route.playwrightContinues,
            0,
            `${route.url} escaped interception and was continued by Playwright`,
        )
    }
}

test('finishes a capture while slow subresources are still in flight without settling any route twice', async () => {
    const run = await runGenerator(200)

    try {
        assert.doesNotMatch(run.stderr, /already handled|Target page/)
        assert.equal(run.code, 0, run.stderr)
        assert.match(await run.readOutput(), /\.hero \{ display: grid; \}/)

        const observations = await run.readObservations()

        assertNoRouteSettledTwiceOrByPlaywright(observations)
        assert.deepEqual(observations.routes[0].settles, ['fulfill'])
    } finally {
        await run.cleanUp()
    }
})

test('keeps an unreachable target terminal while subresources are still in flight', async () => {
    const run = await runGenerator(404)

    try {
        assert.doesNotMatch(run.stderr, /already handled|Target page|disposed/)
        assert.equal(run.code, 65, run.stderr)
        assert.match(run.stderr, /Critical CSS target returned 404 response/)

        assertNoRouteSettledTwiceOrByPlaywright(await run.readObservations())
    } finally {
        await run.cleanUp()
    }
})

test('keeps a non-default public port in the Host header and rewrites subresources onto a default-port private origin', async () => {
    const run = await runGenerator(200, {
        address: '127.0.0.1',
        headers: {
            Host: 'public.example.test:37660',
            'X-Forwarded-Host': 'public.example.test:37660',
            'X-Forwarded-Proto': 'http',
        },
        host: 'public.example.test',
        request_url: 'http://127.0.0.1:80/landing?without_html_cache=1',
        url: 'http://public.example.test:37660/landing',
    })

    try {
        assert.equal(run.code, 0, run.stderr)

        const [document, ...subresources] = (await run.readObservations())
            .routes
        const chunkFetches = subresources.flatMap((route) => route.fetches)

        assert.deepEqual(
            document.fetches.map((fetch) => fetch.host),
            ['public.example.test:37660'],
        )
        assert.ok(chunkFetches.length > 0)

        for (const fetch of chunkFetches) {
            assert.equal(new URL(fetch.url).origin, 'http://127.0.0.1')
            assert.equal(fetch.host, 'public.example.test:37660')
        }
    } finally {
        await run.cleanUp()
    }
})

test('retries a navigation that timed out on a contended host and still captures', async () => {
    const run = await runGenerator(200, defaultTarget, { gotoTimeouts: 2 })

    try {
        assert.equal(run.code, 0, run.stderr)
        assert.match(await run.readOutput(), /\.hero \{ display: grid; \}/)

        const { navigations } = await run.readObservations()

        assert.ok(navigations.length >= 3)

        for (const navigation of navigations) {
            assert.ok(
                navigation.timeout > 30_000,
                `navigation used a ${navigation.timeout}ms timeout`,
            )
        }
    } finally {
        await run.cleanUp()
    }
})

test('reports a navigation that keeps timing out instead of retrying forever', async () => {
    const run = await runGenerator(200, defaultTarget, { gotoTimeouts: 3 })

    try {
        assert.notEqual(run.code, 0)
        assert.match(run.stderr, /Timeout \d+ms exceeded/)
        assert.equal((await run.readObservations()).navigations.length, 3)
    } finally {
        await run.cleanUp()
    }
})

// A navigation that takes longer than Playwright's 30 second default, as on a
// loaded 2-CPU host, must be waited for inside the configured navigation
// budget rather than failed at the fixed default. The stub models the duration
// without sleeping: it times out only when the timeout it was given is shorter.
for (const { budgetSeconds, navigationMilliseconds } of [
    { budgetSeconds: 60, navigationMilliseconds: 45_000 },
    { budgetSeconds: 90, navigationMilliseconds: 75_000 },
]) {
    test(`waits for a ${navigationMilliseconds}ms navigation inside its ${budgetSeconds}s budget instead of failing at 30s`, async () => {
        const run = await runGenerator(200, defaultTarget, {
            navigationMilliseconds,
            renderOptions: { navigation_timeout_seconds: budgetSeconds },
        })

        try {
            assert.equal(run.code, 0, run.stderr)
            assert.match(await run.readOutput(), /\.hero \{ display: grid; \}/)

            const { navigations } = await run.readObservations()

            assert.deepEqual(navigations, [{ timeout: budgetSeconds * 1000 }])
        } finally {
            await run.cleanUp()
        }
    })
}

// A stylesheet that is slow on a loaded host must get the same budget as the
// navigation. The release window failed at Playwright's fixed 30 seconds on a
// wait that has no budget of its own.
test('waits for a slow stylesheet inside the navigation budget instead of failing at 30s', async () => {
    const run = await runGenerator(200, defaultTarget, {
        renderOptions: { navigation_timeout_seconds: 90 },
        stylesheetMilliseconds: 45_000,
    })

    try {
        assert.equal(run.code, 0, run.stderr)
        assert.match(await run.readOutput(), /\.hero \{ display: grid; \}/)
    } finally {
        await run.cleanUp()
    }
})

test('names the stylesheet and the page when a stylesheet outlasts the budget', async () => {
    const run = await runGenerator(200, defaultTarget, {
        renderOptions: { navigation_timeout_seconds: 60 },
        stylesheetMilliseconds: 75_000,
    })

    try {
        assert.equal(run.code, 1)
        assert.match(
            run.stderr,
            /Critical CSS stylesheet \/build\/hero\.css did not finish loading within 60000ms for https:\/\/public\.example\.test\/landing\./,
        )
    } finally {
        await run.cleanUp()
    }
})

// A stylesheet that failed to load can never become readable, so waiting for
// it only burns the budget. It must stop at once and say why.
for (const { stylesheet, reason } of [
    { stylesheet: 'failed', reason: 'failed to load' },
    { stylesheet: 'empty', reason: 'loaded with no readable rules' },
]) {
    test(`reports a ${stylesheet} stylesheet at once instead of waiting out the timeout`, async () => {
        const run = await runGenerator(200, defaultTarget, { stylesheet })

        try {
            assert.equal(run.code, 1)
            assert.doesNotMatch(run.stderr, /Timeout|did not finish loading/)
            assert.match(
                run.stderr,
                new RegExp(
                    `could not be read through CSSOM: /build/hero\\.css ${reason}`,
                ),
            )
        } finally {
            await run.cleanUp()
        }
    })
}
