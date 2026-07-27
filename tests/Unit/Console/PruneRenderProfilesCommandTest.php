<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Illuminate\Support\Facades\Artisan;

it('reports noncanonical page URL profiles in the JSON prune summary', function (): void {
    $language = Language::factory()->create();
    $theme = Theme::factory()->create();
    $site = Site::factory()->language($language)->theme($theme)->create();
    SiteDomain::factory()->site($site)->language($language)->create([
        'default' => true,
        'domain' => 'example.test',
        'path' => null,
        'scheme' => 'https',
        'status' => true,
    ]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->create();
    PageUrl::factory()->site($site)->language($language)->page($page)->create([
        'status' => true,
        'type' => null,
        'url' => '/canonical',
    ]);
    $artifact = FrontendCriticalCssArtifact::query()->create([
        'critical_css_path' => 'capell/frontend-optimizer/critical-css/scanner-command-probe.css',
        'hash' => hash('sha256', 'scanner-command-probe-artifact'),
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => ['urls' => ['https://example.test/scanner-command-probe']],
        'status' => OptimizationStatus::Pending->value,
    ]);
    frontendOptimizerCommandPruneProfile(
        'canonical-command-profile',
        [
            'context' => [
                'page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()],
                'url' => 'https://example.test/canonical',
            ],
        ],
    );
    frontendOptimizerCommandPruneProfile(
        'scanner-command-profile',
        [
            'context' => [
                'page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()],
                'url' => 'https://example.test/scanner-command-probe',
            ],
        ],
        $artifact,
    );

    $exitCode = Artisan::call('capell:frontend-optimizer:prune-profiles', [
        '--dry-run' => true,
        '--json' => true,
    ]);
    /** @var array{matchedProfiles: int, matchedNonCanonicalProfiles: int, deletedNonCanonicalProfiles: int} $payload */
    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($payload)->toBeArray()
        ->and($payload['matchedProfiles'])->toBe(1)
        ->and($payload['matchedNonCanonicalProfiles'])->toBe(1)
        ->and($payload['deletedNonCanonicalProfiles'])->toBe(0);
});

/** @param array<string, mixed> $signature */
function frontendOptimizerCommandPruneProfile(
    string $hash,
    array $signature,
    ?FrontendCriticalCssArtifact $artifact = null,
): FrontendRenderProfile {
    $profile = FrontendRenderProfile::query()->create([
        'critical_css_artifact_id' => $artifact?->getKey(),
        'critical_css_path' => $artifact === null
            ? 'capell/frontend-optimizer/critical-css/' . $hash . '.css'
            : $artifact->critical_css_path,
        'hash' => hash('sha256', $hash),
        'label' => $hash,
        'manifest' => ['path' => 'capell/frontend-optimizer/manifests/' . $hash . '.json'],
        'scope' => OptimizationScope::PageUrl->value,
        'signature' => $signature,
        'status' => OptimizationStatus::Generated->value,
    ]);

    $profile->forceFill([
        'created_at' => now(),
        'updated_at' => now(),
    ])->save();

    return $profile;
}
