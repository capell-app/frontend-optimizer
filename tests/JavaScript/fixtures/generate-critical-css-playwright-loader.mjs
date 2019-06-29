export async function resolve(specifier, context, nextResolve) {
    if (specifier === 'playwright') {
        return {
            shortCircuit: true,
            url: new URL(
                './generate-critical-css-playwright-stub.mjs',
                import.meta.url,
            ).href,
        }
    }

    return nextResolve(specifier, context)
}
