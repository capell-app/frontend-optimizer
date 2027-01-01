<?php

declare(strict_types=1);

use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Support\Security\CspHashSource;
use Capell\Frontend\Support\Assets\StylesheetRecoveryRenderer;
use Capell\FrontendOptimizer\Actions\PersistRenderProfileAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Actions\ResolveRenderProfileAction;
use Capell\FrontendOptimizer\Actions\WarnBlockingCriticalCssFallbackAction;
use Capell\FrontendOptimizer\Data\CriticalCssArtifactStateData;
use Capell\FrontendOptimizer\Data\FrontendResourceHintData;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\CriticalCssArtifactState;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Support\CriticalCssInlineFormatter;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\DeferredStylesheetScript;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Capell\FrontendOptimizer\Support\RenderProfileAssetRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** @param array<int, string> $stylesheetPaths */
function putValidCriticalCss(string $path, string $css, array $stylesheetPaths = ['/build/hero.css']): void
{
    $contents = $css . str_repeat('/* validated capture */', 16);
    Storage::disk('local')->put($path, $contents);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => $stylesheetPaths,
        'activated_stylesheet_paths' => $stylesheetPaths,
        'readable_stylesheet_paths' => $stylesheetPaths,
        'stylesheet_rule_count' => 100,
        'output_bytes' => strlen($contents),
        'output_sha256' => hash('sha256', $contents),
    ], JSON_THROW_ON_ERROR));
}

it('renders only profile assets and inline critical css when available', function (): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()
                ->css('base', '/build/base.css', AssetLoadingStrategy::Blocking)
                ->css('carousel', '/build/carousel.css', AssetLoadingStrategy::Preload)
                ->js('carousel', '/build/carousel.js', AssetLoadingStrategy::Lazy),
        ],
    );

    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/test.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    putValidCriticalCss('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }', ['/build/base.css', '/build/carousel.css']);

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)->toContain('<style data-critical-css data-critical-css-digest=')
        ->and($html)->toContain('body { margin: 0; }' . PHP_EOL . '.hero { display: grid; }')
        ->and($html)->toContain('<link rel="stylesheet" href="/build/base.css">')
        ->and($html)->toContain('<link rel="preload" as="style" href="/build/carousel.css"')
        ->and($html)->toContain('<script type="module" defer src="/build/carousel.js"></script>')
        ->and($html)->not->toContain('capell')
        ->and($html)->not->toContain('editor')
        ->and($html)->not->toContain('signed');
});

it('applies preload-strategy stylesheets with the hashed runtime script instead of an onload handler', function (): void {
    Storage::fake('local');

    $profile = PersistRenderProfileAction::run(ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('carousel', '/build/carousel.css', AssetLoadingStrategy::Preload)],
    ));
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/test.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    putValidCriticalCss('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }', ['/build/carousel.css']);

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)->toContain('<link rel="preload" as="style" href="/build/carousel.css" data-deferred-stylesheet>')
        ->and($html)->not->toContain('onload=')
        ->and($html)->toContain('<script data-deferred-stylesheets-runtime>' . DeferredStylesheetScript::CONTENT . '</script>')
        ->and(ResolveCspHashSourcesAction::run()->script)->toContain(CspHashSource::forContent(DeferredStylesheetScript::CONTENT));
});

it('inlines a validated truncated artifact while reporting its degraded state', function (): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()->css(
                handle: 'hero',
                path: '/build/hero.css',
                loadingStrategy: AssetLoadingStrategy::Critical,
                slot: AssetSlot::AboveFold,
                criticalEligible: true,
            ),
        ],
    );
    $profile = PersistRenderProfileAction::run($profileData);
    $path = 'capell/frontend-optimizer/critical-css/truncated.css';
    $css = '.hero { display: grid; }' . str_repeat('/* validated capture */', 16);

    $profile->forceFill([
        'critical_css_path' => $path,
        'status' => OptimizationStatus::Generated->value,
    ])->save();
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/hero.css'],
        'activated_stylesheet_paths' => ['/build/hero.css'],
        'readable_stylesheet_paths' => ['/build/hero.css'],
        'stylesheet_rule_count' => 10,
        'truncated' => true,
        'ranked_rule_count' => 10,
        'output_rule_count' => 8,
        'omitted_rule_count' => 2,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));

    $state = ResolveCriticalCssArtifactStateAction::run(
        $path,
        OptimizationStatus::Generated->value,
        $profile->signature,
    );
    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($state->state)->toBe(CriticalCssArtifactState::Truncated)
        ->and($state->state->isDeliverable())->toBeTrue()
        ->and($html)->toContain('<style data-critical-css')
        ->and($html)->toContain('.hero { display: grid; }')
        ->and($html)->not->toContain('<link rel="stylesheet" href="/build/hero.css">');
});

it('renders resource hints before optimized assets', function (): void {
    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('base', '/build/base.css', AssetLoadingStrategy::Blocking)],
        resourceHints: [
            new FrontendResourceHintData(
                rel: 'preload',
                href: '/fonts/inter.woff2',
                as: 'font',
                type: 'font/woff2',
                crossorigin: 'anonymous',
                fetchpriority: 'high',
            ),
        ],
    );

    $profile = PersistRenderProfileAction::run($profileData);

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)
        ->toStartWith('<link rel="preload" href="/fonts/inter.woff2" as="font" type="font/woff2" crossorigin="anonymous" fetchpriority="high">')
        ->toContain('<link rel="stylesheet" href="/build/base.css">');
});

it('keeps a stable fallback while a deferred critical stylesheet recovers', function (): void {
    Storage::fake('local');
    config()->set('capell-frontend.stylesheet_recovery', [
        'enabled' => true,
        'fallback_url' => '/build/fallback/resources/css/capell/frontend.css',
        'runtime_url' => '/vendor/capell-frontend/stylesheet-recovery.js',
    ]);

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()->css(
                handle: 'hero',
                path: '/build/assets/frontend-old.css',
                loadingStrategy: AssetLoadingStrategy::Deferred,
                slot: AssetSlot::AboveFold,
                criticalEligible: true,
            ),
        ],
    );
    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/recovery.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();
    putValidCriticalCss(
        'capell/frontend-optimizer/critical-css/recovery.css',
        '.hero { display: grid; }',
        ['/build/assets/frontend-old.css'],
    );

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();
    $recovery = resolve(StylesheetRecoveryRenderer::class);
    $runtimePosition = strpos($html, 'data-capell-stylesheet-recovery-runtime');
    $stylesheetPosition = strpos($html, 'frontend-old.css');
    throw_if($runtimePosition === false || $stylesheetPosition === false, RuntimeException::class, 'Recovery markup is incomplete.');

    // The runtime must run before the stylesheet link is parsed, and `defer` is a
    // correctness bug, not a style choice: the runtime only registers
    // capture-phase 'error'/'load' listeners and performs no retrospective scan, so
    // a deferred script registers too late to see the failure it exists to handle.
    // Core inlines the runtime, authorised by a content hash rather than a nonce,
    // so cached HTML stays valid under any later response's policy; the external
    // tag is the fallback when inlining is off or the file is unavailable.
    expect($html)
        ->toContain($recovery->runtimeTag())
        ->toContain('data-capell-stylesheet-recovery')
        ->toContain('data-capell-stylesheet-fallback="/build/fallback/resources/css/capell/frontend.css"')
        ->not->toMatch('/<script[^>]*\sdefer[\s>]/')
        ->and($runtimePosition)
        ->toBeLessThan($stylesheetPosition);

    // Releases of Core before the inline runtime have no hash source and use the external tag.
    $hashSource = method_exists($recovery, 'cspHashSource') ? $recovery->cspHashSource() : null;

    if ($hashSource === null) {
        expect($html)->toContain('src="/vendor/capell-frontend/stylesheet-recovery.js"');
    } else {
        // Inlined: no per-response nonce is frozen into the cached markup.
        expect($html)->not->toContain('src="/vendor/capell-frontend/stylesheet-recovery.js"')
            ->and($html)->not->toContain('nonce=');
    }
});

it('drops stored asset and hint URLs outside the configured public asset origins', function (): void {
    config()->set('app.url', 'https://example.test');
    config()->set('app.asset_url', 'https://cdn.example.test');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()
                ->css('hostile-css', 'https://attacker.test/tracker.css')
                ->js('hostile-js', 'javascript:alert(1)'),
        ],
        resourceHints: [new FrontendResourceHintData(rel: 'preload', href: '//attacker.test/font.woff2')],
    );

    $html = resolve(RenderProfileAssetRenderer::class)
        ->render(PersistRenderProfileAction::run($profileData))
        ->toHtml();

    expect($html)->toBe('');
});

it('links the files of a page from the domain the page is on', function (): void {
    // Bug caught: every page of a second site, at a domain that is not the one in app.url, lost all its stylesheets.
    config()->set('app.url', 'https://first-site.test');
    config()->set('app.asset_url');

    app()->instance('request', Request::create('https://second-site.test/events'));

    $profile = PersistRenderProfileAction::run(ResolveRenderProfileAction::run(
        scope: OptimizationScope::PageUrl,
        context: ['page' => 'events'],
        assetSets: [
            FrontendAssetSet::make()
                ->css('theme', 'https://second-site.test/build/theme.css')
                ->css('foreign', 'https://attacker.test/tracker.css'),
        ],
    ));

    expect(resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml())
        ->toContain('https://second-site.test/build/theme.css')
        ->not->toContain('attacker.test');
});

it('renders an already prepared profile without database queries', function (): void {
    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('base', '/build/base.css', AssetLoadingStrategy::Blocking)],
    );
    $profile = PersistRenderProfileAction::run($profileData);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();
    $queryCount = count(DB::getQueryLog());

    DB::disableQueryLog();

    expect($html)
        ->toContain('<link rel="stylesheet" href="/build/base.css">')
        ->and($queryCount)->toBe(0);
});

it('renders normal stylesheet output when critical css is disabled globally', function (): void {
    Storage::fake('local');
    config()->set('capell-frontend-optimizer.enabled', false);

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()->css(
                handle: 'hero',
                path: '/build/hero.css',
                loadingStrategy: AssetLoadingStrategy::Critical,
                slot: AssetSlot::AboveFold,
                criticalEligible: true,
            ),
        ],
    );

    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/test.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    putValidCriticalCss('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }');

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)
        ->toContain('<link rel="stylesheet" href="/build/hero.css"')
        ->toContain('data-capell-stylesheet-recovery')
        ->not->toContain('data-critical-css');
});

it('does not inline critical css for disabled page types', function (): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: [
            'layout' => 'landing',
            'page_type_meta' => [
                'frontend_optimizer' => ['disable_critical_css' => true],
            ],
        ],
        assetSets: [
            FrontendAssetSet::make()->css(
                handle: 'hero',
                path: '/build/hero.css',
                loadingStrategy: AssetLoadingStrategy::Critical,
                slot: AssetSlot::AboveFold,
                criticalEligible: true,
            ),
        ],
    );

    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/test.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    putValidCriticalCss('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }');

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)
        ->toContain('<link rel="stylesheet" href="/build/hero.css"')
        ->toContain('data-capell-stylesheet-recovery')
        ->not->toContain('data-critical-css');
});

it('falls back to normal critical stylesheets until generated css is available', function (): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [
            FrontendAssetSet::make()
                ->css(
                    handle: 'hero',
                    path: '/build/hero.css',
                    loadingStrategy: AssetLoadingStrategy::Critical,
                    slot: AssetSlot::AboveFold,
                    criticalEligible: true,
                ),
        ],
    );

    $profile = PersistRenderProfileAction::run($profileData);

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)->toContain('<link rel="stylesheet" href="/build/hero.css"')
        ->and($html)->toContain('data-capell-stylesheet-recovery')
        ->and($html)->not->toContain('<style>');
});

it('logs a blocking critical css fallback once per latch ttl', function (): void {
    Storage::fake('local');
    Cache::flush();
    $log = Log::spy();

    $profile = PersistRenderProfileAction::run(ResolveRenderProfileAction::run(
        scope: OptimizationScope::PageUrl,
        context: ['url' => 'https://example.test/missing'],
        assetSets: [FrontendAssetSet::make()->css(
            'hero',
            '/build/hero.css',
            AssetLoadingStrategy::Deferred,
            AssetSlot::AboveFold,
            true,
        )],
    ));

    resolve(RenderProfileAssetRenderer::class)->render($profile);
    resolve(RenderProfileAssetRenderer::class)->render($profile);

    $log->shouldHaveReceived('warning')
        ->once()
        ->withArgs(static fn (string $message, array $context): bool => $message === 'Serving a blocking stylesheet because no usable critical CSS artifact exists.'
            && ($context['state'] ?? null) === 'missing');
});

it('keeps serving blocking css when the warning latch cache is unavailable', function (): void {
    Storage::fake('local');
    $profile = PersistRenderProfileAction::run(ResolveRenderProfileAction::run(
        scope: OptimizationScope::PageUrl,
        context: ['url' => 'https://example.test/cache-outage'],
        assetSets: [FrontendAssetSet::make()->css(
            'hero',
            '/build/hero.css',
            AssetLoadingStrategy::Deferred,
            AssetSlot::AboveFold,
            true,
        )],
    ));
    $action = new WarnBlockingCriticalCssFallbackAction(resolve(CriticalCssSettings::class));
    $state = new CriticalCssArtifactStateData(CriticalCssArtifactState::Missing, null, 100000);
    Cache::shouldReceive('add')->twice()->andThrow(new RuntimeException('Cache unavailable.'));
    $log = Log::spy();

    $firstLogged = $action->handle($profile, $state);
    $secondLogged = $action->handle($profile, $state);

    expect($firstLogged)->toBeTrue()
        ->and($secondLogged)->toBeFalse();
    $log->shouldHaveReceived('warning')->once();
});

it('includes renderer-added bytes when enforcing the inline cap boundary', function (): void {
    Storage::fake('local');
    $path = 'capell/frontend-optimizer/critical-css/boundary.css';
    $formatter = resolve(CriticalCssInlineFormatter::class);
    $maxBytes = 1000;
    $terminator = '</style';
    $css = $terminator . str_repeat('a', $maxBytes - strlen($formatter->format($terminator)));
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/hero.css'],
        'activated_stylesheet_paths' => ['/build/hero.css'],
        'readable_stylesheet_paths' => ['/build/hero.css'],
        'stylesheet_rule_count' => 1,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
    $signature = [
        'assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/hero.css',
            'slot' => 'above_fold',
        ]],
        'critical_css' => ['max_inline_css_bytes' => $maxBytes],
    ];

    $atLimit = ResolveCriticalCssArtifactStateAction::run($path, OptimizationStatus::Generated->value, $signature);
    Storage::disk('local')->put($path, $css . 'a');
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/hero.css'],
        'activated_stylesheet_paths' => ['/build/hero.css'],
        'readable_stylesheet_paths' => ['/build/hero.css'],
        'stylesheet_rule_count' => 1,
        'output_bytes' => strlen($css . 'a'),
        'output_sha256' => hash('sha256', $css . 'a'),
    ], JSON_THROW_ON_ERROR));
    $overLimit = ResolveCriticalCssArtifactStateAction::run($path, OptimizationStatus::Generated->value, $signature);

    expect($atLimit->state)->toBe(CriticalCssArtifactState::Exists)
        ->and($atLimit->bytes)->toBe($maxBytes)
        ->and($overLimit->state)->toBe(CriticalCssArtifactState::Oversize)
        ->and($overLimit->bytes)->toBe($maxBytes + 1);
});

it('escapes inline critical css style terminators', function (): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
    );

    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/test.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    putValidCriticalCss('capell/frontend-optimizer/critical-css/test.css', '.hero::after { content: "</style>"; }');

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)->toContain('<\\/style>')
        ->and($html)->toContain('body { margin: 0; }')
        ->and($html)->not->toContain('</style>"; }');
});

it('sanitizes validator hostile generated critical css without dropping critical styles', function (): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Critical)],
    );

    $profile = PersistRenderProfileAction::run($profileData);
    $profile->forceFill([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/test.css',
        'status' => OptimizationStatus::Generated->value,
    ])->save();

    putValidCriticalCss('capell/frontend-optimizer/critical-css/test.css', implode('', [
        '@supports (((-webkit-hyphens:none)) and (not (margin-trim: inline))) {',
        '*{--tw-border-style:solid}',
        '}',
        '.\\@container, .\\[container-type\\:inline-size\\] { container-type: inline-size; }',
        '@property --tw-content{syntax:"*";inherits:false;initial-value:""}',
        '.hero{display:grid}',
    ]));

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)
        ->toContain('@supports (((-webkit-hyphens:none)) and (not (color:rgb(from red r g b))))')
        ->toContain('*{--tw-border-style:solid}')
        ->toContain('@property --tw-content')
        ->toContain('.hero{display:grid}')
        ->not->toContain('margin-trim')
        ->not->toContain('container-type');
});

it('falls back to a blocking stylesheet when the capture manifest is missing or mismatched', function (string $manifestState): void {
    Storage::fake('local');

    $profileData = ResolveRenderProfileAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [FrontendAssetSet::make()->css('hero', '/build/hero.css', AssetLoadingStrategy::Deferred, AssetSlot::AboveFold, true)],
    );
    $profile = PersistRenderProfileAction::run($profileData);
    $path = 'capell/frontend-optimizer/critical-css/invalid.css';
    $profile->forceFill(['critical_css_path' => $path, 'status' => OptimizationStatus::Generated->value])->save();
    Storage::disk('local')->put($path, str_repeat('.hero{display:grid}', 20));

    if ($manifestState === 'mismatched') {
        putValidCriticalCss($path, '.hero{display:grid}', ['/build/old.css']);
    }

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)->toContain('<link rel="stylesheet" href="/build/hero.css"')
        ->toContain('data-capell-stylesheet-recovery')
        ->not->toContain('data-critical-css');
})->with(['missing', 'mismatched']);
