<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\FrontendOptimizer\Actions\PersistCriticalCssArtifactAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

it('writes a playwright payload with only critical-eligible stylesheet paths', function (): void {
    Storage::disk('local')->deleteDirectory('capell/frontend-optimizer');
    Storage::disk('local')->deleteDirectory('frontend-optimizer-test');

    $scriptPath = storage_path('app/frontend-optimizer-test/capture-payload.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs/promises';
    import { createHash } from 'node:crypto';

    const [payloadPath, outputPath] = process.argv.slice(2);
    const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'));
    const css = '.hero { display: grid; }\n'.repeat(20);
    payload.playwright_browsers_path = process.env.PLAYWRIGHT_BROWSERS_PATH ?? null;
    await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
    await fs.writeFile(outputPath, css);
    await fs.writeFile(`${outputPath}.json`, JSON.stringify({
        expected_stylesheet_paths: payload.eligible_stylesheet_paths,
        activated_stylesheet_paths: payload.eligible_stylesheet_paths,
        readable_stylesheet_paths: payload.eligible_stylesheet_paths,
        stylesheet_rule_count: 20,
        truncated: false,
        ranked_rule_count: 20,
        output_rule_count: 20,
        omitted_rule_count: 0,
        output_bytes: Buffer.byteLength(css, 'utf8'),
        output_sha256: createHash('sha256').update(css).digest('hex'),
    }));
    await fs.writeFile(`${outputPath}.payload.json`, JSON.stringify(payload));
    JS_WRAP);

    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.browsers_path', '/tmp/shared-playwright');
    config()->set('capell-frontend-optimizer.playwright.capture_concurrency', 2);
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.target_headers', [
        'Authorization' => 'Basic redacted',
    ]);
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN=http://127.0.0.1:18992');
    config()->set('app.asset_url', 'http://127.0.0.1:4173/assets');
    SiteDomain::factory()->create(['domain' => 'example.com', 'scheme' => 'https']);

    $assetSets = [
        FrontendAssetSet::make()
            ->css(
                handle: 'hero',
                path: '/build/hero.css',
                loadingStrategy: AssetLoadingStrategy::Critical,
                slot: AssetSlot::AboveFold,
                criticalEligible: true,
            )
            ->css(
                handle: 'footer',
                path: '/build/footer.css',
                loadingStrategy: AssetLoadingStrategy::Lazy,
                slot: AssetSlot::BelowFold,
            )
            ->js('carousel', '/build/carousel.js', AssetLoadingStrategy::Deferred),
    ];
    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: $assetSets,
        urls: ['https://example.com/', 'https://example.com/pricing'],
    ));
    $signature = $artifact->signature;
    $signature['urls'] = ['https://example.com', 'https://example.com/pricing?variant=tablet'];
    $artifact->signature = $signature;

    $criticalCssPath = resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact);
    $payload = json_decode(
        (string) Storage::disk('local')->get($criticalCssPath . '.payload.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    throw_unless(is_array($payload), RuntimeException::class, 'Expected a critical CSS payload array.');
    throw_unless(is_array($payload['targets'] ?? null), RuntimeException::class, 'Expected critical CSS payload targets.');
    $firstTarget = $payload['targets'][0] ?? null;
    throw_unless(is_array($firstTarget), RuntimeException::class, 'Expected the first critical CSS payload target.');

    expect($payload['eligible_stylesheet_paths'])->toBe(['/build/hero.css']);
    expect($payload['asset_origins'])->toBe([[
        'origin' => 'http://127.0.0.1:4173',
        'host' => '127.0.0.1',
        'address' => '127.0.0.1',
    ]]);
    expect($payload['color_schemes'])->toBe(['light', 'dark']);
    expect(array_column($payload['targets'], 'url'))->toBe(['https://example.com', 'https://example.com/pricing?variant=tablet']);
    expect(array_column($payload['targets'], 'request_url'))->toBe([
        'http://127.0.0.1:18992/?without_html_cache=1',
        'http://127.0.0.1:18992/pricing?variant=tablet&without_html_cache=1',
    ]);
    expect($firstTarget['headers'])->toBe([
        'Authorization' => 'Basic redacted',
        'Host' => 'example.com',
        'X-Forwarded-Host' => 'example.com',
        'X-Forwarded-Proto' => 'https',
    ]);
    expect($payload['render_options'])->toMatchArray([
        'extra_fold_pixels' => 0,
        'fold_multiplier' => 1.0,
        'navigation_timeout_seconds' => 60,
        'wait_strategy' => 'domcontentloaded',
    ]);
    expect($payload['max_inline_css_bytes'])->toBe(100000);
    expect($payload['inline_css_overhead_bytes'])->toBe(strlen("body { margin: 0; }\n"));
    expect($payload['playwright_browsers_path'])->toBe('/tmp/shared-playwright');
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
    expect($payload['capture_concurrency'] ?? null)->toBe(2);
});

it('passes opt-in staging Basic authentication to Playwright without persisting the credential', function (): void {
    Storage::disk('local')->deleteDirectory('capell/frontend-optimizer');
    Storage::disk('local')->deleteDirectory('frontend-optimizer-test');

    $scriptPath = storage_path('app/frontend-optimizer-test/capture-auth-payload.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs/promises';
    import { createHash } from 'node:crypto';

    const [payloadPath, outputPath] = process.argv.slice(2);
    const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'));
    await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
    const css = '.hero { display: grid; }\n'.repeat(20);
    await fs.writeFile(outputPath, css);
    await fs.writeFile(`${outputPath}.json`, JSON.stringify({
        expected_stylesheet_paths: payload.eligible_stylesheet_paths,
        activated_stylesheet_paths: payload.eligible_stylesheet_paths,
        readable_stylesheet_paths: payload.eligible_stylesheet_paths,
        stylesheet_rule_count: 20,
        truncated: false,
        ranked_rule_count: 20,
        output_rule_count: 20,
        omitted_rule_count: 0,
        output_bytes: Buffer.byteLength(css, 'utf8'),
        output_sha256: createHash('sha256').update(css).digest('hex'),
    }));
    await fs.writeFile(`${outputPath}.payload.json`, JSON.stringify({
        payload,
        authorization: process.env.CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH ?? null,
        html_cache_bypass_secret: process.env.CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET ?? null,
    }));
    JS_WRAP);

    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.private_request_basic_auth', [
        'enabled' => true,
        'username' => 'staging-capture',
        'password' => 'do-not-persist-this-password',
    ]);
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN=http://127.0.0.1:18992');
    putenv('CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET=do-not-persist-this-cache-secret');
    config()->set('app.asset_url', 'http://127.0.0.1:4173/assets');
    SiteDomain::factory()->create(['domain' => 'example.com', 'scheme' => 'https']);

    try {
        $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
            scope: OptimizationScope::Layout,
            context: ['layout' => 'staging-auth'],
            assetSets: [playwrightCriticalCssAssetSet()],
            urls: ['https://example.com/'],
        ));

        $criticalCssPath = resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact);
        $capture = json_decode(
            (string) Storage::disk('local')->get($criticalCssPath . '.payload.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        throw_unless(is_array($capture), RuntimeException::class, 'Expected the captured Playwright payload.');
        $capturePayload = $capture['payload'] ?? null;
        throw_unless(is_array($capturePayload), RuntimeException::class, 'Expected the serialized payload array.');

        $captureTargets = $capturePayload['targets'] ?? null;
        throw_unless(is_array($captureTargets), RuntimeException::class, 'Expected the serialized targets array.');

        $captureTarget = $captureTargets[0] ?? null;
        throw_unless(is_array($captureTarget), RuntimeException::class, 'Expected the serialized target array.');

        expect($capture['authorization'])->toBe('Basic ' . base64_encode('staging-capture:do-not-persist-this-password'))
            ->and($capture['html_cache_bypass_secret'] ?? null)->toBe('do-not-persist-this-cache-secret')
            ->and($captureTarget['headers'] ?? null)->toBe([
                'Host' => 'example.com',
                'X-Forwarded-Host' => 'example.com',
                'X-Forwarded-Proto' => 'https',
            ])
            ->and(json_encode($capturePayload, JSON_THROW_ON_ERROR))
            ->not->toContain('do-not-persist-this-password')
            ->not->toContain('do-not-persist-this-cache-secret')
            ->not->toContain('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_BASIC_AUTH');
    } finally {
        putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
        putenv('CAPELL_HTML_CACHE_INTERNAL_BYPASS_SECRET');
    }
});

it('fails closed when staging Basic authentication is enabled without complete credentials', function (): void {
    config()->set('capell-frontend-optimizer.playwright.private_request_basic_auth', [
        'enabled' => true,
        'username' => 'staging-capture',
        'password' => '',
    ]);
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN=http://127.0.0.1:18992');
    SiteDomain::factory()->create(['domain' => 'example.com', 'scheme' => 'https']);

    try {
        $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
            scope: OptimizationScope::Layout,
            context: ['layout' => 'staging-auth-invalid'],
            assetSets: [playwrightCriticalCssAssetSet()],
            urls: ['https://example.com/'],
        ));

        expect(fn (): string => resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact))
            ->toThrow(InvalidArgumentException::class, 'requires a username and password');
    } finally {
        putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
    }
});

it('rejects an unregistered critical CSS generation target before launching a browser', function (): void {
    $scriptPath = storage_path('app/frontend-optimizer-test/unregistered-target.mjs');
    $sentinel = storage_path('app/frontend-optimizer-test/unregistered-target-started');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::delete($sentinel);
    File::put($scriptPath, 'import { writeFileSync } from "node:fs"; writeFileSync(' . json_encode($sentinel, JSON_THROW_ON_ERROR) . ', "started");');
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());

    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [],
        urls: ['http://127.0.0.1:8080/'],
    ));

    expect(fn (): string => resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact))
        ->toThrow(InvalidArgumentException::class, 'enabled registered site domain');
    expect(File::exists($sentinel))->toBeFalse();
});

it('rejects whitespace-only generated CSS', function (): void {
    $scriptPath = storage_path('app/frontend-optimizer-test/empty-output.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs/promises';

    const [, outputPath] = process.argv.slice(2);
    await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
    await fs.writeFile(outputPath, '\n');
    JS_WRAP);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('app.asset_url', 'http://127.0.0.1:4173/assets');
    SiteDomain::factory()->create(['domain' => 'example.com', 'scheme' => 'https']);
    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'landing'],
        assetSets: [],
        urls: ['https://example.com/'],
    ));

    expect(fn (): string => resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact))
        ->toThrow(RuntimeException::class, 'empty output file');
});

it('allows an explicitly enabled registered private target for local generation', function (): void {
    $scriptPath = storage_path('app/frontend-optimizer-test/private-target.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs/promises';
    import { createHash } from 'node:crypto';

    const [payloadPath, outputPath] = process.argv.slice(2);
    const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'));
    const css = '.hero { display: grid; }\n'.repeat(20);
    await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
    await fs.writeFile(outputPath, css);
    await fs.writeFile(`${outputPath}.json`, JSON.stringify({
        expected_stylesheet_paths: payload.eligible_stylesheet_paths,
        activated_stylesheet_paths: payload.eligible_stylesheet_paths,
        readable_stylesheet_paths: payload.eligible_stylesheet_paths,
        stylesheet_rule_count: 20,
        truncated: false,
        ranked_rule_count: 20,
        output_rule_count: 20,
        omitted_rule_count: 0,
        output_bytes: Buffer.byteLength(css, 'utf8'),
        output_sha256: createHash('sha256').update(css).digest('hex'),
    }));
    JS_WRAP);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    SiteDomain::factory()->create(['domain' => '127.0.0.1', 'scheme' => 'http']);

    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'private-target'],
        assetSets: [playwrightCriticalCssAssetSet()],
        urls: ['http://127.0.0.1'],
    ));

    expect(resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact))
        ->toEndWith($artifact->hash . '.css');
});

it('uses an explicit private address when the registered hostname has no public DNS record', function (): void {
    $scriptPath = storage_path('app/frontend-optimizer-test/private-hostname-target.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs/promises';
    import { createHash } from 'node:crypto';

    const [payloadPath, outputPath] = process.argv.slice(2);
    const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'));
    const css = '.hero { display: grid; }\n'.repeat(20);
    await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
    await fs.writeFile(outputPath, css);
    await fs.writeFile(`${outputPath}.json`, JSON.stringify({
        expected_stylesheet_paths: payload.eligible_stylesheet_paths,
        activated_stylesheet_paths: payload.eligible_stylesheet_paths,
        readable_stylesheet_paths: payload.eligible_stylesheet_paths,
        stylesheet_rule_count: 20,
        truncated: false,
        ranked_rule_count: 20,
        output_rule_count: 20,
        omitted_rule_count: 0,
        output_bytes: Buffer.byteLength(css, 'utf8'),
        output_sha256: createHash('sha256').update(css).digest('hex'),
    }));
    JS_WRAP);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.private_target_address', '127.0.0.1');
    SiteDomain::factory()->create(['domain' => 'staging.example.invalid', 'scheme' => 'https']);

    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'private-hostname-target'],
        assetSets: [playwrightCriticalCssAssetSet()],
        urls: ['https://staging.example.invalid'],
    ));

    expect(resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact))
        ->toEndWith($artifact->hash . '.css');
});

it('delivers the styles of every scope an owner can choose', function (OptimizationScope $scope): void {
    // Run by PHP itself, so the scope is what decides the result and not the Node on this machine.
    $scriptPath = storage_path('app/frontend-optimizer-test/every-scope.php');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'PHP_WRAP'
    <?php
    [, $payloadPath, $outputPath] = $argv;
    $payload = json_decode(file_get_contents($payloadPath), true);
    $css = str_repeat(".hero { display: grid; }\n", 20);
    is_dir(dirname($outputPath)) || mkdir(dirname($outputPath), 0755, true);
    file_put_contents($outputPath, $css);
    file_put_contents($outputPath . '.json', json_encode([
        'expected_stylesheet_paths' => $payload['eligible_stylesheet_paths'],
        'activated_stylesheet_paths' => $payload['eligible_stylesheet_paths'],
        'readable_stylesheet_paths' => $payload['eligible_stylesheet_paths'],
        'stylesheet_rule_count' => 20,
        'truncated' => false,
        'ranked_rule_count' => 20,
        'output_rule_count' => 20,
        'omitted_rule_count' => 0,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ]));
    PHP_WRAP);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', PHP_BINARY);
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.private_target_address', '127.0.0.1');
    SiteDomain::factory()->create(['domain' => 'staging.example.invalid', 'scheme' => 'https']);

    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: $scope,
        context: ['site' => ['id' => 1]],
        assetSets: [playwrightCriticalCssAssetSet()],
        urls: ['https://staging.example.invalid'],
    ));

    $path = resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact);

    expect(ResolveCriticalCssArtifactStateAction::run($path, OptimizationStatus::Generated->value, $artifact->signature)->state->isDeliverable())
        ->toBeTrue();
})->with(OptimizationScope::cases());

it('forwards the public authority with its non-default port to the private origin', function (): void {
    $scriptPath = storage_path('app/frontend-optimizer-test/private-port-target.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs/promises';
    import { createHash } from 'node:crypto';

    const [payloadPath, outputPath] = process.argv.slice(2);
    const payload = JSON.parse(await fs.readFile(payloadPath, 'utf8'));
    const css = '.hero { display: grid; }\n'.repeat(20);
    await fs.mkdir(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
    await fs.writeFile(outputPath, css);
    await fs.writeFile(`${outputPath}.json`, JSON.stringify({
        expected_stylesheet_paths: payload.eligible_stylesheet_paths,
        activated_stylesheet_paths: payload.eligible_stylesheet_paths,
        readable_stylesheet_paths: payload.eligible_stylesheet_paths,
        stylesheet_rule_count: 20,
        truncated: false,
        ranked_rule_count: 20,
        output_rule_count: 20,
        omitted_rule_count: 0,
        output_bytes: Buffer.byteLength(css, 'utf8'),
        output_sha256: createHash('sha256').update(css).digest('hex'),
    }));
    await fs.writeFile(`${outputPath}.payload.json`, JSON.stringify(payload));
    JS_WRAP);
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    config()->set('capell-frontend-optimizer.playwright.private_target_address', '127.0.0.1');
    putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN=http://127.0.0.1:80');
    SiteDomain::factory()->create(['domain' => 'worktree.example.invalid', 'scheme' => 'http', 'port' => 37660]);

    try {
        $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
            scope: OptimizationScope::Layout,
            context: ['layout' => 'private-port-target'],
            assetSets: [playwrightCriticalCssAssetSet()],
            urls: ['http://worktree.example.invalid:37660/'],
        ));
        $criticalCssPath = resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact);
    } finally {
        putenv('CAPELL_FRONTEND_OPTIMIZER_PRIVATE_REQUEST_ORIGIN');
    }

    $payload = json_decode((string) Storage::disk('local')->get($criticalCssPath . '.payload.json'), true, flags: JSON_THROW_ON_ERROR);
    $target = is_array($payload) && is_array($payload['targets'] ?? null) ? ($payload['targets'][0] ?? null) : null;
    throw_unless(is_array($target), RuntimeException::class, 'Expected a critical CSS payload target.');

    expect($target['host'] ?? null)->toBe('worktree.example.invalid')
        ->and($target['headers'] ?? null)->toMatchArray([
            'Host' => 'worktree.example.invalid:37660',
            'X-Forwarded-Host' => 'worktree.example.invalid:37660',
            'X-Forwarded-Proto' => 'http',
        ]);
});

function frontendOptimizerSupportNodeBinary(): string
{
    $candidates = array_filter([
        getenv('CAPELL_FRONTEND_OPTIMIZER_NODE') ?: null,
        '/opt/homebrew/bin/node',
        '/usr/local/bin/node',
        getenv('HOME') !== false ? getenv('HOME') . '/.nvm/versions/node/v22.18.0/bin/node' : null,
        'node',
    ]);

    foreach ($candidates as $candidate) {
        if ($candidate === 'node' || is_executable($candidate)) {
            return $candidate;
        }
    }

    return 'node';
}

function playwrightCriticalCssAssetSet(): FrontendAssetSet
{
    return FrontendAssetSet::make()->css(
        handle: 'hero',
        path: '/build/hero.css',
        loadingStrategy: AssetLoadingStrategy::Critical,
        slot: AssetSlot::AboveFold,
        criticalEligible: true,
    );
}

it('terminates a browser capture that exceeds its process timeout', function (): void {
    $scriptPath = storage_path('app/frontend-optimizer-test/timeout-fixture.mjs');
    File::ensureDirectoryExists(dirname($scriptPath));
    File::put($scriptPath, 'setTimeout(() => {}, 30000);');
    config()->set('capell-frontend-optimizer.playwright.script', $scriptPath);
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerSupportNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);

    app()->bind(FrontendOptimizerSettings::class, static function (): never {
        throw new RuntimeException('Settings unavailable for timeout fixture.');
    });
    config()->set('capell-frontend-optimizer.playwright.timeout', 1);
    config()->set('capell-frontend-optimizer.playwright.navigation_timeout', 1);
    SiteDomain::factory()->create(['domain' => '127.0.0.1', 'scheme' => 'http']);
    $artifact = PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => 'timeout-fixture'],
        assetSets: [],
        urls: ['http://127.0.0.1/'],
    ));

    expect(fn (): string => resolve(PlaywrightCriticalCssGenerator::class)->generate($artifact))
        ->toThrow(ProcessTimedOutException::class);
});

it('refuses registered site domains on internal addresses that PHP treats as public', function (string $address): void {
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', false);
    SiteDomain::factory()->create(['domain' => $address, 'scheme' => 'https']);

    expect(fn (): array => resolve(PlaywrightCriticalCssGenerator::class)->resolveSafeTarget('https://' . $address . '/'))
        ->toThrow(InvalidArgumentException::class, 'Critical CSS generation target is not allowed.');
})->with([
    'carrier-grade NAT' => '100.64.0.10',
    'benchmarking range' => '198.18.0.10',
]);
