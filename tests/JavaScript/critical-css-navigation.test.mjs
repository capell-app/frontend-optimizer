import assert from 'node:assert/strict'
import test from 'node:test'

import { cleanCriticalCssProfiles } from '../../resources/dist/critical-css-navigation.js'

test('removes stale critical CSS after a Livewire head merge', () => {
    const styles = [style('old-profile'), style('active-profile')]
    const markers = [marker('old-profile'), marker('active-profile')]
    const root = rootWith(styles, markers)

    cleanCriticalCssProfiles(root)

    assert.equal(styles[0].removed, true)
    assert.equal(styles[1].removed, false)
    assert.equal(markers[0].removed, true)
    assert.equal(markers[1].removed, false)
})

test('removes every critical style when the incoming page uses blocking CSS', () => {
    const styles = [style('old-profile'), style('another-profile')]
    const root = rootWith(styles, [marker('')])

    cleanCriticalCssProfiles(root)

    assert.equal(styles[0].removed, true)
    assert.equal(styles[1].removed, true)
})

const rootWith = (styles, markers) => ({
    querySelectorAll: (selector) =>
        selector.startsWith('meta') ? markers : styles,
})

const marker = (value) => style(value)

const style = (profile) => ({
    removed: false,
    getAttribute: () => profile,
    remove() {
        this.removed = true
    },
})
