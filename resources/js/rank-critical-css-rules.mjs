const themePriority = (rule) =>
    /^\s*(?::root|\.dark(?:\s|,|\{)|\[data-theme)/.test(rule.css) ? 1 : 0

export const mergeCriticalCssRules = (rules) => {
    const occurrences = new Map()

    for (const rule of rules) {
        if (
            typeof rule.themeSelector === 'string' &&
            rule.themeDeclarations &&
            typeof rule.themeDeclarations === 'object'
        ) {
            const key = `theme\u0000${rule.themeSelector}`
            const existing = occurrences.get(key)
            const themeDeclarations = {
                ...(existing?.themeDeclarations ?? {}),
                ...rule.themeDeclarations,
            }
            const declarationText = Object.entries(themeDeclarations)
                .map(([property, value]) => `${property}: ${value};`)
                .join(' ')

            occurrences.set(key, {
                ...rule,
                css: `${rule.themeSelector} { ${declarationText} }`,
                order: Math.min(existing?.order ?? rule.order, rule.order),
                themeDeclarations,
            })

            continue
        }

        occurrences.set(`${rule.order}\u0000${rule.css}`, rule)
    }

    return Array.from(occurrences.values())
}

export const rankCriticalCssRules = (rules) =>
    Array.from(rules)
        .sort((left, right) => {
            const priorityDifference =
                themePriority(right) - themePriority(left)

            if (priorityDifference !== 0) {
                return priorityDifference
            }

            const orderDifference = left.order - right.order

            return orderDifference !== 0
                ? orderDifference
                : left.css.localeCompare(right.css)
        })
        .map((rule) => rule.css)
