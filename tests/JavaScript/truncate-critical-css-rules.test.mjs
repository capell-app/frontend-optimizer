import assert from 'node:assert/strict'
import test from 'node:test'

import { truncateCriticalCssRules } from '../../resources/js/truncate-critical-css-rules.mjs'

test('keeps ranked whole rules until the next rule exceeds the byte budget', () => {
    const rankedRules = [
        ':root { --color: red; }',
        '.hero { display: grid; }',
        '.footer { display: none; }',
    ]
    const budget = Buffer.byteLength(`${rankedRules[0]}\n${rankedRules[1]}\n`)

    assert.deepEqual(truncateCriticalCssRules(rankedRules, budget), {
        outputRules: rankedRules.slice(0, 2),
        outputBytes: budget,
        truncated: true,
        rankedRuleCount: 3,
        outputRuleCount: 2,
        omittedRuleCount: 1,
    })
})

test('preserves every ranked rule when no budget is configured', () => {
    const rankedRules = ['.first { color: red; }', '.second { color: blue; }']
    const result = truncateCriticalCssRules(rankedRules, null)

    assert.deepEqual(result.outputRules, rankedRules)
    assert.equal(result.truncated, false)
    assert.equal(result.rankedRuleCount, 2)
    assert.equal(result.outputRuleCount, 2)
    assert.equal(result.omittedRuleCount, 0)
})

test('counts utf8 bytes and never emits a partial rule', () => {
    const rankedRules = [
        '.icon::before { content: "✓"; }',
        '.next { color: red; }',
    ]
    const firstRuleBytes = Buffer.byteLength(`${rankedRules[0]}\n`, 'utf8')
    const result = truncateCriticalCssRules(rankedRules, firstRuleBytes)

    assert.deepEqual(result.outputRules, [rankedRules[0]])
    assert.equal(result.outputBytes, firstRuleBytes)
    assert.equal(result.truncated, true)
})
