# Changelog

All notable changes to `capell-app/frontend-optimizer` will be documented in this file.

## Unreleased

- Making the styles of an edited page again is tried three times. When it still fails, the log names the page.
- An edit to a page, its layout or its theme makes its first-screen styles again by itself. Edits are gathered for ten minutes, so many of them cost one capture. **Renew after an edit** in the settings switches it off. Run the new settings migration.
- `capell:frontend-optimizer:generate-critical-css --force` captures pages again although their files are valid.
- A page on which critical CSS is switched off keeps all its stylesheets, also where styles are shared by a layout or a site.
- Styles come from the Vite development server while it runs.
- With one set of styles per layout, all pages of the layout use the same set. With one set per site, the set is used.
- The settings name each way of grouping pages in plain words, in English and German.
- A release of a large site takes less time: a capture no longer reads every page's profile when no job has failed.
- The check of critical CSS for a whole site reads the addresses of its pages together instead of page by page.
- The pages of every site on an installation keep their styles. Before, a site at a domain other than the one in `APP_URL` could lose all its stylesheets and scripts.
- Lists, clean-ups and links between tables find their rows through an index. Run the new migration.
- Critical CSS for a whole site, and the clean-up of old render profiles, keep working after an extension with its own pages is uninstalled.
- Critical CSS for a whole site no longer fails the second time its pages are looked up within a minute under Laravel's default cache setting (`cache.serializable_classes` set to `false`).
- A failed critical CSS capture no longer leaves secrets in its run message, log line or queued job. Addresses with any scheme (`ws://`, `wss://`) or none (`host/path`, `host:8443`, `//host/path`), `Cookie`, `Set-Cookie` and `Authorization` headers, and values under keys such as `access_token`, `client_secret`, `signature` and `cookie`, quoted or not, are replaced with `[redacted]`.
- The critical CSS generator worker is now tidier. When it ends without answering, the reason (Node's output, redacted) is logged once before the artifact is generated in a single run. A worker that idled out is collected when the queue worker next loops, so no defunct Node process stays behind. A worker is replaced after `capell-frontend-optimizer.playwright.worker_max_jobs` jobs (`CAPELL_FRONTEND_OPTIMIZER_WORKER_MAX_JOBS`, default `50`; `0` never recycles) to cap Node's memory growth. A worker that outlasts its time limit now says how long the limit was.
- Captures never request the paths listed in `capell-frontend-optimizer.playwright.blocked_request_paths` (`*` matches anything), for GETs with side effects such as starting a session or setting a cookie. The list starts empty; a package whose pages make such a request adds its path.
- Critical CSS generation keeps one generator process and browser between artifacts in the same PHP process, and reuses cacheable responses (hashed build assets, versioned runtime scripts) across those captures. A release warm previously started Node and Chromium for every artifact and refetched every script, and each runtime script was a PHP request on the host being warmed. Turn it off with `CAPELL_FRONTEND_OPTIMIZER_REUSE_WORKER=false`; a custom generator script is unchanged.
- Fixed captures sending relative subresources on the private origin without the public Host header, so the host rendered them for the wrong site (a 500 locally, a host-mismatch warning per request in production). They are now fetched with the public authority, like the document.
- Captures abort `POST` and other writes the page makes, so the generator no longer records itself as a visitor through the activity beacon.
- A batch of critical CSS promotions now invalidates the site-wide output cache once instead of once per artifact. After a deployment that generated 113 artifacts, every cached page was marked stale 113 times and the stale queue never drained. The invalidation is queued on the generation queue and waits while generation is still queued or running, for at most `capell-frontend-optimizer.critical_css_invalidation.max_wait_seconds` (900).
- The page editor no longer has a Critical CSS tab. Critical CSS is set on sites, layouts and page types only. Settings saved on a page in an earlier release (profile scope, canonical coverage page, always include, disable) are kept and still apply, but can no longer be changed in the admin.
- The scheduled status command no longer exits 1 while a release's new critical CSS artifacts are still being generated. An artifact that is missing or stale, never generated, has retries left and was created within the awaiting-first-render grace window is reported as `generation_pending` (a warning); older, exhausted, previously generated and invalid-output artifacts still fail.
- Corrected the security inventory to distinguish content hashes from token hashes and include the browser capture client.
- Fixed critical CSS generation for an origin served on a non-default port (a local App worktree): the private request now forwards the public host with its port, and subresources rewritten onto a default-port private origin no longer keep the public port.
- Added shared, content-addressed critical CSS artifacts with site-wide coverage and inherited site/layout/page scope overrides.
- Added deterministic canonical and unique coverage-page controls, mobile/desktop plus light/dark extraction, and safe first-visit blocking CSS fallback.
- Added package-owned Livewire navigation cleanup so obsolete critical styles do not survive head merges.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
- Deepened `FrontendOptimizerHealthCheck` with translated diagnostics for manifest storage, critical-CSS storage, Node/script/Playwright generator readiness, renderer binding, and queue-driver safety.
- Added a real public head-render safety test covering anonymous and signed-in non-admin visitors through the optimizer-bound frontend asset manifest renderer.
- Removed the unused `debug_query_support` setting from active settings, admin UI, translations, and docs.
- Clarified that marketplace screenshots only list committed `docs/assets/marketplace` assets while required runner captures remain pending in `docs/screenshots.json`.
- Wired successful critical-CSS generation to the frontend cache invalidation registry without importing HTML Cache internals.
- Moved render-profile manifest writes off the normal public render path so synchronous queue renders and already-queued profiles do not write local manifest files.
- Taught the optimizer renderer to use manifest-level critical CSS, package-name, and JavaScript loading-strategy hints for non-Foundation assets while preserving Foundation fallbacks.
- Added stale render-profile pruning through `PruneRenderProfilesAction` and `capell:frontend-optimizer:prune-profiles`, including dry-run and JSON output.
- Reconciled the improvement plan's listener, job, settings, health, and public head-output test gap against existing focused coverage.
- Added manifest-driven resource hints so preload, modulepreload, font preload metadata, and LCP image `fetchpriority` survive render-profile optimization.

## 2026-06-03

- Replaced the stub `FrontendOptimizerHealthCheck` (declared `critical` severity but asserting nothing) with real diagnostics: it now probes that the public asset-manifest renderer is bound to the optimizer, that the manifest and critical-CSS storage disk is writable, and that critical-CSS generation is not queued on the `sync` driver while automatic generation is enabled.
- Rewrote the marketplace summary, package description, and Composer description to lead with the benefit (faster first paint and improved Core Web Vitals via real-browser critical CSS) instead of internal "profile-based delivery" jargon.
- Added the before/after public head-output comparison image to the marketplace screenshots.
