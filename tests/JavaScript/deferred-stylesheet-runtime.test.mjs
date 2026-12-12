import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'

const php = readFileSync(
    new URL('../../src/Support/DeferredStylesheetScript.php', import.meta.url),
    'utf8',
)
const runtime = php.match(/CONTENT = "(.*)";/)[1]

const link = ({ rel, media = '', sheet = null }) => {
    const attributes = new Set(['data-deferred-stylesheet'])
    const listeners = []

    return {
        rel,
        media,
        sheet,
        setAttribute: (name) => attributes.add(name),
        hasAttribute: (name) => attributes.has(name),
        addEventListener: (type, listener) => listeners.push([type, listener]),
        dispatch: (type) =>
            listeners
                .filter(([name]) => name === type)
                .forEach(([, listener]) => listener()),
    }
}

const run = (links) => {
    const document = {
        querySelectorAll: () =>
            links.filter(
                (candidate) =>
                    !candidate.hasAttribute('data-deferred-stylesheet-applied'),
            ),
    }

    new Function('document', runtime)(document)
}

test('applies a preload link at once, even when its load event fired before the script ran', () => {
    const preload = link({ rel: 'preload' })

    run([preload])

    assert.equal(preload.rel, 'stylesheet')
})

test('switches an already loaded print stylesheet to all media at once', () => {
    const loaded = link({ rel: 'stylesheet', media: 'print', sheet: {} })

    run([loaded])

    assert.equal(loaded.media, 'all')
})

test('switches a print stylesheet to all media when it finishes loading', () => {
    const pending = link({ rel: 'stylesheet', media: 'print' })

    run([pending])
    assert.equal(pending.media, 'print')

    pending.dispatch('load')
    assert.equal(pending.media, 'all')
})

test('leaves links it has already handled alone when it runs again', () => {
    const pending = link({ rel: 'stylesheet', media: 'print' })

    run([pending])
    run([pending])
    pending.dispatch('load')

    assert.equal(pending.media, 'all')
})
