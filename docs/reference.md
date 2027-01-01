# Frontend Optimiser reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/frontend-optimizer`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Frontend Optimiser is an **Available** Capell package in the **Capell Operations** product group. It ships as `capell-app/frontend-optimizer` and extends these surfaces: admin, console, frontend.

- Status: Available
- Tier: free
- Bundle: operations
- Composer package: `capell-app/frontend-optimizer`
- Namespace: `Capell\FrontendOptimizer`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\FrontendOptimizer\Providers\MigrationMetadataServiceProvider`
- `Capell\FrontendOptimizer\Providers\FrontendOptimizerServiceProvider`

### Config files

- `packages/frontend-optimizer/config/capell-frontend-optimizer.php`

### Migrations

- `packages/frontend-optimizer/database/migrations/2026_05_10_190851_01_create_frontend_optimizer_tables.php`
- `packages/frontend-optimizer/database/migrations/2026_07_10_000002_encrypt_frontend_optimizer_run_messages.php`
- `packages/frontend-optimizer/database/migrations/2026_07_13_000001_create_frontend_critical_css_artifacts_table.php`
- `packages/frontend-optimizer/database/migrations/2026_07_22_000001_add_recovery_state_to_frontend_critical_css_artifacts.php`
- `packages/frontend-optimizer/database/migrations/2026_07_26_000001_add_recovery_generator_fingerprint_to_frontend_critical_css_artifacts.php`
- `packages/frontend-optimizer/database/migrations/2026_12_06_000001_shorten_prefixed_frontend_optimizer_index_names.php`
- `packages/frontend-optimizer/database/migrations/2026_12_30_000010_index_the_columns_frontend_optimizer_looks_up.php`

### Settings migrations

- `packages/frontend-optimizer/database/settings/2026_05_24_000001_add_frontend_optimizer_settings.php`
- `packages/frontend-optimizer/database/settings/2026_07_13_000001_use_site_critical_css_scope.php`
- `packages/frontend-optimizer/database/settings/2026_07_14_000001_use_page_url_generated_critical_css.php`
- `packages/frontend-optimizer/database/settings/2026_07_14_000002_add_tablet_critical_css_viewport.php`
- `packages/frontend-optimizer/database/settings/2026_12_30_000011_add_recapture_after_edits_setting.php`

### Settings classes

- `FrontendOptimizerSettings`

### Models

- `FrontendCriticalCssArtifact`
- `FrontendOptimizationRun`
- `FrontendRenderProfile`

### Filament classes

- `FrontendOptimizerPageTypeConfigurator`
- `FrontendOptimizerLayoutSchemaExtender`
- `FrontendOptimizerSiteSchemaExtender`
- `FrontendOptimizerSettingsSchema`
- `CriticalCssScopeFields`

### Extension contracts

- `CriticalCssGenerator`
- `OptimizingFrontendResourcePlanRenderer`
- `RouteRenderShapeProvider`

### Listeners

- `CaptureCriticalCssPageTypeOptOut`
- `ReapCriticalCssGeneratorWorker`
- `RecaptureCriticalCssAfterEdit`

### Actions

- `AuditCssDebtAction`
- `BuildFrontendBundleReportAction`
- `ClaimCriticalCssGenerationAction`
- `DeferCriticalCssGenerationAction`
- `DescribeCriticalCssScopeAction`
- `ForgetSupersededCriticalCssFailedJobsAction`
- `GenerateCriticalCssAction`
- `GenerateCriticalCssArtifactsAction`
- `InvalidateGeneratedCriticalCssCacheAction`
- `PauseCriticalCssGenerationAction`
- `PersistCriticalCssArtifactAction`
- `PersistRenderProfileAction`
- `PrepareRenderProfileAction`
- `PruneRenderProfilesAction`
- `PruneStaleRouteRenderProfilesAction`
- `RecaptureEditedCriticalCssAction`
- `ReclassifySupersededCriticalCssGenerationAction`
- `RecordCriticalCssGenerationFailureAction`
- `RenderProfileAssetsAction`
- `RenderRouteOptimizedAssetsAction`
- `RequestAwaitingFirstRenderUrlsAction`
- `RequeueCriticalCssArtifactsAction`
- `ResolveCriticalCssArtifactAction`
- `ResolveCriticalCssArtifactStateAction`
- `ResolveCriticalCssCoverageAction`
- `ResolveCriticalCssUrlStatusesAction`
- `ResolveFailedCriticalCssGenerationJobsAction`
- `ResolveOptimizationScopeAction`
- `ResolveRenderProfileAction`
- `ResumeCriticalCssGenerationAction`
- `StoreRenderProfileManifestAction`
- `WarnBlockingCriticalCssFallbackAction`

### Data objects

- `CriticalCssArtifactData`
- `CriticalCssArtifactStateData`
- `CriticalCssCoverageData`
- `CriticalCssUrlStatusData`
- `FailedCriticalCssGenerationJobData`
- `FrontendAssetDefinitionData`
- `FrontendResourceHintData`
- `GenerateCriticalCssArtifactsResultData`
- `PruneRenderProfilesResultData`
- `RenderProfileData`
- `RouteRenderShapeData`

### Jobs

- `GenerateCriticalCssJob`
- `InvalidateFrontendOutputAfterCriticalCssJob`
- `RecaptureEditedCriticalCssJob`

### Command signatures

- `capell:frontend-optimizer:generate-critical-css`
- `capell:frontend-optimizer:pause-generation`
- `capell:frontend-optimizer:prune-profiles`
- `capell:frontend-optimizer:resume-generation`
- `capell:frontend-optimizer:status`

### Scheduled commands

- `capell:frontend-optimizer:prune-profiles (daily; manifest declared)`
- `capell:frontend-optimizer:status --repair --probe-storage (everyThirtyMinutes; manifest declared)`

### Console command classes

- `GenerateCriticalCssArtifactsCommand`
- `PauseCriticalCssGenerationCommand`
- `PruneRenderProfilesCommand`
- `ResumeCriticalCssGenerationCommand`
- `StatusCriticalCssArtifactsCommand`

### Manifest contributions

- `configurator: Capell\FrontendOptimizer\Manifest\FrontendOptimizerConfiguratorContribution`
- `console-command: Capell\FrontendOptimizer\Manifest\FrontendOptimizerConsoleCommandsContribution`
- `health-check: Capell\FrontendOptimizer\Manifest\FrontendOptimizerHealthContribution`
- `migration: Capell\FrontendOptimizer\Manifest\FrontendOptimizerMigrationsContribution`
- `model: Capell\FrontendOptimizer\Manifest\FrontendOptimizerModelsContribution`
- `scheduled-job: Capell\FrontendOptimizer\Manifest\FrontendOptimizerRecoveryScheduleContribution`
- `scheduled-job: Capell\FrontendOptimizer\Manifest\FrontendOptimizerRetentionScheduleContribution`
- `schema-extender: Capell\FrontendOptimizer\Manifest\FrontendOptimizerSchemaExtendersContribution`
- `setting: Capell\FrontendOptimizer\Manifest\FrontendOptimizerSettingsContribution`

### Health checks

- `Capell\FrontendOptimizer\Health\FrontendOptimizerHealthCheck`

### Cache tags

- `frontend-optimizer`


## Data Model

- Required tables: `frontend_critical_css_artifacts`, `frontend_render_profiles`, `frontend_optimization_runs`.
- Models: `FrontendCriticalCssArtifact`, `FrontendOptimizationRun`, `FrontendRenderProfile`.
- Migration files: `2026_05_10_190851_01_create_frontend_optimizer_tables.php`, `2026_07_10_000002_encrypt_frontend_optimizer_run_messages.php`, `2026_07_13_000001_create_frontend_critical_css_artifacts_table.php`, `2026_07_22_000001_add_recovery_state_to_frontend_critical_css_artifacts.php`, `2026_07_26_000001_add_recovery_generator_fingerprint_to_frontend_critical_css_artifacts.php`, `2026_12_06_000001_shorten_prefixed_frontend_optimizer_index_names.php`, `2026_12_30_000010_index_the_columns_frontend_optimizer_looks_up.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: migrations declare cascade-on-delete relationships and null-on-delete relationships; retention is scheduled through `capell:frontend-optimizer:prune-profiles` (daily; declared in the manifest).

<!-- prettier-ignore-end -->
