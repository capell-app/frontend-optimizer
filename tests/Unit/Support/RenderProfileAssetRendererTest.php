<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\PersistRenderProfileAction;
use Capell\FrontendOptimizer\Actions\ResolveRenderProfileAction;
use Capell\FrontendOptimizer\Data\FrontendResourceHintData;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Capell\FrontendOptimizer\Support\RenderProfileAssetRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }');

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)->toContain('<style data-critical-css="' . $profile->hash . '">body { margin: 0; }' . PHP_EOL . '.hero { display: grid; }</style>')
        ->and($html)->toContain('<link rel="stylesheet" href="/build/base.css">')
        ->and($html)->toContain('<link rel="preload" as="style" href="/build/carousel.css"')
        ->and($html)->toContain('<script type="module" defer src="/build/carousel.js"></script>')
        ->and($html)->not->toContain('capell')
        ->and($html)->not->toContain('editor')
        ->and($html)->not->toContain('signed');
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

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }');

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)
        ->toContain('<link rel="stylesheet" href="/build/hero.css">')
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

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/test.css', '.hero { display: grid; }');

    $html = resolve(RenderProfileAssetRenderer::class)->render($profile)->toHtml();

    expect($html)
        ->toContain('<link rel="stylesheet" href="/build/hero.css">')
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

    expect($html)->toContain('<link rel="stylesheet" href="/build/hero.css">')
        ->and($html)->not->toContain('<style>');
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

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/test.css', '.hero::after { content: "</style>"; }');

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

    Storage::disk('local')->put('capell/frontend-optimizer/critical-css/test.css', implode('', [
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
