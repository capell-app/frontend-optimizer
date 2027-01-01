# Frontend Optimiser

<!-- prettier-ignore-start -->

Visitors on any device see the top of each page drawn from a few styles already built into it. The full stylesheet, the file that sets how everything looks, downloads behind it. Without that, the browser holds the page back until the whole file has arrived.

The edit forms for a site and a layout each get a Critical CSS tab, for the first-screen styles. It sets how pages are grouped when styles are built. A page takes its layout's choice, then its site's. A page type can switch the styles off, and its pages go back to the ordinary stylesheet. Only developers and global administrators see these settings, and saving the form as anyone else keeps the stored values.

Building the styles needs Chromium, a browser engine, and Node, which runs JavaScript. Both must be on the server that runs your background jobs. The default queue must use the database, Redis, SQS or Beanstalkd, and Capell skips the work on any other. A developer installs Chromium once with a command the package provides. The first visit to a page gets the normal stylesheet while Chromium opens the page at three screen sizes, in light and dark, and saves the styles it finds. Later visits get those saved styles in the page itself.

## What it does for you

Frontend Optimiser can generate and inline above-the-fold CSS so public pages render their first visible content more quickly. It generates this Critical CSS automatically when a render profile does not already have it; there is no day-to-day cache-clearing action in the admin.

## Configure global Critical CSS

Open the package's **Critical CSS** settings from the extension settings surface. The global settings let a technical site administrator:

- enable or disable Critical CSS and its automatic generation;
- choose whether coverage is shared site-wide, by layout, or by page URL;
- set the maximum inlined CSS size and the viewports used for extraction; and
- adjust the fold calculation and Playwright wait/timeout settings used while generation samples pages.

The default page-URL scope is the safest choice for sites whose pages have different visual structures. Treat the extraction controls as technical configuration and involve a developer before changing them.

## Before enabling automatic generation

Apply the package's database and settings migrations, then confirm Diagnostics passes for the Frontend Optimiser renderer, writable local manifest/CSS storage, Node and generator readiness, and the queue connection. Automatic generation requires a `database`, `redis`, `sqs` or `beanstalkd` queue driver and a running worker. The worker must also have the configured Node binary, the package's Playwright dependency, and a Chromium browser available; otherwise jobs fail and pages remain on their normal stylesheet output.

Generation only opens enabled, registered site domains. Production blocks private or reserved network targets by default. If a deployment uses an internal origin, configure the documented private-target controls deliberately and keep them limited to that trusted environment.

## Fine-tune a site, layout, or page type

The **Critical CSS** tab also appears when editing a site or a layout. Use its **Profile scope** setting to override the broader setting only where necessary. A page type's settings can turn above-the-fold CSS off for every page of that type. Pages have no Critical CSS settings of their own; settings saved on a page in an earlier release still apply.

Leave the scope blank to inherit the next broader setting. The tab shows whether a scope is explicit or inherited.

## Generation, fallback, and recovery

The first public request for a new render profile stores its coverage and queues generation; it does not wait for Playwright. Until a valid artifact exists, or whenever Critical CSS is disabled, missing, oversized, or failed, the page keeps the full eligible stylesheet as blocking CSS. A generator failure is recorded against the profile and a later public visit can queue another attempt.

For a controlled deployment or recovery, a developer can run `capell:frontend-optimizer:generate-critical-css` for selected artifact IDs or hashes, or use `--all`. Add `--verify` to check existing artifacts without generating them; the command exits unsuccessfully when an artifact is missing, invalid, has no render profile, or exceeds the inline-size limit. Successful generation invalidates dependent frontend cache entries so a cached fallback response can be rebuilt with the generated CSS.

Keep the scheduler running. The daily `capell:frontend-optimizer:prune-profiles` task removes render profiles not updated for 30 days, their manifests, and orphaned generated CSS. Use its `--dry-run`, `--days`, and `--limit` options before a manual retention run when you need to inspect the impact.

## Good to know

- Generated artifacts are refreshed automatically as needed; there is no manual "clear optimised files" control.
- A different page, layout, site or theme, or a change to the asset graph, coverage or extraction settings, creates a new artifact identity. Editing the same page, layout or theme keeps the identity and captures it again ten minutes later. Run `capell:frontend-optimizer:generate-critical-css --all --force` to renew everything at once. The old artifact is retained until pruning rather than being overwritten in place.
- Turn Critical CSS off for a page type only when you have verified that its generated output is unsuitable. The full stylesheet remains the fallback.
- This package optimises delivery; it does not replace the normal cache controls available elsewhere in Capell.

---

For how to use Frontend Optimiser, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
