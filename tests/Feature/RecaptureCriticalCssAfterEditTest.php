<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\FrontendOptimizer\Actions\GenerateCriticalCssAction;
use Capell\FrontendOptimizer\Actions\PrepareRenderProfileAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactStateAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Enums\OptimizationStatus;
use Capell\FrontendOptimizer\Jobs\GenerateCriticalCssJob;
use Capell\FrontendOptimizer\Jobs\RecaptureEditedCriticalCssJob;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Settings\FrontendOptimizerSettings;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Capell\FrontendOptimizer\Support\CriticalCssSettings;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\QueueFake;

// Catches: a page that keeps the first-screen styles of how it looked before somebody redesigned it.
beforeEach(function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'database');
    // Each test starts its own once the first capture is made.
    Queue::fake();
    $this->travelTo(now()->startOfSecond());
});

/** @return array{page: Page, layout: Layout, theme: Theme, translation: Translation} */
function recaptureRecords(): array
{
    $theme = Theme::factory()->create();
    $domain = SiteDomain::factory()->default()->create(['scheme' => 'https', 'domain' => 'recapture.test', 'path' => null]);
    $site = Site::query()->findOrFail($domain->site_id);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($domain->language)->create();
    PageUrl::factory()->site($site)->language($domain->language)->page($page)->create(['status' => true, 'type' => null, 'url' => '/edited']);

    return ['page' => $page, 'layout' => $layout, 'theme' => $theme, 'translation' => $page->translations()->firstOrFail()];
}

/**
 * The styles of one page, captured and in use.
 *
 * @param  array{page: Page, layout: Layout, theme: Theme, translation: Translation}  $records
 */
function recaptureCapturedStyles(array $records, OptimizationScope $scope = OptimizationScope::PageUrl, string $url = 'https://recapture.test/edited'): FrontendCriticalCssArtifact
{
    $page = $records['page'];
    $context = [
        'site' => ['id' => $page->site_id],
        'theme' => ['id' => $records['theme']->getKey()],
        ...($scope === OptimizationScope::Site ? ['critical_css_coverage' => [[
            'layout_id' => $records['layout']->getKey(), 'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), 'url' => $url,
        ]]] : ['layout' => ['id' => $records['layout']->getKey()]]),
        ...($scope === OptimizationScope::PageUrl ? ['page' => ['id' => $page->getKey(), 'type' => $page->getMorphClass()], 'url' => $url] : []),
    ];
    $profile = PrepareRenderProfileAction::run(
        scope: $scope,
        context: $context,
        assetSets: [FrontendAssetSet::make()->css('site', '/build/site.css', AssetLoadingStrategy::Critical, criticalEligible: true)],
        url: $url,
    );
    $artifact = $profile->criticalCssArtifact;
    throw_unless($artifact instanceof FrontendCriticalCssArtifact, RuntimeException::class, 'The profile needs an artifact.');

    recaptureFinish($artifact);

    return $artifact;
}

/** What a finished capture leaves behind. */
function recaptureFinish(FrontendCriticalCssArtifact $artifact, string $rule = '.hero{color:red}'): void
{
    $css = $rule . str_repeat('/* captured */', 20);
    $path = 'capell/frontend-optimizer/critical-css/' . $artifact->hash . '.css';
    Storage::disk('local')->put($path, $css);
    Storage::disk('local')->put($path . '.json', json_encode([
        'expected_stylesheet_paths' => ['/build/site.css'],
        'activated_stylesheet_paths' => ['/build/site.css'],
        'readable_stylesheet_paths' => ['/build/site.css'],
        'stylesheet_rule_count' => 1,
        'output_bytes' => strlen($css),
        'output_sha256' => hash('sha256', $css),
    ], JSON_THROW_ON_ERROR));
    $artifact->refresh()->forceFill([
        'critical_css_path' => $path, 'generated_at' => now(), 'generation_attempts' => 0, 'status' => OptimizationStatus::Generated->value,
    ])->save();
}

function recaptureEdit(Model $record): void
{
    match (true) {
        $record instanceof Translation => $record->update(['title' => 'Another title ' . uniqid()]),
        default => $record->update(['name' => 'Another name ' . uniqid()]),
    };
}

/**
 * @template TJob of object
 *
 * @param  class-string<TJob>  $type
 * @return Collection<int, TJob>
 */
function recapturePushed(string $type): Collection
{
    $queue = Queue::getFacadeRoot();
    throw_unless($queue instanceof QueueFake, RuntimeException::class, 'The queue is not a fake.');

    return $queue->pushed($type)->filter(static fn (mixed $job): bool => $job instanceof $type)->values();
}

/** Runs what an edit left waiting, as a worker does once its time has come. */
function recaptureRunWaiting(): void
{
    Date::setTestNow(now()->addMinutes(10));

    foreach (recapturePushed(RecaptureEditedCriticalCssJob::class) as $job) {
        // A worker gives the lock back before it starts the job.
        new UniqueLock(Cache::store())->release($job);
        $job->handle();
    }
}

it('captures a page again after its page, words, layout or theme were edited', function (string $edited, OptimizationScope $scope): void {
    $records = recaptureRecords();
    $artifact = recaptureCapturedStyles($records, $scope);
    Queue::fake();
    $this->travel(1)->hour();

    recaptureEdit($records[$edited]);
    Queue::assertPushed(RecaptureEditedCriticalCssJob::class, static fn (RecaptureEditedCriticalCssJob $job): bool => $job->delay === 600);
    Queue::assertNotPushed(GenerateCriticalCssJob::class);

    recaptureRunWaiting();

    Queue::assertPushed(GenerateCriticalCssJob::class, static fn (GenerateCriticalCssJob $job): bool => $job->criticalCssArtifactId === $artifact->id);
    // Visitors keep the styles there are until the new ones are made.
    expect(ResolveCriticalCssArtifactStateAction::run($artifact->refresh()->critical_css_path, $artifact->status, $artifact->signature)->state->isDeliverable())->toBeTrue();
})->with(['page', 'translation', 'layout', 'theme'])->with([OptimizationScope::PageUrl, OptimizationScope::Layout, OptimizationScope::Site]);

it('gives the page the styles of its new look, also when another capture was running first', function (): void {
    $records = recaptureRecords();
    $artifact = recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();
    recaptureEdit($records['page']);
    recaptureRunWaiting();
    app()->instance(CriticalCssGenerator::class, new class implements CriticalCssGenerator
    {
        public function generate(FrontendCriticalCssArtifact $artifact): string
        {
            recaptureFinish($artifact, '.hero{color:blue}');

            return (string) $artifact->critical_css_path;
        }
    });
    $capture = static function (): void {
        $job = recapturePushed(GenerateCriticalCssJob::class)->last();
        throw_unless($job instanceof GenerateCriticalCssJob, RuntimeException::class, 'No capture was queued.');
        app()->call([$job, 'handle']);
    };
    $otherCapture = Cache::lock(GenerateCriticalCssAction::GENERATOR_SLOT_LOCK, 60);
    $otherCapture->get();

    $capture();
    expect(Storage::disk('local')->get((string) $artifact->refresh()->critical_css_path))->toContain('red');

    $otherCapture->release();
    $capture();
    expect(Storage::disk('local')->get((string) $artifact->refresh()->critical_css_path))->toContain('blue');
});

it('makes one capture of many edits within ten minutes', function (): void {
    $records = recaptureRecords();
    recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();

    foreach (['page', 'translation', 'layout', 'page', 'theme', 'translation'] as $edited) {
        recaptureEdit($records[$edited]);
        $this->travel(1)->minutes();
    }

    recaptureRunWaiting();

    expect(recapturePushed(GenerateCriticalCssJob::class))->toHaveCount(1);
});

it('does not capture again what was captured after the edit', function (): void {
    $records = recaptureRecords();
    $artifact = recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();
    recaptureEdit($records['layout']);
    $this->travel(5)->minutes();
    recaptureFinish($artifact);

    recaptureRunWaiting();

    Queue::assertNotPushed(GenerateCriticalCssJob::class);
});

it('leaves the pages alone that an edit does not touch', function (): void {
    $records = recaptureRecords();
    $other = ['page' => Page::factory()->create(), 'layout' => Layout::factory()->create(), 'theme' => Theme::factory()->create(), 'translation' => $records['translation']];
    $untouched = recaptureCapturedStyles($other, url: 'https://recapture.test/other');
    recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();

    foreach (['page', 'layout', 'theme'] as $edited) {
        recaptureEdit($records[$edited]);
    }

    recaptureRunWaiting();

    Queue::assertPushed(GenerateCriticalCssJob::class);
    Queue::assertNotPushed(GenerateCriticalCssJob::class, static fn (GenerateCriticalCssJob $job): bool => $job->criticalCssArtifactId === $untouched->id);
});

it('does nothing after an edit where the owner does not want it', function (string $switch): void {
    $records = recaptureRecords();
    recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();
    FrontendOptimizerSettings::fake([...get_class_vars(FrontendOptimizerSettings::class), $switch => false]);

    recaptureEdit($records['page']);

    Queue::assertNotPushed(RecaptureEditedCriticalCssJob::class);
})->with(['recapture_after_edits', 'automatic_generation', 'enable_critical_css']);

it('does not capture again for a save that changed nothing but its time', function (): void {
    $records = recaptureRecords();
    recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();

    $records['page']->touch();

    Queue::assertNotPushed(RecaptureEditedCriticalCssJob::class);
});

it('waits with the capture while a deployment has paused it', function (): void {
    $records = recaptureRecords();
    recaptureCapturedStyles($records);
    Queue::fake();
    $this->travel(1)->hour();
    recaptureEdit($records['page']);
    Cache::put(CriticalCssGenerationPause::CACHE_KEY, 'deployment', now()->addHour());

    recaptureRunWaiting();

    Queue::assertNotPushed(GenerateCriticalCssJob::class);
    Queue::assertPushed(RecaptureEditedCriticalCssJob::class, 2);
    expect(FrontendRenderProfile::query()->sole()->criticalCssArtifact?->status)->toBe(OptimizationStatus::Generated->value);
});

it('tells the log which record kept its old styles when a capture cannot be started', function (): void {
    $page = recaptureRecords()['page'];
    $log = Log::spy();
    $queue = new SyncQueue;
    $queue->setContainer(app());
    $queue->setConnectionName('sync');

    app()->bind(CriticalCssSettings::class, static fn (): never => throw new RuntimeException('The settings cannot be read.'));

    expect(fn () => $queue->bulk([new RecaptureEditedCriticalCssJob($page->getMorphClass(), $page->id)->beforeCommit()]))->toThrow(RuntimeException::class);

    $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => ($context['model_id'] ?? null) === $page->getKey()
        && ($context['exception_message'] ?? null) === 'The settings cannot be read.')->once();
});
