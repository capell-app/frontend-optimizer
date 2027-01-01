<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\FrontendResourceKind;
use Capell\Core\Enums\Rendering\FrontendResourcePlacement;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Enums\FrontendResourceSourceKind;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Actions\DescribeCriticalCssScopeAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\CapellFrontendResourcePlanRenderer;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\ViteCssBundle;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(CreatesAdminUser::class);

it('builds an optimizer profile directly from the typed resource plan', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $plan = optimizerResourcePlan();
    $context = optimizerResourceContext();
    $rendered = resolve(CapellFrontendResourcePlanRenderer::class)->render($plan, $context);
    $profile = FrontendRenderProfile::query()->sole();
    $assets = $profile->signature['assets'] ?? null;

    if (! is_array($assets)) {
        throw new RuntimeException('Expected the render profile signature to contain assets.');
    }

    $foundationStyle = collect($assets)->first(
        static fn (mixed $asset): bool => is_array($asset)
            && ($asset['handle'] ?? null) === 'capell-app/theme-foundation:style',
    );

    if (! is_array($foundationStyle)) {
        throw new RuntimeException('Expected the Foundation style in the render profile signature.');
    }

    expect($rendered->headHtml)->toContain('critical-css-navigation.js')
        ->and($rendered->bodyEndHtml)->toContain('runtime.js')
        ->and($rendered->headHtml . $rendered->bodyEndHtml)->not->toContain('capell-app/theme-foundation')->not->toContain(':runtime')->not->toMatch('/:style\b/')
        ->and(data_get($profile->signature, 'context.frontend_resource_plan'))->toBe($plan->fingerprint)
        ->and($foundationStyle['package_name'] ?? null)
        ->toBe('capell-app/theme-foundation');
});

it('does not queue critical css for a page type that opts out', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $context = optimizerResourceContext();
    $page = $context->page;

    if (! $page instanceof Page) {
        throw new RuntimeException('Expected the optimizer resource context to contain a page.');
    }

    $page->getBlueprint()->forceFill([
        'meta' => ['frontend_optimizer' => ['disable_critical_css' => true]],
    ])->save();

    resolve(CapellFrontendResourcePlanRenderer::class)->render(optimizerResourcePlan(), $context);
    $profile = FrontendRenderProfile::query()->sole();

    expect(data_get($profile->signature, 'context.page_type_meta.frontend_optimizer.disable_critical_css'))->toBeTrue();
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('leaves a switched-off page alone however its styles are grouped', function (string $switchedOn, OptimizationScope $scope): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $context = optimizerResourceContext();
    $page = $context->page;
    $layout = $context->layout;

    throw_unless($page instanceof Page && $layout instanceof Layout, RuntimeException::class, 'Expected a complete public page context.');

    $layout->update(['meta' => ['frontend_optimizer' => ['profile_scope' => $scope->value]]]);
    $switchedOff = ['meta' => ['frontend_optimizer' => ['disable_critical_css' => true]]];
    $switchedOn === 'page' ? $page->update($switchedOff) : $page->getBlueprint()->forceFill($switchedOff)->save();

    resolve(CapellFrontendResourcePlanRenderer::class)->render(optimizerResourcePlan(), $context);

    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
})->with(['page', 'page type'])->with(OptimizationScope::cases());

it('returns the fallback without enrolling explicitly inaccessible page types', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $plan = optimizerResourcePlan();
    $context = optimizerResourceContext();
    $page = $context->page;

    if (! $page instanceof Page) {
        throw new RuntimeException('Expected the optimizer resource context to contain a page.');
    }

    $page->getBlueprint()->forceFill([
        'meta' => ['accessible' => false],
    ])->save();

    $rendered = resolve(CapellFrontendResourcePlanRenderer::class)->render($plan, $context);
    $fallback = resolve(DefaultFrontendResourcePlanRenderer::class)->render($plan, $context);

    expect($rendered)->toEqual($fallback)
        ->and(FrontendRenderProfile::query()->count())->toBe(0);
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('does not enrol renders that resolved no page, such as error pages', function (): void {
    Storage::fake('local');
    Bus::fake();
    Exceptions::fake();
    config()->set('queue.default', 'database');

    $context = optimizerResourceContext();
    $errorPageContext = new FrontendResourceContextData(
        page: null,
        site: $context->site,
        language: $context->language,
        layout: $context->layout,
        theme: $context->theme,
        runtime: $context->runtime,
    );

    resolve(CapellFrontendResourcePlanRenderer::class)->render(optimizerResourcePlan(), $errorPageContext);

    expect(FrontendRenderProfile::query()->count())->toBe(0);
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
    Exceptions::assertNothingReported();
});

it('keeps the styles a developer is working on while the Vite dev server runs', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');
    $hotFile = storage_path('framework/testing/frontend-optimizer-hot');
    File::ensureDirectoryExists(dirname($hotFile));
    File::put($hotFile, 'http://[::1]:5173');
    app()->instance(ViteCssBundle::class, new ViteCssBundle((new Vite)->useHotFile($hotFile)));
    $stylesheet = 'http://[::1]:5173/resources/css/theme.css';

    try {
        $rendered = resolve(CapellFrontendResourcePlanRenderer::class)
            ->render(optimizerResourcePlan($stylesheet), optimizerResourceContext());
    } finally {
        File::delete($hotFile);
    }

    expect($rendered->headHtml)->toContain($stylesheet);
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('does not enrol a page when the request URL is not its canonical active URL', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $context = optimizerResourceContext();
    setOptimizerCurrentUrl('http://localhost/scanner-probe');

    resolve(CapellFrontendResourcePlanRenderer::class)->render(optimizerResourcePlan(), $context);

    expect(FrontendRenderProfile::query()->count())->toBe(0);
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
});

it('does not enrol inactive or redirect page URLs', function (string $state): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    $context = optimizerResourceContext();
    $page = $context->page;

    if (! $page instanceof Page) {
        throw new RuntimeException('Expected the optimizer resource context to contain a page.');
    }

    $pageUrl = PageUrl::query()->whereMorphedTo('pageable', $page)->sole();
    $pageUrl->forceFill($state === 'inactive'
        ? ['status' => false]
        : ['type' => UrlTypeEnum::Redirect, 'target_url' => '/elsewhere'])
        ->saveQuietly();

    resolve(CapellFrontendResourcePlanRenderer::class)->render(optimizerResourcePlan(), $context);

    expect(FrontendRenderProfile::query()->count())->toBe(0);
    Bus::assertNotDispatched(GenerateCriticalCssJob::class);
})->with(['inactive', 'redirect']);

it('optimizes every page rendered in one process, not just the first', function (): void {
    Storage::fake('local');
    Bus::fake();
    config()->set('queue.default', 'database');

    // The HTML cache refresh renders hundreds of pages through the HTTP kernel in
    // one CLI process. The kernel swaps the request; the singleton renderer must
    // follow it rather than keep the URL it saw first.
    $renderer = resolve(CapellFrontendResourcePlanRenderer::class);
    $first = optimizerResourceContext();
    $firstRendered = $renderer->render(optimizerResourcePlan(), $first);

    if (! $first->site instanceof Site || ! $first->layout instanceof Layout || ! $first->language instanceof Language) {
        throw new RuntimeException('Expected the first context to contain a site, layout and language.');
    }

    $secondPage = Page::factory()->site($first->site)->layout($first->layout)->create();
    $secondUrl = PageUrl::factory()->site($first->site)->language($first->language)->page($secondPage)->create([
        'status' => true,
        'type' => null,
        'url' => '/optimizer-second',
    ]);
    $second = new FrontendResourceContextData(
        page: $secondPage,
        site: $first->site,
        language: $first->language,
        layout: $first->layout,
        theme: $first->theme,
        runtime: $first->runtime,
    );
    app()->instance('request', Request::create($secondUrl->fullUrl()));
    $secondRendered = $renderer->render(optimizerResourcePlan(), $second);

    expect($firstRendered->headHtml)->toContain('critical-css-navigation.js')
        ->and($secondRendered->headHtml)->toContain('critical-css-navigation.js')
        ->and(FrontendRenderProfile::query()->count())->toBe(2);
});

it('reports optimizer failures once and returns the exact fallback rendering', function (): void {
    Storage::fake('local');
    Bus::fake();
    Exceptions::fake();
    config()->set('queue.default', 'database');

    $plan = optimizerResourcePlan();
    $context = optimizerResourceContext();
    Event::listen('eloquent.creating: ' . FrontendRenderProfile::class, static function (): never {
        throw new RuntimeException('Profile persistence failed.');
    });

    $rendered = resolve(CapellFrontendResourcePlanRenderer::class)->render($plan, $context);
    $fallback = resolve(DefaultFrontendResourcePlanRenderer::class)
        ->render($plan, $context);

    expect($rendered)->toEqual($fallback);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'Profile persistence failed.');
    Exceptions::assertReportedCount(1);
});

function optimizerResourceContext(): FrontendResourceContextData
{
    $language = Language::factory()->create();
    $theme = Theme::factory()->create(['key' => 'default']);
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $layout = Layout::factory()->site($site)->create(['key' => 'standard']);
    $page = Page::factory()->site($site)->layout($layout)->create();
    $pageUrl = PageUrl::factory()->site($site)->language($language)->page($page)->create([
        'status' => true,
        'type' => null,
        'url' => '/optimizer-test',
    ]);
    setOptimizerCurrentUrl($pageUrl->fullUrl());

    return new FrontendResourceContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: $layout,
        theme: $theme,
        runtime: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
}

function setOptimizerCurrentUrl(string $url): void
{
    $request = Request::create($url);
    app()->instance('request', $request);
    resolve(UrlGenerator::class)->setRequest($request);
}

function optimizerResourcePlan(string $stylesheet = 'https://example.test/theme.css'): FrontendResourcePlanData
{
    $style = new ResolvedFrontendResourceData(
        token: str_repeat('a', 24),
        handle: 'capell-app/theme-foundation:style',
        package: 'capell-app/theme-foundation',
        kind: FrontendResourceKind::Style,
        url: $stylesheet,
        content: null,
        placement: FrontendResourcePlacement::Head,
        dependsOn: [],
        criticalCssEligible: true,
        executionMode: null,
        defer: false,
        async: false,
        sourceKind: FrontendResourceSourceKind::PublicPath,
    );
    $script = new ResolvedFrontendResourceData(
        token: str_repeat('b', 24),
        handle: 'capell-app/theme-foundation:runtime',
        package: 'capell-app/theme-foundation',
        kind: FrontendResourceKind::ModuleScript,
        url: 'https://example.test/runtime.js',
        content: null,
        placement: FrontendResourcePlacement::BodyEnd,
        dependsOn: [],
        criticalCssEligible: false,
        executionMode: null,
        defer: false,
        async: false,
        sourceKind: FrontendResourceSourceKind::PublicPath,
    );

    return new FrontendResourcePlanData([$style], [$script], [], [], [], [], [], hash('sha256', 'optimizer-test'));
}

it('renders with the scope displayed by the authoring summary', function (?string $pageScope, ?string $layoutScope, ?string $siteScope): void {
    Storage::fake('local');
    Bus::fake();
    $context = optimizerResourceContext();
    $page = $context->page;
    $layout = $context->layout;
    $site = $context->site;
    throw_unless($page instanceof Page && $layout instanceof Layout && $site instanceof Site, RuntimeException::class, 'Expected a complete public page context.');
    $page->update(['meta' => ['frontend_optimizer' => ['profile_scope' => $pageScope]]]);
    $layout->update(['meta' => ['frontend_optimizer' => ['profile_scope' => $layoutScope]]]);
    $site->update(['meta' => ['frontend_optimizer' => ['profile_scope' => $siteScope]]]);
    // The authoring action uses the same site access boundary as the editor.
    $this->actingAsAdmin();
    $summary = DescribeCriticalCssScopeAction::run('page', $page, $pageScope, $site->id, $layout->id);
    resolve(CapellFrontendResourcePlanRenderer::class)->render(optimizerResourcePlan(), $context);
    $profile = FrontendRenderProfile::query()->sole();
    $scope = $pageScope ?? $layoutScope ?? $siteScope ?? resolve(CriticalCssSettings::class)->scope()->value;
    expect($profile->scope)->toBe($scope);
    $scopeKey = match ($scope) {
        'site' => 'scope_site', 'layout' => 'scope_layout', 'render_profile' => 'scope_render_profile', default => 'scope_page',
    };
    expect($summary)->toContain(__('capell-frontend-optimizer::settings.' . $scopeKey));
})->with([
    ['page_url', 'layout', 'site'],
    [null, 'layout', 'site'],
    [null, null, 'site'],
    [null, null, null],
]);
