# Frontend Optimizer

<!-- prettier-ignore-start -->

## What This Plugin Adds

Frontend Optimizer is an **Available**, **Schema-owning** Capell package in the **Capell Operations** product group. It ships as `capell-app/frontend-optimizer` and extends these surfaces: admin, console, frontend.

Frontend Optimizer generates above-the-fold CSS from real published Capell pages across mobile, desktop, light, and dark rendering. Site-wide coverage is the safe default, with inherited site, layout, and page overrides. Generation runs on the queue after the first public visit, never blocks the response, and keeps the full stylesheet blocking until a fresh artifact exists. Livewire navigation removes obsolete critical styles as pages change.

After install, admins get package-owned management surfaces and public users may see package-owned frontend output or routes.

Status details:

- Status: Available
- Tier: premium
- Bundle: operations
- Composer package: `capell-app/frontend-optimizer`
- Namespace: `Capell\FrontendOptimizer`
- Theme key: not applicable

## Why It Matters

**For developers:** The package gives developers package-owned service providers, Actions, Data objects, models, and Filament classes instead of pushing this behaviour into core or application code.

**For teams:** Faster first paint for public Capell pages: automatic above-the-fold critical CSS extracted from your real rendered pages, plus smart deferring of non-critical CSS and JavaScript.

## Screens And Workflow

Screenshot contract: `docs/screenshots.json`.

![Frontend Optimizer profile asset output](docs/screenshots/frontend-optimizer-profile-assets.png)

![Frontend Optimizer critical CSS output](docs/screenshots/frontend-optimizer-critical-css-output.png)

- Frontend Optimizer profile asset output (frontend, required).
- Frontend Optimizer critical CSS output (frontend, required).
- Frontend Optimizer settings (admin, optional).
- Frontend Optimizer render profile detail (admin, optional).
- Frontend Optimizer prune command output (admin, optional).

## Technical Shape

- Service providers: `Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider`.
- Config files: `packages/frontend-optimizer/config/capell-frontend-optimizer.php`.
- Migrations: `packages/frontend-optimizer/database/migrations/2026_05_10_190851_01_create_frontend_optimizer_tables.php`, `packages/frontend-optimizer/database/migrations/2026_07_10_000002_encrypt_frontend_optimizer_run_messages.php`.
- Settings migrations: `packages/frontend-optimizer/database/settings/2026_05_24_000001_add_frontend_optimizer_settings.php`.
- Settings classes: `FrontendOptimizerSettings`.
- Models: `FrontendOptimizationRun`, `FrontendRenderProfile`.
- Filament classes: `FrontendOptimizerPageTypeConfigurator`, `FrontendOptimizerSettingsSchema`.
- Listeners: `CaptureCriticalCssPageTypeOptOut`.
- Actions: `AuditCssDebtAction`, `BuildFrontendBundleReportAction`, `BuildOptimizedImageMarkupAction`, `GenerateCriticalCssAction`, `InvalidateGeneratedCriticalCssCacheAction`, `PersistRenderProfileAction`, `PrepareRenderProfileAction`, `PruneRenderProfilesAction`, `RenderProfileAssetsAction`, `ResolveOptimizationScopeAction`, `ResolveRenderProfileAction`, `StoreRenderProfileManifestAction`.
- Data objects: `FrontendAssetDefinitionData`, `FrontendResourceHintData`, `PruneRenderProfilesResultData`, `RenderProfileData`.
- Jobs: `GenerateCriticalCssJob`.
- Command signatures: `capell:frontend-optimizer:prune-profiles`.
- Console command classes: `PruneRenderProfilesCommand`.
- Manifest contributions: `configurator: Capell\FrontendOptimizer\Manifest\FrontendOptimizerConfiguratorContribution`, `console-command: Capell\FrontendOptimizer\Manifest\FrontendOptimizerConsoleCommandsContribution`, `health-check: Capell\FrontendOptimizer\Manifest\FrontendOptimizerHealthContribution`, `model: Capell\FrontendOptimizer\Manifest\FrontendOptimizerModelsContribution`, `scheduled-job: Capell\FrontendOptimizer\Manifest\FrontendOptimizerRetentionScheduleContribution`, `setting: Capell\FrontendOptimizer\Manifest\FrontendOptimizerSettingsContribution`.
- Health checks: `Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck`.
- Cache tags: `frontend-optimizer`.

## Data Model

- Required tables: `frontend_critical_css_artifacts`, `frontend_render_profiles`, `frontend_optimization_runs`.
- Models: `FrontendOptimizationRun`, `FrontendRenderProfile`.
- Migration files: `2026_05_10_190851_01_create_frontend_optimizer_tables.php`, `2026_07_10_000002_encrypt_frontend_optimizer_run_messages.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: Docs gap unless the package has an explicit pruning command, retention setting, or tested cascade path.

## Install Impact

- Admin navigation: adds package-owned Filament classes when registered.
- Permissions: none declared in `capell.json`.
- Public routes: none detected in package route files.
- Database changes: package migrations are declared.
- Settings: `Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings`.
- Queues or schedules: review package jobs or schedules before install.
- Cache tags: `frontend-optimizer`.
- Commands: `capell:frontend-optimizer:prune-profiles`.

## Common Pitfalls

- Run migrations before opening package resources or public routes.
- Configure package settings before testing production-like workflows.
- Keep public Blade and cached HTML free of authoring markers, model IDs, permissions, signed editor URLs, and lazy database queries.
- Run package commands from the host app; in this repository use `vendor/bin/pest` for package tests.
- Keep `composer.json`, `composer.local.json`, `capell.json`, docs, screenshots, and tests aligned when the package surface changes.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Background work does not run | Queue worker or scheduled command is not active | Check package jobs, commands, and host scheduler configuration | Start the queue or scheduler, then run the focused command or package test |
| Public output leaks unexpected state | Render data, cache variation, or authoring boundary has regressed | Check public Blade, cache tags, and public-output safety tests | Move data loading out of Blade and rerun the package public-output tests |

## Quick Start

1. Install the package: `composer require capell-app/frontend-optimizer`.
2. Run the required setup: `php artisan migrate`.
3. Open the related Capell admin surface and verify Frontend Optimizer appears.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Screenshot contract](docs/screenshots.json)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [Media Library](../media-library/README.md).
- Focused tests: `vendor/bin/pest packages/frontend-optimizer/tests --configuration=phpunit.xml`.

<!-- prettier-ignore-end -->
