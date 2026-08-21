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
const packageDirectory = path.resolve(directory, '../..')
const generatorPath = path.join(
    packageDirectory,
    'resources/js/generate-critical-css.mjs',
)
const playwrightLoaderPath = path.join(
    directory,
    'fixtures/generate-critical-css-playwright-loader.mjs',
)

test('fails closed when an expected eligible stylesheet is absent from the rendered document', async () => {
    const temporaryDirectory = await mkdtemp(
        path.join(os.tmpdir(), 'capell-critical-css-'),
    )
    const payloadPath = path.join(temporaryDirectory, 'payload.json')
    const outputPath = path.join(temporaryDirectory, 'critical.css')
    const observationPath = path.join(temporaryDirectory, 'observations.json')

    await writeFile(
        payloadPath,
        JSON.stringify({
            eligible_stylesheet_paths: ['/build/assets/site.css'],
            targets: [
                {
                    address: '127.0.0.1',
                    host: 'public.example.test',
                    url: 'https://public.example.test/landing?access_token=never-print',
                },
            ],
        }),
    )

    try {
        await assert.rejects(
            execFileAsync(
                process.execPath,
                [
                    '--loader',
                    playwrightLoaderPath,
                    generatorPath,
                    payloadPath,
                    outputPath,
                ],
                {
                    env: {
                        ...process.env,
                        CAPELL_CAPTURE_OBSERVATION_PATH: observationPath,
                        CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET:
                            'public-capture-secret',
                    },
                },
            ),
            (error) => {
                assert.equal(error.code, 1)
                assert.match(
                    error.stderr,
                    /Expected eligible stylesheet was absent from the rendered document\./,
                )
                assert.doesNotMatch(error.stderr, /access_token|never-print/)

                return true
            },
        )

        const observations = JSON.parse(
            await readFile(observationPath, 'utf8'),
        )

        assert.equal(observations.length, 1)
        assert.equal(observations[0].action, 'continue')
        assert.equal(
            observations[0].headers['X-Capell-HTML-Cache-Bypass'],
            undefined,
        )
    } finally {
        await rm(temporaryDirectory, { force: true, recursive: true })
    }
})

test('sends the cache bypass secret only to the private origin request', async () => {
    const temporaryDirectory = await mkdtemp(
        path.join(os.tmpdir(), 'capell-critical-css-'),
    )
    const payloadPath = path.join(temporaryDirectory, 'payload.json')
    const outputPath = path.join(temporaryDirectory, 'critical.css')
    const observationPath = path.join(temporaryDirectory, 'observations.json')
    const secret = 'private-capture-secret'

    await writeFile(
        payloadPath,
        JSON.stringify({
            eligible_stylesheet_paths: ['/build/assets/site.css'],
            targets: [
                {
                    address: '127.0.0.1',
                    headers: {
                        Host: 'public.example.test',
                        'X-Forwarded-Host': 'public.example.test',
                        'X-Forwarded-Proto': 'https',
                    },
                    host: 'public.example.test',
                    request_url:
                        'http://127.0.0.1:18992/landing?without_html_cache=1',
                    url: 'https://public.example.test/landing',
                },
            ],
        }),
    )

    try {
        await assert.rejects(
            execFileAsync(
                process.execPath,
                [
                    '--loader',
                    playwrightLoaderPath,
                    generatorPath,
                    payloadPath,
                    outputPath,
                ],
                {
                    env: {
                        ...process.env,
                        CAPELL_CAPTURE_OBSERVATION_PATH: observationPath,
                        CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET: secret,
                    },
                },
            ),
            (error) => {
                assert.equal(error.code, 1)
                assert.match(
                    error.stderr,
                    /Expected eligible stylesheet was absent from the rendered document\./,
                )
                assert.doesNotMatch(error.stderr, new RegExp(secret))

                return true
            },
        )

        const observations = JSON.parse(
            await readFile(observationPath, 'utf8'),
        )
        const privateRequest = observations[0]

        assert.equal(observations.length, 1)
        assert.equal(privateRequest.action, 'fetch')
        assert.equal(
            privateRequest.url,
            'http://127.0.0.1:18992/landing?without_html_cache=1',
        )
        assert.equal(
            privateRequest.headers['X-Capell-HTML-Cache-Bypass'],
            secret,
        )
        assert.equal(privateRequest.headers.Host, 'public.example.test')
        assert.equal(privateRequest.headers.host, 'public.example.test')
        assert.equal(
            privateRequest.headers['X-Forwarded-Host'],
            'public.example.test',
        )
        assert.equal(privateRequest.headers['X-Forwarded-Proto'], 'https')
    } finally {
        await rm(temporaryDirectory, { force: true, recursive: true })
    }
})
