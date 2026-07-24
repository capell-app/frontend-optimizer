<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\ResolveCriticalCssUrlStatusesAction;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'database');
    config()->set('capell-frontend-optimizer.playwright.node_binary', frontendOptimizerStatusNodeBinary());
});

function frontendOptimizerStatusNodeBinary(): string
{
    foreach (['/opt/homebrew/bin/node', '/usr/local/bin/node', 'node'] as $candidate) {
        if ($candidate === 'node' || is_executable($candidate)) {
            return $candidate;
        }
    }

    return 'node';
}

/** @return array<string, mixed> */
function frontendOptimizerStatusSignature(string $url, int $maxBytes = 1000): array
{
    return [
        'assets' => [[
            'critical_eligible' => true,
            'kind' => 'css',
            'loading_strategy' => 'deferred',
            'path' => '/build/theme.css',
            'slot' => 'above_fold',
        ]],
        'critical_css' => ['enabled' => true, 'max_inline_css_bytes' => $maxBytes],
        'context' => ['url' => $url],
        'urls' => [$url],
    ];
}

function createFrontendOptimizerStatusArtifact(
    string $url,
    string $status,
    ?string $path = null,
    int $attempts = 0,
    int $maxBytes = 1000,
    string $hashSuffix = '',
): FrontendCriticalCssArtifact {
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => $path,
        'generation_attempts' => $attempts,
        'hash' => hash('sha256', $url . $hashSuffix),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => frontendOptimizerStatusSignature($url, $maxBytes),
        'status' => $status,
    ]);
    FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact->id,
        'critical_css_path' => $path,
        'hash' => hash('sha256', 'profile:' . $url . $hashSuffix),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => frontendOptimizerStatusSignature($url, $maxBytes),
        'status' => $status,
    ]);

    return $artifact;
}

function putFrontendOptimizerStatusCss(string $path, string $css, bool $validManifest = true): void
{
    Storage::disk('local')->put($path, $css);

    if (! $validManifest) {
        return;
    }

    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/theme.css'],
        'activated_stylesheet_paths' => ['/build/theme.css'],
        'readable_stylesheet_paths' => ['/build/theme.css'],
        'stylesheet_rule_count' => 10,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
}

it('reports per-url exists missing stale and oversize states with attempt evidence', function (): void {
    $validPath = 'capell/frontend-optimizer/critical-css/valid.css';
    $stalePath = 'capell/frontend-optimizer/critical-css/stale.css';
    $oversizePath = 'capell/frontend-optimizer/critical-css/oversize.css';
    putFrontendOptimizerStatusCss($validPath, str_repeat('.ready{display:block}', 16));
    putFrontendOptimizerStatusCss($stalePath, str_repeat('.stale{display:block}', 16), validManifest: false);
    putFrontendOptimizerStatusCss($oversizePath, str_repeat('.large{display:block}', 24));
    createFrontendOptimizerStatusArtifact('https://example.test/ready', OptimizationStatus::Generated->value, $validPath, attempts: 1);
    createFrontendOptimizerStatusArtifact('https://example.test/missing', OptimizationStatus::Failed->value, attempts: 3);
    createFrontendOptimizerStatusArtifact('https://example.test/stale', OptimizationStatus::Generated->value, $stalePath, attempts: 2);
    createFrontendOptimizerStatusArtifact('https://example.test/oversize', OptimizationStatus::Generated->value, $oversizePath, attempts: 4, maxBytes: 300);

    $this->artisan('capell:frontend-optimizer:status', ['--json' => true])
        ->expectsOutputToContain('"state": "exists"')
        ->expectsOutputToContain('"state": "missing"')
        ->expectsOutputToContain('"state": "stale"')
        ->expectsOutputToContain('"state": "oversize"')
        ->expectsOutputToContain('"attempts": 4')
        ->assertFailed();
});

it('requeues a due artifact once and keeps returning failure until generation completes', function (): void {
    Bus::fake();
    $artifact = createFrontendOptimizerStatusArtifact(
        'https://example.test/recover',
        OptimizationStatus::Failed->value,
        attempts: 1,
    );
    $artifact->forceFill(['next_generation_attempt_at' => now()->subMinute()])->save();

    $this->artisan('capell:frontend-optimizer:status', [
        '--repair' => true,
        '--json' => true,
    ])->expectsOutputToContain('"requeued": 1')->assertFailed();

    $artifact->refresh();
    expect($artifact->generation_attempts)->toBe(2)
        ->and($artifact->status)->toBe(OptimizationStatus::Queued->value)
        ->and($artifact->next_generation_attempt_at)->toBeNull();
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);

    $this->artisan('capell:frontend-optimizer:status', ['--repair' => true, '--json' => true])
        ->expectsOutputToContain('"requeued": 0')
        ->assertFailed();
    Bus::assertDispatchedTimes(GenerateCriticalCssJob::class, 1);
});

it('returns success when every enrolled public url has a valid bounded artifact', function (): void {
    $path = 'capell/frontend-optimizer/critical-css/ready.css';
    putFrontendOptimizerStatusCss($path, str_repeat('.ready{display:block}', 16));
    createFrontendOptimizerStatusArtifact('https://example.test/ready', OptimizationStatus::Generated->value, $path, attempts: 1);

    $this->artisan('capell:frontend-optimizer:status', ['--json' => true])
        ->expectsOutputToContain('"status": "passed"')
        ->assertSuccessful();
});

it('selects the most recently reactivated profile when a url returns to an earlier signature', function (): void {
    $url = 'https://example.test/rollback';
    $artifactA = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 1, hashSuffix: 'a');
    createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 2, hashSuffix: 'b');
    $profileA = $artifactA->renderProfiles()->firstOrFail();
    $profileA->forceFill(['last_selected_at' => now()->addSecond()])->saveQuietly();

    $status = ResolveCriticalCssUrlStatusesAction::run()->sole();

    expect($status->artifactId)->toBe($artifactA->id)
        ->and($status->attempts)->toBe(1);
});

it('does not keep urls that only belong to an historical profile selection', function (): void {
    $url = 'https://example.test/current';
    $historicalArtifact = createFrontendOptimizerStatusArtifact(
        $url,
        OptimizationStatus::Failed->value,
        attempts: 1,
        hashSuffix: 'historical',
    );
    $historicalArtifact->forceFill([
        'signature' => [
            ...$historicalArtifact->signature,
            'urls' => [$url, 'https://example.test/retired'],
        ],
    ])->saveQuietly();
    createFrontendOptimizerStatusArtifact(
        $url,
        OptimizationStatus::Failed->value,
        attempts: 2,
        hashSuffix: 'current',
    );

    $statuses = ResolveCriticalCssUrlStatusesAction::run();

    expect($statuses)->toHaveCount(1)
        ->and($statuses->sole()->url)->toBe($url)
        ->and($statuses->sole()->attempts)->toBe(2);
});

it('does not enroll urls that explicitly disable critical css generation', function (): void {
    $url = 'https://example.test/opted-out';
    createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Failed->value, attempts: 2, hashSuffix: 'old');
    $artifact = createFrontendOptimizerStatusArtifact($url, OptimizationStatus::Pending->value, hashSuffix: 'disabled');
    $context = $artifact->signature['context'] ?? [];
    $signature = [
        ...$artifact->signature,
        'context' => [
            ...(is_array($context) ? $context : []),
            'meta' => ['frontend_optimizer' => ['disable_critical_css' => true]],
        ],
    ];
    $artifact->forceFill(['signature' => $signature])->save();
    $artifact->renderProfiles()->update([
        'last_selected_at' => now()->addSecond(),
        'signature' => $signature,
    ]);

    expect(ResolveCriticalCssUrlStatusesAction::run())->toBeEmpty();
});
