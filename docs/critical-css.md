# Critical CSS

Frontend Optimiser generates above-the-fold CSS from the public page URL. It does not use a separate PHP critical-CSS package. The default generator is `PlaywrightCriticalCssGenerator`, which runs `resources/js/generate-critical-css.mjs` with the package-local `playwright` dependency and opens the page in Chromium.

Install the package in a host Capell app with Composer:

```bash
composer require capell-app/frontend-optimizer
```

Then install Playwright and Chromium on the server that runs the background jobs, as the user that runs the queue worker. Use the application's own folder: anything added inside `vendor/` goes with the next `composer update`.

```bash
npm install "playwright@$(node -p "require('./vendor/capell-app/frontend-optimizer/package.json').dependencies.playwright")"
npx playwright install chromium
```

Run both again when an update of this package asks for another Playwright version. Without them visitors keep the ordinary stylesheet and every capture fails.

For local package development, use the host app's Composer repository configuration to resolve the package, then require the same package name.

## Generation Flow

1. `PrepareRenderProfileAction` receives the resolved asset sets, inherited optimisation scope, and deterministic public coverage URLs.
2. The package persists the asset render profile separately from a shared `FrontendCriticalCssArtifact`. Profiles with different JavaScript but the same CSS coverage reuse the artifact.
3. On the first public miss, `GenerateCriticalCssJob` is queued when automatic generation is enabled. The response continues with a blocking full stylesheet.
4. `GenerateCriticalCssAction` calls `CriticalCssGenerator`; the default binding is `PlaywrightCriticalCssGenerator`.
5. The generator writes a JSON payload containing validated target URLs, eligible stylesheet paths, configured viewports, light/dark schemes, fold settings, wait strategy, timeout, and max inline CSS size.
6. The Playwright script opens every coverage URL in Chromium for each viewport and color scheme and unions the matching rules. Theme custom properties retain their original selectors, so `.dark` values cannot replace light `:root` values.
7. CSS rules are kept when their selectors match visible elements intersecting the configured fold. Matching `@media` and `@supports` rules are preserved around their matching nested rules. `@font-face` and keyframes are included.
8. The generated CSS is stored on the local disk under `capell/frontend-optimizer/critical-css/{artifact-hash}.css`.
9. Later renders inline that file as `<style data-critical-css>` before profile asset tags.

This URL-based flow is deliberate. It lets the generator see the final Blade output, Layout Builder content, theme markup, package render hooks, responsive CSS, and browser layout instead of guessing from source templates.

Release pipelines can generate the same queued artifacts synchronously, without
depending on a queue worker:

```bash
php artisan capell:frontend-optimizer:generate-critical-css --all
php artisan capell:frontend-optimizer:generate-critical-css --all --verify
php artisan capell:frontend-optimizer:generate-critical-css --artifact=<id-or-hash>
php artisan capell:frontend-optimizer:generate-critical-css --all --force
```

Generation skips valid existing files. Use `--force` to capture the pages again
at once, for example after a change to a shared widget. `--verify` never generates: it fails when
an artifact is missing, is not generated, has no render profile, or exceeds the
configured inline byte limit. This makes it suitable as a release gate while the
normal queued path remains available for runtime content changes.

Deployments can pause queued generation before draining existing captures and
running a synchronous canary:

```bash
php artisan capell:frontend-optimizer:pause-generation --seconds=900 --token=<deploy-token>
# Drain existing captures, then run the synchronous canary.
php artisan capell:frontend-optimizer:resume-generation --token=<deploy-token>
```

Both options are required when pausing: `--seconds` must be an integer from 1
to 86400 and `--token` must be non-empty. The owner token is stored with that TTL
in Laravel's configured default cache store. Deploy commands and queue workers
must share the cache store and prefix across releases. The same token can renew
its pause; a different owner cannot replace it. Resume requires `--token` and
only removes a matching pause; an expired, absent or differently owned pause is
a successful no-op. Always resume in the deployment's cleanup path; expiry
recovers automatically if that cleanup never runs.

While paused, public traffic and repair commands cannot claim new queued work.
Existing compatible jobs retain their claim and dispatch a fresh job on the same
connection and queue with a 15-second delay. Pausing consumes neither queue
failure attempts nor artifact generation attempts; earlier capture failures
still count. Claims are refreshed while waiting, and the existing release fences
and artifact locks still apply. Work for a superseded release or an already
deliverable artifact is discarded normally. New claims resume on subsequent
traffic or repair after the pause ends, and deferred jobs run on their next
scheduled delivery.

The pause does not cancel captures that have already started, so acquire it
before draining active work. It gates the queue path only: direct
`GenerateCriticalCssAction` calls, including the host App's
`capell:marketing-performance:warm --require-fresh-generation` canary, still
generate while the pause is active.

Runtime identity checks reuse successful Node-version and Playwright-browser-path
probes for one hour. Starting Node for every profile and artifact lookup adds
build-tool work to public requests, even when the CSS already exists. The probe
cache is scoped by host, package path, executable contents, browser manifest and
path-related environment. Generator content and browser availability are still
checked on every lookup, and the resulting artifact fingerprint is unchanged.
Unavailable cache storage falls back to direct probes; failed probes are not
retained. This cache contains tool identity only, never rendered HTML or visitor
state.

## Fold And Viewports

The configured viewports come from `FrontendOptimizerSettings::viewports`, falling back to `capell-frontend-optimizer.playwright.viewports`. The current defaults are:

```php
[
    ['width' => 390, 'height' => 844],
    ['width' => 768, 'height' => 1024],
    ['width' => 1440, 'height' => 900],
]
```

For each viewport in both light and dark mode, the script treats an element as above the fold when its visible rectangle intersects:

```text
effectiveFoldHeight = viewportHeight * fold_multiplier + extra_fold_pixels
```

Use `fold_multiplier` to include more or less than one screenful. Use `extra_fold_pixels` for a fixed buffer below the viewport.

## Eligible Stylesheets

Only CSS assets are considered. A stylesheet is eligible when the asset signature marks it as `critical_eligible`, or when its slot/loading strategy indicates it can affect initial rendering:

- `base`, `head`, or `above_fold` slots unless the loading strategy is lazy, idle, or interaction.
- `critical`, `blocking`, or `preload` loading strategies.

Every scope, site-wide included, takes its rules only from the eligible stylesheet paths in the artifact's signature.

## Scope And Coverage

The default scope is the current page URL. Overrides inherit in this order: layout, site, global settings. A page scope saved in an earlier release, when pages had their own Critical CSS settings, still comes first. The admin editor shows whether a value is explicit or inherited. Site-wide coverage is available explicitly and cached briefly so public requests do not repeatedly hydrate the full site catalogue.

For a site artifact, Capell chooses one enabled public URL for each distinct page-type/layout render shape. Selection is deterministic by ID. A page marked in an earlier release as the preferred canonical coverage page, as unique so it is always included, or as disabled so it stays on blocking CSS keeps that marking; pages can no longer be marked in the admin. A page type can still be switched off. Draft, redirect, gated, preview, query-string, and personalized responses are not accepted as generation targets; redirects and unsuccessful responses fail safely and retain blocking CSS.

## Fallbacks And Failures

Public rendering must not block on generation. Until CSS exists, `RenderProfileAssetRenderer` renders normal stylesheet output for the profile. If generation fails, `GenerateCriticalCssAction` records the failed run and leaves rendering on the fallback path.

Failed-generation records are retained until a replacement is demonstrably safe to forget. Creating a newer artifact
row, sharing one URL, or queueing another attempt is not enough: cleanup requires the current render selection to point
to the replacement, the generated file and manifest to pass the deliverability validator, a completion timestamp later
than the failed run, and coverage that fully contains every URL from the failed artifact. This prevents a pending,
partial, or unselected replacement from hiding a real failed job from release health checks. The application-level
reconciliation command can remove only records that satisfy the same evidence requirements.

Successful generation reconciles these failures after validating the new artifact
and invalidating its HTML cache. Public rendering only prepares and reuses the
current artifact; it must not run this maintenance scan over every profile and
public URL. Existing historical failures remain visible until successful
generation or explicit reconciliation establishes that they can be removed.

Generated critical CSS is also retained when the deferred full stylesheet itself fails to load. Critical-eligible links carry Core's stylesheet-recovery metadata, and Core's stylesheet-recovery runtime runs before the stylesheet. Core inlines the runtime as a script authorised by a content hash (`StylesheetRecoveryRenderer::cspHashSource()`), never a per-response nonce, so cached and exported HTML stays valid under any later response's Content Security Policy; add that `'sha256-…'` source to `script-src`. When inlining is off (`capell-frontend.stylesheet_recovery.inline`) or the runtime file is unavailable, the page loads `/vendor/capell-frontend/stylesheet-recovery.js` as an external script instead. The runtime:

- keeps the generated critical CSS in place;
- loads the host's stable fallback stylesheet;
- marks the document `data-frontend-styles="fallback"` so the shell can remain explicitly degraded;
- retries the intended hashed URL with bounded delays; and
- replaces the fallback with the intended full stylesheet as soon as that URL succeeds.

The default stable fallback is Core's unbranded base stylesheet. Branded applications should point `capell-frontend.stylesheet_recovery.fallback_url` at an atomically published full bundle. A fallback cannot repair a permanently deleted hash by itself, so the web server must retain content-hashed Vite assets across the complete HTML cache and rollback window. See Core's Frontend server configuration for the host contract.

## Route render shapes

Non-CMS public layouts can opt into the same generated critical-CSS pipeline by binding `RouteRenderShapeProvider` and rendering their stylesheet with `<x-frontend-optimizer::optimized-assets bundle="resources/css/app.css" />`. The package binds an empty provider by default and keeps `route_critical_css` disabled by default, so existing CMS-only installations do not change.

Each `RouteRenderShapeData` supplies a stable `route:*` key, Laravel route name, absolute representative URLs, Vite CSS entry, and optional scalar variant metadata. Variant metadata is part of the profile signature and is the place for application-owned inputs such as theme timestamps. The route profile signature also includes the request host, built bundle digest, and the existing critical-CSS settings signature (including the inline byte budget).

Matching uses Laravel's current route name, not the request URL, so query strings do not create separate profiles. If no deliverable artifact exists, no shape matches, the request is authenticated, the feature is disabled, Vite is hot, or profile preparation fails, the component returns the exact blocking Vite markup from `@vite([$bundle])`, preserving hot-client, CSP, integrity, preload, and custom-attribute behaviour. Route coverage is limited to active domains and paths owned by the current site. When bundle, budget, or variant inputs change, stale route profiles and orphaned artifacts are retired by stable route-and-host identity without crossing host boundaries. Artifact promotion continues through `InvalidateGeneratedCriticalCssCacheAction`, including the existing full-page output-cache invalidation.

### After an edit

An edit to a page, its translation, its layout or its theme leaves one
`RecaptureEditedCriticalCssJob` on the queue with a delay of ten minutes. Further
edits to the same record in that time add no job. The job queues a new capture for
the artifacts in use that show the record and were captured before the edit. The
file keeps its identity, and the old styles stay in use until the new ones are ready.
Editing a layout or theme captures every page artifact that uses it. A change to a
shared widget, menu or media item does not start a capture. Switch this off with
`frontend_optimizer.recapture_after_edits`.

Automatic generation requires a queue connection whose driver is `database`, `redis`, `sqs` or `beanstalkd`. Other drivers, including `sync`, `deferred`, `background` and `failover`, leave missing artifacts on blocking stylesheet output without claiming or dispatching generation. Deferred execution and failover to a deferred connection can still occupy the web process after the response.

`GenerateCriticalCssAction` accepts direct execution only in console commands and queue workers. A web invocation throws before acquiring a generation lock or changing artifact state. Public rendering uses the preparation path to enqueue eligible work and serves the blocking stylesheet fallback until a validated artifact exists.

Generated CSS is only inlined when all of these are true:

- critical CSS is enabled in `FrontendOptimizerSettings`
- the page type has not opted out
- the stored CSS file exists
- the file is within `max_inline_css_bytes`

If any check fails, the renderer keeps normal asset tags and omits `data-critical-css`.

When generated critical CSS is inlined, the renderer also prepends a tiny stability reset for browser-default body margin. This prevents the deferred full stylesheet from moving the whole page after first paint if the generated critical CSS does not include the reset rule.

## HTML Cache Invalidation

Critical CSS generation updates the render profile after the public page has already rendered at least once. If HTML Cache stores that first response, the cached page must be invalidated so it can pick up the generated inline CSS.

Frontend Optimiser registers both artifacts and render profiles as frontend cache invalidation dependencies and calls the package-neutral `CacheInvalidationRegistry` after successful generation. The package does not import `capell-app/html-cache` internals.

Artifacts are shared by every page of a shape, so a promotion also invalidates the site-wide output cache through the package-neutral `FrontendOutputCacheInvalidator`. That invalidation is queued once per batch, not once per artifact: after a deployment generates many artifacts in a row, `InvalidateFrontendOutputAfterCriticalCssJob` waits on the generation queue while any artifact is still queued or running, checking every `capell-frontend-optimizer.critical_css_invalidation.poll_seconds` (60), and then invalidates once. A promotion while it waits adds nothing. During a very long batch, or behind an artifact stuck in the queue, it stops waiting after `capell-frontend-optimizer.critical_css_invalidation.max_wait_seconds` (900) and invalidates then, so a long batch invalidates at most once per wait. Without a real queue (the `sync` driver) it invalidates straight away.

## Livewire Navigation

Generated styles carry an artifact hash in `data-critical-css`, and each response emits the active marker. A package-owned module runs after `livewire:navigated`, keeps the newest marker, and removes obsolete critical style and marker nodes left by Livewire's head merge. Navigating to a page without a generated artifact therefore removes the previous page's critical CSS and uses its blocking stylesheet fallback.

## Page Type Opt-Out

Some page types are not worth optimising. The package adds a page type setting:

```text
meta.frontend_optimizer.disable_critical_css
```

When this value is `true`, pages using that page type do not queue generation and do not inline generated critical CSS. The normal profile asset output still renders.

The opt-out flag is captured when the frontend context is resolved. If the page model already has its `blueprint` relation hydrated, the listener reuses that relation; otherwise it loads the relation once and stores the boolean under `frontend_optimizer.disable_critical_css` in the frontend context for later render-profile checks.

## Settings

The extension settings page is backed by `FrontendOptimizerSettings` and `FrontendOptimizerSettingsSchema`.

| Setting                                       | Purpose                                                              |
| --------------------------------------------- | -------------------------------------------------------------------- |
| `frontend_optimizer.enable_critical_css`      | Enables inline generated CSS.                                        |
| `frontend_optimizer.automatic_generation`     | Queues generation when a profile is missing CSS.                     |
| `frontend_optimizer.recapture_after_edits`    | Captures again ten minutes after an edit.                            |
| `frontend_optimizer.profile_scope`            | Default optimisation scope.                                          |
| `frontend_optimizer.viewports`                | Viewport width/height pairs for extraction.                          |
| `frontend_optimizer.fold_multiplier`          | Multiplies viewport height for fold detection.                       |
| `frontend_optimizer.extra_fold_pixels`        | Adds a fixed buffer below the fold.                                  |
| `frontend_optimizer.playwright_wait_strategy` | Browser wait strategy: `load`, `domcontentloaded`, or `networkidle`. |
| `frontend_optimizer.playwright_timeout`       | Process timeout in seconds.                                          |
| `frontend_optimizer.max_inline_css_bytes`     | Maximum generated CSS size allowed for inline output.                |

The Node binary still comes from config and can be overridden with `CAPELL_FRONTEND_OPTIMIZER_NODE`. Private-network targets remain blocked in production; local environments enable registered private targets by default, and can override that with `CAPELL_FRONTEND_OPTIMIZER_ALLOW_PRIVATE_TARGETS`.

`capell-frontend-optimizer.playwright.capture_concurrency` controls the maximum number of targets captured at once within each generation process. Set `CAPELL_FRONTEND_OPTIMIZER_CAPTURE_CONCURRENCY=1` for serial captures; the default remains `4`. The value must be an integer of at least `1`, and each process is also bounded by its target count. This setting does not limit the number of queue workers. Lower concurrency may require a larger generation timeout for broad coverage.

One PHP process keeps one generator process between artifacts, so a release warm or a queue worker that generates several artifacts in a row starts Node and Chromium once. Generation still runs one artifact at a time under the host-wide generator lock; between artifacts the process holds an idle browser. It exits when the PHP process ends or after `capell-frontend-optimizer.playwright.worker_idle_seconds` (`CAPELL_FRONTEND_OPTIMIZER_WORKER_IDLE_SECONDS`, default `60`) without work, and a fresh browser starts after any failed capture. Responses a browser would keep (a `200` GET with a positive `max-age`, no `no-store`, `no-cache` or `private`, no `Vary` other than `Accept-Encoding`, and no cookie) are reused by later captures in the same process; documents are always fetched. A worker is replaced after `capell-frontend-optimizer.playwright.worker_max_jobs` artifacts (`CAPELL_FRONTEND_OPTIMIZER_WORKER_MAX_JOBS`, default `50`, `0` to never replace it), so Node's memory growth stays bounded, and one that idled out is collected when the queue worker next loops. When a worker ends without answering, the reason is logged once and that artifact is generated in a single run. Set `CAPELL_FRONTEND_OPTIMIZER_REUSE_WORKER=false` to start a new process for every artifact. A custom `capell-frontend-optimizer.playwright.script` always runs once per artifact.

Captures only read the page: a `POST` or any other write the page makes, such as an activity beacon, is aborted. A GET can have side effects too, such as a script that starts a visitor's session and so sets a cookie. `capell-frontend-optimizer.playwright.blocked_request_paths` lists URL path patterns (`*` matches anything, everything else is literal) that a capture never requests; it starts empty, and a package whose pages make such a request adds its path to the list (Shop Storefront adds `*/shop/session`).

`capell-frontend-optimizer.playwright.navigation_timeout` (default `60` seconds) bounds one page navigation, above Playwright's 30-second default so a contended host does not fail a capture. A navigation that times out is retried, up to three attempts with 2- and 4-second pauses, as are `429` and `5xx` responses. The process timeout always leaves room for one navigation to use every attempt.

When a staging origin is protected by Site Lockdown's HTTP Basic mode, enable the opt-in credentials only for the staging warm command:

```dotenv
CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH_ENABLED=true
CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH_USERNAME=capell
CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH_PASSWORD=...
```

The generator sends `Authorization: Basic …` to the configured loopback request origin while preserving the canonical `Host`, `X-Forwarded-Host`, and `X-Forwarded-Proto` headers. The credential is passed to the short-lived Node process through its environment and is not written to the JSON payload or failure messages. Leave the flag and credentials unset in production.
