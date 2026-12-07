export const cleanCriticalCssProfiles = (root = document) => {
    const profileMarkers = Array.from(
        root.querySelectorAll('meta[name="critical-css-profile"]'),
    )
    const activeMarker = profileMarkers[profileMarkers.length - 1]
    const activeProfile = activeMarker?.getAttribute('content') ?? ''

    root.querySelectorAll('style[data-critical-css]').forEach((style) => {
        if (style.getAttribute('data-critical-css') !== activeProfile) {
            style.remove()
        }
    })

    profileMarkers.slice(0, -1).forEach((marker) => marker.remove())
}

const scheduleCleanup = () => window.queueMicrotask(cleanCriticalCssProfiles)

if (typeof document !== 'undefined' && document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', scheduleCleanup, {
        once: true,
    })
} else if (typeof document !== 'undefined') {
    scheduleCleanup()
}

if (typeof document !== 'undefined') {
    document.addEventListener('livewire:navigated', scheduleCleanup)
}
