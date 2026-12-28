<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\FrontendResourcePlacement;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Actions\ResolveFrontendResourcePlanAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\PublicResourceSourceData;
use Capell\Frontend\Data\FrontendContext;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\AssetKind;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

it('serves the blocking stylesheet fallback in web requests and queues only durable generation', function (bool $signedIn, string $driver, bool $queued): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'critical-css-web');
    config()->set('queue.connections.critical-css-web', [
        'driver' => $driver,
        'connections' => ['database', 'deferred'],
    ]);
    $generator = Mockery::mock(CriticalCssGenerator::class);
    $generator->shouldNotReceive('generate');

    app()->instance(CriticalCssGenerator::class, $generator);

    $resourcePlan = frontendOptimizerPublicHeadResourcePlan();
    frontendOptimizerSetPublicHeadContext($resourcePlan);

    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $consoleState = new ReflectionProperty(app(), 'isRunningInConsole');
    $wasRunningInConsole = $consoleState->getValue(app());
    $consoleState->setValue(app(), false);

    try {
        $html = Blade::render(
            '<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />',
            ['resourcePlan' => $resourcePlan],
        );
    } finally {
        $consoleState->setValue(app(), $wasRunningInConsole);
    }

    $profile = FrontendRenderProfile::query()->sole();
    expect($html)->toContain('rel="stylesheet"')->toContain('theme.css')
        ->not->toContain('data-critical-css')
        ->not->toContain($profile->hash)
        ->not->toContain('frontend_render_profiles')
        ->not->toContain('capell-app/theme-foundation')
        ->not->toContain('data-field-path')
        ->not->toContain('data-model-id')
        ->not->toContain('editor')
        ->not->toContain('authoring')
        ->not->toContain('signed')
        ->and($profile->status)->toBe($queued ? OptimizationStatus::Queued->value : OptimizationStatus::Pending->value)
        ->and($profile->criticalCssArtifact?->generation_attempts)->toBe($queued ? 1 : 0)
        ->and($profile->runs()->count())->toBe(0);

    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, $queued ? 1 : 0);
})->with(['anonymous' => false, 'non-admin' => true])->with([
    'durable' => ['database', true],
    'sync' => ['sync', false],
    'deferred' => ['deferred', false],
    'failover to deferred' => ['failover', false],
]);

it('keeps resource graph public head output safe for anonymous and non-admin visitors', function (bool $signedIn): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $resourcePlan = frontendOptimizerPublicHeadResourcePlan();
    frontendOptimizerSetPublicHeadContext($resourcePlan);

    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    Blade::render(
        '<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />',
        ['resourcePlan' => $resourcePlan],
    );

    $profile = FrontendRenderProfile::query()->sole();
    $artifact = $profile->criticalCssArtifact()->firstOrFail();
    $artifact->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/public-head.css',
        'generated_at' => now(),
        'status' => OptimizationStatus::Generated->value,
    ])->save();
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/public-head.css',
        'generated_at' => now(),
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    $criticalCssPath = 'capell/frontend-optimizer/critical-css/public-head.css';
    $criticalCss = '.hero { display: grid; }' . str_repeat('/* validated capture */', 16);
    $signatureAssets = $artifact->signature['assets'] ?? [];
    $expectedStylesheetPaths = collect(is_array($signatureAssets) ? $signatureAssets : [])
        ->filter(static fn (mixed $asset): bool => is_array($asset) && ($asset['kind'] ?? null) === AssetKind::Css->value)
        ->map(static fn (array $asset): string => is_string($asset['path'] ?? null) ? $asset['path'] : '')
        ->filter(static fn (string $path): bool => $path !== '')
        ->values()
        ->all();

    Storage::disk('local')->put($criticalCssPath, $criticalCss);
    Storage::disk('local')->put($criticalCssPath . '.json', json_encode([
        'expected_stylesheet_paths' => $expectedStylesheetPaths,
        'activated_stylesheet_paths' => $expectedStylesheetPaths,
        'readable_stylesheet_paths' => $expectedStylesheetPaths,
        'stylesheet_rule_count' => 1,
        'output_bytes' => strlen($criticalCss),
        'output_sha256' => hash('sha256', $criticalCss),
    ], JSON_THROW_ON_ERROR));

    $html = Blade::render(
        '<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />',
        ['resourcePlan' => $resourcePlan],
    );

    expect($html)
        ->toContain('data-critical-css')
        ->toContain('/vendor/capell-frontend-optimizer/critical-css-navigation.js')
        ->toContain('theme.css')
        ->not->toContain($profile->hash)
        ->not->toContain('frontend_render_profiles')
        ->not->toContain('profile_hash')
        ->not->toContain('render_profile_id')
        ->not->toContain('data-model-id')
        ->not->toContain('data-field-path')
        ->not->toContain('data-selector')
        ->not->toContain('public-layout')
        ->not->toContain('frontend_optimizer')
        ->not->toContain('capell-app/theme-foundation')
        ->not->toContain('/admin')
        ->not->toContain('signed')
        ->not->toContain('editor')
        ->not->toContain('authoring')
        ->not->toContain('wire:snapshot')
        ->not->toContain('documentable_id')
        ->not->toContain('model_id')
        ->not->toContain('field_path')
        ->not->toContain('selector');
})->with([
    'anonymous visitor' => [false],
    'signed in non-admin visitor' => [true],
]);

function frontendOptimizerPublicHeadResourcePlan(): FrontendResourcePlanData
{
    return ResolveFrontendResourcePlanAction::run([
        new FrontendResourceContributionData(FrontendResourceData::style(
            handle: 'capell-app/theme-foundation:style',
            package: 'capell-app/theme-foundation',
            source: new PublicResourceSourceData('vendor/capell/themes/theme.css'),
            criticalCssEligible: true,
        )),
        new FrontendResourceContributionData(FrontendResourceData::moduleScript(
            handle: 'capell-app/theme-foundation:runtime',
            package: 'capell-app/theme-foundation',
            source: new PublicResourceSourceData('vendor/capell/themes/runtime.js'),
            placement: FrontendResourcePlacement::BodyEnd,
        )),
    ]);
}

function frontendOptimizerSetPublicHeadContext(FrontendResourcePlanData $resourcePlan): void
{
    $language = Language::factory()->createOne();
    $theme = Theme::factory()->create(['key' => 'default']);
    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations($language, ['title' => 'Public Site'])
        ->create();
    $layout = Layout::factory()->site($site)->create(['key' => 'public-layout']);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Public Page'])
        ->create();

    $site->load(['language', 'siteDomains', 'translation']);
    $site->setRelation('siteDomain', $site->siteDomains->firstWhere('default', true));

    $page->load(['pageUrls.language', 'translation']);
    $page->pageUrls->each(function (PageUrl $pageUrl) use ($site): void {
        $pageUrl->setRelation(
            'siteDomain',
            $site->siteDomains->firstWhere('language_id', $pageUrl->language_id),
        );
    });
    $pageUrl = $page->pageUrls->first();

    if (! $pageUrl instanceof PageUrl) {
        throw new RuntimeException('Expected the public page to have a canonical URL.');
    }

    $page->setRelation('pageUrl', $pageUrl);
    $request = Request::create($pageUrl->fullUrl());
    app()->instance('request', $request);
    resolve(UrlGenerator::class)->setRequest($request);

    $runtimeManifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);

    app()->instance(FrontendContextReader::class, new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $layout,
        theme: $theme,
        params: [
            'resourcePlan' => $resourcePlan,
            'runtimeManifest' => $runtimeManifest,
        ],
        slug: null,
    ));
}
