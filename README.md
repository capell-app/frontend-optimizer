# Frontend Optimiser

<!-- prettier-ignore-start -->

Visitors on any device see the top of each page drawn from a few styles already built into it. The full stylesheet, the file that sets how everything looks, downloads behind it. Without that, the browser holds the page back until the whole file has arrived.

The edit forms for a site and a layout each get a Critical CSS tab, for the first-screen styles. It sets how pages are grouped when styles are built. A page takes its layout's choice, then its site's. A page type can switch the styles off, and its pages go back to the ordinary stylesheet. Only developers and global administrators see these settings, and saving the form as anyone else keeps the stored values.

Building the styles needs Chromium, a browser engine, and Node, which runs JavaScript. Both must be on the server that runs your background jobs. The default queue must use the database, Redis, SQS or Beanstalkd, and Capell skips the work on any other. A developer installs Chromium once with a command the package provides. The first visit to a page gets the normal stylesheet while Chromium opens the page at three screen sizes, in light and dark, and saves the styles it finds. Later visits get those saved styles in the page itself.

- **Price and availability:** Check current availability and price on the [Capell Marketplace listing](https://capell.app/marketplace/extensions/frontend-optimizer).
- **Licence:** Check the licence terms on the [Capell Marketplace listing](https://capell.app/marketplace/extensions/frontend-optimizer).
- **Requires:** `PHP ^8.4`, `capell-app/admin ^1.0.89`, `capell-app/core ^1.0.92`, `capell-app/frontend ^1.0.79`, `lorisleiva/laravel-actions ^2.8`, `spatie/laravel-data ^4.5`, `spatie/laravel-package-tools ^1.14.1`, `symfony/process ^7.2|^8.0`.
- **Install:** `composer require capell-app/frontend-optimizer`.

## Quick Start

1. Install the package: `composer require capell-app/frontend-optimizer`.
2. Open a host admin workflow that uses the package extension and verify Frontend Optimiser is available.

## For Developers

Actions separate scope resolution, profile persistence, asset rendering, critical CSS generation, and retention, while the full stylesheet remains blocking until a fresh artifact exists.

## Configure

- **Configuration files:** `config/capell-frontend-optimizer.php`.
- **Admin settings:** `Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings`.
- **Commands:** `php artisan capell:frontend-optimizer:generate-critical-css`, `php artisan capell:frontend-optimizer:pause-generation`, `php artisan capell:frontend-optimizer:prune-profiles`, `php artisan capell:frontend-optimizer:resume-generation`, `php artisan capell:frontend-optimizer:status`.

## Limits And Pitfalls

- Install the required Capell packages at the versions in `composer.json`: `capell-app/admin ^1.0.89`, `capell-app/core ^1.0.92`, `capell-app/frontend ^1.0.79`.
- Run migrations before opening package resources or public routes.
- Keep the host Laravel scheduler running so package-registered schedules can execute: `capell:frontend-optimizer:prune-profiles (daily; manifest declared)`, `capell:frontend-optimizer:status --repair --probe-storage (everyThirtyMinutes; manifest declared)`.
- Keep public Blade and cached HTML free of authoring markers, model IDs, permissions, signed editor URLs, and lazy database queries.
- Custom write integrations must preserve invalidation for `frontend-optimizer` cache tags.

## Screens And Workflow

![Frontend Optimiser Critical CSS site settings](docs/screenshots/frontend-optimizer-critical-css-page-settings.png)

![Frontend Optimiser profile asset output](docs/screenshots/frontend-optimizer-profile-assets.png)

- Frontend Optimiser Critical CSS site settings (admin).
- Frontend Optimiser profile asset output (frontend).
- Illustrative Frontend Optimiser critical CSS output preview (frontend).
- Frontend Optimiser settings (admin).

## Install Impact

- Required packages: `capell-app/admin`, `capell-app/core`, `capell-app/frontend`.
- Admin navigation: no admin page or resource contribution is declared.
- Admin/editor extensions: `configurator: FrontendOptimizerConfiguratorContribution`, `schema-extender: FrontendOptimizerSchemaExtendersContribution`.
- Permissions: no package permission declarations or Shield gates detected; host access rules still apply.
- Public routes: none declared.
- Database changes: package migrations are declared.
- Config: `config/capell-frontend-optimizer.php`.
- Settings: `Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings`.
- Queues or schedules: scheduled commands `capell:frontend-optimizer:prune-profiles (daily; manifest declared)`, `capell:frontend-optimizer:status --repair --probe-storage (everyThirtyMinutes; manifest declared)`; queue jobs `GenerateCriticalCssJob`, `InvalidateFrontendOutputAfterCriticalCssJob`.
- Cache tags: `frontend-optimizer`.
- Commands: `capell:frontend-optimizer:generate-critical-css`, `capell:frontend-optimizer:pause-generation`, `capell:frontend-optimizer:prune-profiles`, `capell:frontend-optimizer:resume-generation`, `capell:frontend-optimizer:status`.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package health check reports a problem | Package configuration or runtime dependencies are not ready | Run `php artisan capell:frontend-optimizer:status` | Follow the reported checks, then rerun the doctor command |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Background work does not run | Queue worker or declared schedule is not active | Check the jobs and scheduled commands listed in `Technical Shape` | Start the queue worker or host scheduler, then run the focused command or package test |
| Public output leaks unexpected state | Render data, cache variation, or authoring boundary has regressed | Check public Blade, cache tags, and public-output safety tests | Move data loading out of Blade and rerun the package public-output tests |

## Upgrading

No manual steps between minor versions.

Read [CHANGELOG.md](CHANGELOG.md) before upgrading.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/capell-frontend-optimizer.php`](config/capell-frontend-optimizer.php).
- [Troubleshooting](#troubleshooting)
- [Developer reference](docs/reference.md)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [Media Library](../media-library/README.md).

<!-- prettier-ignore-end -->
