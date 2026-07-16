# Frontend Optimizer

<!-- prettier-ignore-start -->

## What it does for you

Frontend Optimizer can generate and inline above-the-fold CSS so public pages render their first visible content more quickly. It generates this Critical CSS automatically when a render profile does not already have it; there is no day-to-day cache-clearing action in the admin.

## Configure global Critical CSS

Open the package's **Critical CSS** settings from the extension settings surface. The global settings let a technical site administrator:

- enable or disable Critical CSS and its automatic generation;
- choose whether coverage is shared site-wide, by layout, or by page URL;
- set the maximum inlined CSS size and the viewports used for extraction; and
- adjust the fold calculation and Playwright wait/timeout settings used while generation samples pages.

The default page-URL scope is the safest choice for sites whose pages have different visual structures. Treat the extraction controls as technical configuration and involve a developer before changing them.

## Fine-tune a site, layout, or page

The **Critical CSS** tab also appears when editing a site, layout, or page. Use its **Profile scope** setting to override the broader setting only where necessary. A page additionally offers these controls:

- **Use as canonical coverage page** to prefer that published page when sampling its layout and page type;
- **Always include this page** when it needs site-wide coverage despite sharing a render shape; and
- **Disable above-the-fold CSS** to always deliver the full blocking stylesheet for that page.

Leave the scope blank to inherit the next broader setting. The tab shows whether a scope is explicit or inherited.

## Good to know

- Generated artifacts are refreshed automatically as needed; there is no manual "clear optimised files" control.
- Turn Critical CSS off for a page only when you have verified that its generated output is unsuitable. The full stylesheet remains the fallback.
- This package optimizes delivery; it does not replace the normal cache controls available elsewhere in Capell.

---

For how to use Frontend Optimizer, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
