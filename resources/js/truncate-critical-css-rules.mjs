export const truncateCriticalCssRules = (rankedRules, maxBytes) => {
    const outputRules = []
    let outputBytes = 0

    for (const rule of rankedRules) {
        const ruleBytes = Buffer.byteLength(`${rule}\n`, 'utf8')

        if (maxBytes !== null && outputBytes + ruleBytes > maxBytes) {
            break
        }

        outputRules.push(rule)
        outputBytes += ruleBytes
    }

    return {
        outputRules,
        outputBytes,
        truncated: outputRules.length < rankedRules.length,
        rankedRuleCount: rankedRules.length,
        outputRuleCount: outputRules.length,
        omittedRuleCount: rankedRules.length - outputRules.length,
    }
}
