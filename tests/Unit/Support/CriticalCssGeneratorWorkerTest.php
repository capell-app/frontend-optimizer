<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\FrontendOptimizer\Actions\PersistCriticalCssArtifactAction;
use Capell\FrontendOptimizer\Actions\ResolveCriticalCssArtifactAction;
use Capell\FrontendOptimizer\Contracts\CriticalCssGenerator;
use Capell\FrontendOptimizer\Enums\AssetLoadingStrategy;
use Capell\FrontendOptimizer\Enums\AssetSlot;
use Capell\FrontendOptimizer\Enums\OptimizationScope;
use Capell\FrontendOptimizer\Exceptions\UnreachableCriticalCssTargetException;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Capell\FrontendOptimizer\Support\CriticalCssGeneratorWorker;
use Capell\FrontendOptimizer\Support\CriticalCssGeneratorWorkerResult;
use Capell\FrontendOptimizer\Support\FrontendAssetSet;
use Capell\FrontendOptimizer\Support\PlaywrightCriticalCssGenerator;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * A stand-in for the bundled generator. It answers the worker protocol, or a
 * single run when it is not given --worker, writes a valid artifact, and logs
 * each run as "<mode> <pid>". A file named after the next run's outcome
 * ("exit" or "unreachable") in its directory makes that run end that way once;
 * the text in an "exit" file is written to stderr first. With
 * CAPELL_FRONTEND_OPTIMIZER_WORKER_IDLE_SECONDS set (as the generator sets it) it
 * exits once it has had no job for that long, as the bundled worker does.
 */
function criticalCssWorkerFixture(): string
{
    $directory = storage_path('app/frontend-optimizer-test/worker');
    File::deleteDirectory($directory);
    File::ensureDirectoryExists($directory);
    $scriptPath = $directory . '/fake-generator.mjs';
    File::put($scriptPath, <<<'JS_WRAP'
    import fs from 'node:fs';
    import readline from 'node:readline';
    import { createHash } from 'node:crypto';

    const directory = new URL('.', import.meta.url).pathname;
    const log = (line) => fs.appendFileSync(`${directory}runs.log`, `${line} ${process.pid}\n`);
    const once = (name) => {
        try {
            fs.unlinkSync(`${directory}${name}`);

            return true;
        } catch {
            return false;
        }
    };
    const write = (payloadPath, outputPath) => {
        const payload = JSON.parse(fs.readFileSync(payloadPath, 'utf8'));
        const css = '.hero { display: grid; }\n'.repeat(20);
        fs.mkdirSync(new URL('.', `file://${outputPath}`).pathname, { recursive: true });
        fs.writeFileSync(outputPath, css);
        fs.writeFileSync(`${outputPath}.json`, JSON.stringify({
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
    };
    const args = process.argv.slice(3);

    if (args[0] !== '--worker') {
        log('single');
        write(args[0], args[1]);
    } else {
        const idleMilliseconds = Number(process.env.CAPELL_FRONTEND_OPTIMIZER_WORKER_IDLE_SECONDS ?? 0) * 1000;
        let idleTimer = null;
        const armIdleTimer = () => {
            clearTimeout(idleTimer);

            if (idleMilliseconds > 0) {
                idleTimer = setTimeout(() => process.stdin.destroy(), idleMilliseconds);
            }
        };

        armIdleTimer();

        for await (const line of readline.createInterface({ input: process.stdin })) {
            const job = JSON.parse(line);

            clearTimeout(idleTimer);

            if (fs.existsSync(`${directory}exit`)) {
                const message = fs.readFileSync(`${directory}exit`, 'utf8');
                once('exit');
                log('exit');
                fs.writeSync(2, message);
                process.kill(process.pid, 'SIGKILL');
            }

            if (once('hang')) {
                log('hang');
                await new Promise(() => setInterval(() => {}, 1000));
            }

            if (once('unreachable')) {
                log('unreachable');
                process.stdout.write(`${JSON.stringify({ id: job.id, status: 'unreachable', message: 'Target returned 404.' })}\n`);

                continue;
            }

            log(`worker ${process.env.CAPELL_WORKER_FIXTURE_LABEL ?? ''}`.trim());
            write(job.payload, job.output);
            process.stdout.write(`${JSON.stringify({ id: job.id, status: 'ok' })}\n`);
            armIdleTimer();
        }
    }
    JS_WRAP);

    return $scriptPath;
}

function criticalCssWorkerNodeBinary(): string
{
    foreach (array_filter([getenv('CAPELL_FRONTEND_OPTIMIZER_NODE') ?: null, '/opt/homebrew/bin/node', '/usr/local/bin/node', '/usr/bin/node']) as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }

    return 'node';
}

/** @return list<array{0: string, 1: string}> mode and pid of each run, in order */
function criticalCssWorkerRuns(): array
{
    $log = storage_path('app/frontend-optimizer-test/worker/runs.log');

    if (! File::exists($log)) {
        return [];
    }

    return array_map(
        static function (string $line): array {
            $parts = explode(' ', $line);

            return [implode(' ', array_slice($parts, 0, -1)), end($parts)];
        },
        array_values(array_filter(explode("\n", File::get($log)))),
    );
}

/**
 * Points the generator at the bundled script while running the fixture in its
 * place, so the worker path is taken exactly as it is in production.
 */
function useBundledGeneratorWithFixture(string $fixturePath): void
{
    $wrapper = dirname($fixturePath) . '/node';
    // Runtime probes (node --version and the like) reach the real binary.
    File::put($wrapper, sprintf(
        "#!/bin/sh\ncase \"\$1\" in\n  *generate-critical-css.mjs) exec %1\$s %2\$s \"\$@\" ;;\n  *) exec %1\$s \"\$@\" ;;\nesac\n",
        escapeshellarg(criticalCssWorkerNodeBinary()),
        escapeshellarg($fixturePath),
    ));
    chmod($wrapper, 0755);
    config()->set('capell-frontend-optimizer.playwright.script');
    config()->set('capell-frontend-optimizer.playwright.node_binary', $wrapper);
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
}

function criticalCssWorkerArtifact(string $layout): FrontendCriticalCssArtifact
{
    return PersistCriticalCssArtifactAction::run(ResolveCriticalCssArtifactAction::run(
        scope: OptimizationScope::Layout,
        context: ['layout' => $layout],
        assetSets: [FrontendAssetSet::make()->css(
            handle: 'hero',
            path: '/build/hero.css',
            loadingStrategy: AssetLoadingStrategy::Critical,
            slot: AssetSlot::AboveFold,
            criticalEligible: true,
        )],
        urls: ['http://127.0.0.1'],
    ));
}

beforeEach(function (): void {
    SiteDomain::factory()->create(['domain' => '127.0.0.1', 'scheme' => 'http']);
});

it('generates consecutive artifacts in one generator process', function (): void {
    useBundledGeneratorWithFixture(criticalCssWorkerFixture());
    $generator = resolve(PlaywrightCriticalCssGenerator::class);

    $first = $generator->generate(criticalCssWorkerArtifact('first'));
    $second = $generator->generate(criticalCssWorkerArtifact('second'));
    $runs = criticalCssWorkerRuns();

    expect($first)->not->toBe($second)
        ->and(array_column($runs, 0))->toBe(['worker', 'worker'])
        ->and($runs[0][1])->toBe($runs[1][1]);
});

it('finishes the artifact in a single run when the worker ends without answering', function (): void {
    $fixture = criticalCssWorkerFixture();
    useBundledGeneratorWithFixture($fixture);
    File::put(dirname($fixture) . '/exit', '');

    $path = resolve(PlaywrightCriticalCssGenerator::class)->generate(criticalCssWorkerArtifact('exits'));

    expect($path)->toEndWith('.css')
        ->and(array_column(criticalCssWorkerRuns(), 0))->toBe(['exit', 'single']);
});

it('treats an unreachable reply from the worker as a terminal failure', function (): void {
    $fixture = criticalCssWorkerFixture();
    useBundledGeneratorWithFixture($fixture);
    File::put(dirname($fixture) . '/unreachable', '');
    $generator = resolve(PlaywrightCriticalCssGenerator::class);

    expect(fn (): string => $generator->generate(criticalCssWorkerArtifact('unreachable')))
        ->toThrow(UnreachableCriticalCssTargetException::class, 'Target returned 404.');

    $generator->generate(criticalCssWorkerArtifact('after-unreachable'));
    $runs = criticalCssWorkerRuns();

    expect(array_column($runs, 0))->toBe(['unreachable', 'worker'])
        ->and($runs[0][1])->toBe($runs[1][1]);
});

it('runs the bundled generator once per artifact when the worker is turned off', function (): void {
    useBundledGeneratorWithFixture(criticalCssWorkerFixture());
    config()->set('capell-frontend-optimizer.playwright.reuse_worker', false);
    $generator = resolve(PlaywrightCriticalCssGenerator::class);

    $generator->generate(criticalCssWorkerArtifact('first'));
    $generator->generate(criticalCssWorkerArtifact('second'));

    expect(array_column(criticalCssWorkerRuns(), 0))->toBe(['single', 'single']);
});

it('never sends a custom generator script the worker flag', function (): void {
    $fixture = criticalCssWorkerFixture();
    config()->set('capell-frontend-optimizer.playwright.script', $fixture);
    config()->set('capell-frontend-optimizer.playwright.node_binary', criticalCssWorkerNodeBinary());
    config()->set('capell-frontend-optimizer.playwright.allow_private_network_targets', true);
    // The fixture reads its arguments from the third position, as the wrapper supplies them.
    File::put($fixture, str_replace('process.argv.slice(3)', 'process.argv.slice(2)', File::get($fixture)));

    resolve(PlaywrightCriticalCssGenerator::class)->generate(criticalCssWorkerArtifact('custom'));

    expect(array_column(criticalCssWorkerRuns(), 0))->toBe(['single']);
});

it('stops a worker run that outlasts its timeout and starts afresh next time', function (): void {
    $fixture = criticalCssWorkerFixture();
    File::put(dirname($fixture) . '/hang', '');
    $node = criticalCssWorkerNodeBinary();
    $worker = new CriticalCssGeneratorWorker;
    $payload = storage_path('app/frontend-optimizer-test/worker/payload.json');
    File::put($payload, json_encode(['eligible_stylesheet_paths' => []], JSON_THROW_ON_ERROR));
    $output = storage_path('app/frontend-optimizer-test/worker/out.css');

    expect(fn (): CriticalCssGeneratorWorkerResult => $worker->run([$node, $fixture, 'bundled'], null, $payload, $output, 0.5))
        ->toThrow(ProcessTimedOutException::class);

    $result = $worker->run([$node, $fixture, 'bundled'], null, $payload, $output, 10);
    $runs = criticalCssWorkerRuns();

    expect($result->successful)->toBeTrue()
        ->and(array_column($runs, 0))->toBe(['hang', 'worker'])
        ->and($runs[0][1])->not->toBe($runs[1][1]);
});

it('starts a new worker when the environment changes', function (): void {
    $fixture = criticalCssWorkerFixture();
    $node = criticalCssWorkerNodeBinary();
    $worker = new CriticalCssGeneratorWorker;
    $payload = storage_path('app/frontend-optimizer-test/worker/payload.json');
    File::put($payload, json_encode(['eligible_stylesheet_paths' => []], JSON_THROW_ON_ERROR));
    $output = storage_path('app/frontend-optimizer-test/worker/out.css');

    $worker->run([$node, $fixture, 'bundled'], ['CAPELL_WORKER_FIXTURE_LABEL' => 'a'], $payload, $output, 10);
    $worker->run([$node, $fixture, 'bundled'], ['CAPELL_WORKER_FIXTURE_LABEL' => 'a'], $payload, $output, 10);
    $worker->run([$node, $fixture, 'bundled'], ['CAPELL_WORKER_FIXTURE_LABEL' => 'b'], $payload, $output, 10);
    $worker->stop();

    $runs = criticalCssWorkerRuns();

    expect(array_column($runs, 0))->toBe(['worker a', 'worker a', 'worker b'])
        ->and($runs[0][1])->toBe($runs[1][1])
        ->and($runs[1][1])->not->toBe($runs[2][1]);
});

it('logs why the worker ended once, then finishes the artifact in a single run', function (): void {
    $fixture = criticalCssWorkerFixture();
    useBundledGeneratorWithFixture($fixture);
    File::put(dirname($fixture) . '/exit', 'Chromium crashed: out of memory');
    $log = Log::spy();

    resolve(PlaywrightCriticalCssGenerator::class)->generate(criticalCssWorkerArtifact('logged'));

    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'worker ended') && $context === ['reason' => 'Chromium crashed: out of memory'],
    );
});

it('says the worker gave no reason when it ended without output', function (): void {
    $fixture = criticalCssWorkerFixture();
    useBundledGeneratorWithFixture($fixture);
    File::put(dirname($fixture) . '/exit', '');
    $log = Log::spy();

    resolve(PlaywrightCriticalCssGenerator::class)->generate(criticalCssWorkerArtifact('silent'));

    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'worker ended') && $context === ['reason' => 'It printed nothing.'],
    );
});

/** The state letters ps reports for a process, or an empty string once it has been reaped. */
function criticalCssWorkerProcessState(string $pid): string
{
    return trim((string) shell_exec(sprintf('ps -o stat= -p %d 2>/dev/null', (int) $pid)));
}

function waitForCriticalCssWorkerProcessState(string $pid, callable $reached): string
{
    $state = criticalCssWorkerProcessState($pid);

    for ($attempt = 0; $attempt < 100 && ! $reached($state); $attempt++) {
        Sleep::usleep(50_000);
        $state = criticalCssWorkerProcessState($pid);
    }

    return $state;
}

it('reaps a worker that idled out when the queue worker loops', function (): void {
    useBundledGeneratorWithFixture(criticalCssWorkerFixture());
    config()->set('capell-frontend-optimizer.playwright.worker_idle_seconds', 1);
    // A host that ignores SIGCHLD reaps children itself and never shows the defect.
    pcntl_signal(SIGCHLD, SIG_DFL);

    resolve(CriticalCssGenerator::class)->generate(criticalCssWorkerArtifact('idles'));
    $pid = criticalCssWorkerRuns()[0][1];

    // The idle exit leaves a defunct process until PHP asks after it.
    expect(waitForCriticalCssWorkerProcessState($pid, fn (string $state): bool => str_starts_with($state, 'Z')))->toStartWith('Z');

    event(new Looping('database', 'default'));

    expect(waitForCriticalCssWorkerProcessState($pid, fn (string $state): bool => $state === ''))->toBe('');
});

it('leaves a running worker alone when the queue worker loops', function (): void {
    useBundledGeneratorWithFixture(criticalCssWorkerFixture());
    $generator = resolve(CriticalCssGenerator::class);

    $generator->generate(criticalCssWorkerArtifact('first'));
    event(new Looping('database', 'default'));
    $generator->generate(criticalCssWorkerArtifact('second'));
    $runs = criticalCssWorkerRuns();

    expect(array_column($runs, 0))->toBe(['worker', 'worker'])
        ->and($runs[0][1])->toBe($runs[1][1]);
});

it('does not build a generator just because the queue worker loops', function (): void {
    event(new Looping('database', 'default'));

    expect(app()->resolved(CriticalCssGenerator::class))->toBeFalse();
});

it('starts a fresh worker after the configured number of jobs to cap its memory', function (): void {
    useBundledGeneratorWithFixture(criticalCssWorkerFixture());
    config()->set('capell-frontend-optimizer.playwright.worker_max_jobs', 2);
    $generator = resolve(PlaywrightCriticalCssGenerator::class);

    foreach (['one', 'two', 'three', 'four', 'five'] as $layout) {
        $generator->generate(criticalCssWorkerArtifact($layout));
    }

    $pids = array_column(criticalCssWorkerRuns(), 1);

    expect($pids[0])->toBe($pids[1])
        ->and($pids[2])->not->toBe($pids[1])
        ->and($pids[2])->toBe($pids[3])
        ->and($pids[4])->not->toBe($pids[3]);
});

it('keeps one worker for any number of jobs when recycling is turned off', function (): void {
    useBundledGeneratorWithFixture(criticalCssWorkerFixture());
    config()->set('capell-frontend-optimizer.playwright.worker_max_jobs', 0);
    $generator = resolve(PlaywrightCriticalCssGenerator::class);

    foreach (['one', 'two', 'three'] as $layout) {
        $generator->generate(criticalCssWorkerArtifact($layout));
    }

    expect(array_unique(array_column(criticalCssWorkerRuns(), 1)))->toHaveCount(1);
});

it('names the time limit when a worker run outlasts it', function (): void {
    $fixture = criticalCssWorkerFixture();
    File::put(dirname($fixture) . '/hang', '');
    $worker = new CriticalCssGeneratorWorker;
    $payload = storage_path('app/frontend-optimizer-test/worker/payload.json');
    File::put($payload, json_encode(['eligible_stylesheet_paths' => []], JSON_THROW_ON_ERROR));

    expect(fn (): CriticalCssGeneratorWorkerResult => $worker->run([criticalCssWorkerNodeBinary(), $fixture, 'bundled'], null, $payload, dirname($payload) . '/out.css', 0.5))
        ->toThrow(ProcessTimedOutException::class, 'exceeded the timeout of 0.5 seconds');
});
