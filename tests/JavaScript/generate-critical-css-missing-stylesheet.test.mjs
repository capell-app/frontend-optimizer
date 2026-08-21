import assert from 'node:assert/strict'
import { execFile } from 'node:child_process'
import { mkdtemp, rm, writeFile } from 'node:fs/promises'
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
            execFileAsync(process.execPath, [
                '--loader',
                playwrightLoaderPath,
                generatorPath,
                payloadPath,
                outputPath,
            ]),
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
    } finally {
        await rm(temporaryDirectory, { force: true, recursive: true })
    }
})
