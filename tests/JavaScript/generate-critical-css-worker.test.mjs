import assert from 'node:assert/strict'
import { execFile, spawn } from 'node:child_process'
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
    'fixtures/generate-critical-css-worker-loader.mjs',
)
const target = {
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

const workspace = async (extraPayload = {}) => {
    const temporaryDirectory = await mkdtemp(
        path.join(os.tmpdir(), 'capell-critical-css-worker-'),
    )
    const payloadPath = path.join(temporaryDirectory, 'payload.json')

    await writeFile(
        payloadPath,
        JSON.stringify({
            eligible_stylesheet_paths: ['/build/hero.css'],
            targets: [target],
            ...extraPayload,
        }),
    )

    return {
        observationPath: path.join(temporaryDirectory, 'observations.json'),
        output: (name) => path.join(temporaryDirectory, `${name}.css`),
        payloadPath,
        remove: () => rm(temporaryDirectory, { force: true, recursive: true }),
    }
}

const environment = (observationPath, extra = {}) => ({
    ...process.env,
    CAPELL_CAPTURE_OBSERVATION_PATH: observationPath,
    ...extra,
})

const runWorker = (jobs, env) =>
    new Promise((resolve, reject) => {
        const child = spawn(
            process.execPath,
            ['--loader', loaderPath, generatorPath, '--worker'],
            { env },
        )
        let stdout = ''
        let stderr = ''
        child.stdout.on('data', (chunk) => {
            stdout += chunk
        })
        child.stderr.on('data', (chunk) => {
            stderr += chunk
        })
        child.on('error', reject)
        child.on('close', (code) => {
            resolve({
                code,
                replies: stdout
                    .split('\n')
                    .filter((line) => line !== '')
                    .map((line) => JSON.parse(line)),
                stderr,
            })
        })

        for (const job of jobs) {
            child.stdin.write(`${JSON.stringify(job)}\n`)
        }

        child.stdin.end()
    })

test('generates each stdin job with one browser and answers each on stdout', async () => {
    const files = await workspace()

    try {
        const { code, replies } = await runWorker(
            [
                {
                    id: 1,
                    payload: files.payloadPath,
                    output: files.output('a'),
                },
                {
                    id: 2,
                    payload: files.payloadPath,
                    output: files.output('b'),
                },
            ],
            environment(files.observationPath),
        )
        const observations = JSON.parse(
            await readFile(files.observationPath, 'utf8'),
        )

        assert.equal(code, 0)
        assert.deepEqual(replies, [
            { id: 1, status: 'ok' },
            { id: 2, status: 'ok' },
        ])
        assert.match(await readFile(files.output('a'), 'utf8'), /\.hero/)
        assert.match(await readFile(files.output('b'), 'utf8'), /\.hero/)
        assert.equal(observations.launches.length, 1)
        assert.equal(observations.closes, 1)
    } finally {
        await files.remove()
    }
})

test('reuses a cacheable response for later captures in the same worker', async () => {
    const files = await workspace()

    try {
        await runWorker(
            [
                {
                    id: 1,
                    payload: files.payloadPath,
                    output: files.output('a'),
                },
                {
                    id: 2,
                    payload: files.payloadPath,
                    output: files.output('b'),
                },
            ],
            environment(files.observationPath),
        )
        const { routes } = JSON.parse(
            await readFile(files.observationPath, 'utf8'),
        )
        const actions = (suffix) =>
            routes
                .filter((route) => route.url.endsWith(suffix))
                .map((route) => route.action)

        assert.deepEqual(actions('/_capell/runtime.js?v=1'), [
            'fulfill',
            'fulfill-cached',
        ])
        assert.deepEqual(actions('/build/app.js'), [
            'fulfill',
            'fulfill-cached',
        ])
        // A no-store response is fetched every time, and the document is never cached.
        assert.deepEqual(actions('/api/policy'), ['fulfill', 'fulfill'])
        assert.deepEqual(actions('/landing?without_html_cache=1'), [
            'fulfill',
            'fulfill',
        ])
    } finally {
        await files.remove()
    }
})

test('fetches a private-origin subresource with the public Host and aborts writes', async () => {
    const files = await workspace()

    try {
        await execFileAsync(
            process.execPath,
            [
                '--loader',
                loaderPath,
                generatorPath,
                files.payloadPath,
                files.output('single'),
            ],
            { env: environment(files.observationPath) },
        )
        const { routes } = JSON.parse(
            await readFile(files.observationPath, 'utf8'),
        )
        const runtime = routes.find((route) =>
            route.url.endsWith('/_capell/runtime.js?v=1'),
        )
        const beacon = routes.find((route) => route.method === 'POST')

        assert.equal(runtime.action, 'fulfill')
        assert.equal(runtime.fetchedHost, 'public.example.test')
        assert.equal(beacon.action, 'abort')
        assert.equal(beacon.fetchedUrl, null)
    } finally {
        await files.remove()
    }
})

const sessionRoute = async (extraPayload) => {
    const files = await workspace(extraPayload)

    try {
        await execFileAsync(
            process.execPath,
            [
                '--loader',
                loaderPath,
                generatorPath,
                files.payloadPath,
                files.output('single'),
            ],
            {
                env: environment(files.observationPath, {
                    CAPELL_WORKER_STUB_SESSION_GET: '1',
                }),
            },
        )
        const { routes } = JSON.parse(
            await readFile(files.observationPath, 'utf8'),
        )

        return routes.find((route) => route.url.endsWith('/shop/session'))
    } finally {
        await files.remove()
    }
}

test('does not send a GET to a path the payload blocks, such as a session start', async () => {
    const session = await sessionRoute({
        blocked_request_paths: ['*/shop/session'],
    })

    assert.equal(session.method, 'GET')
    assert.equal(session.action, 'abort')
    assert.equal(session.fetchedUrl, null)
})

test('sends a GET the payload does not block', async () => {
    const session = await sessionRoute({
        blocked_request_paths: ['/other/session', '*/shop/sessions'],
    })

    assert.notEqual(session.action, 'abort')
})

test('treats everything but the star in a blocked path as literal text', async () => {
    const session = await sessionRoute({
        blocked_request_paths: ['/shop/sess.on'],
    })

    assert.notEqual(session.action, 'abort')
})

test('reports an unreachable target and starts the next job in a fresh browser', async () => {
    const files = await workspace()

    try {
        const { code, replies } = await runWorker(
            [
                {
                    id: 7,
                    payload: files.payloadPath,
                    output: files.output('a'),
                },
                {
                    id: 8,
                    payload: files.payloadPath,
                    output: files.output('b'),
                },
            ],
            environment(files.observationPath, {
                CAPELL_WORKER_STUB_DOCUMENT_STATUS: '404',
            }),
        )
        const observations = JSON.parse(
            await readFile(files.observationPath, 'utf8'),
        )

        assert.equal(code, 0)
        assert.deepEqual(
            replies.map(({ id, status }) => [id, status]),
            [
                [7, 'unreachable'],
                [8, 'unreachable'],
            ],
        )
        assert.match(replies[0].message, /404/)
        assert.equal(observations.launches.length, 2)
        assert.equal(observations.closes, 2)
    } finally {
        await files.remove()
    }
})

test('exits on its own once it has been idle for the configured time', async () => {
    const files = await workspace()

    try {
        const startedAt = Date.now()
        const child = spawn(
            process.execPath,
            ['--loader', loaderPath, generatorPath, '--worker'],
            {
                env: environment(files.observationPath, {
                    CAPELL_FRONTEND_OPTIMIZER_WORKER_IDLE_SECONDS: '1',
                }),
            },
        )
        const code = await new Promise((resolve) => child.on('close', resolve))

        assert.equal(code, 0)
        assert.ok(Date.now() - startedAt < 10_000)
    } finally {
        await files.remove()
    }
})
