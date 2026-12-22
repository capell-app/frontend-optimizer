<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

use Illuminate\Support\Sleep;
use JsonException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * One long-lived generator process that takes artifacts one at a time over
 * stdin, so a batch pays for Node, Playwright and Chromium once and the page's
 * cacheable responses are fetched once. The caller holds the generator lock
 * around each run; between runs the process captures nothing. It exits when
 * this object is released or after its own idle time, and is replaced after a
 * set number of runs so a browser's memory growth stays bounded.
 */
final class CriticalCssGeneratorWorker
{
    private ?Process $process = null;

    private ?InputStream $input = null;

    private ?string $identity = null;

    private string $buffer = '';

    private int $sequence = 0;

    private int $runsInProcess = 0;

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * @param  list<string>  $command  The generator command; `--worker` is appended.
     * @param  array<string, string>|null  $environment
     * @param  int  $recycleAfterRuns  Start a fresh process once this many runs have used the current one; 0 never recycles.
     *
     * @throws ProcessTimedOutException when the run outlasts its timeout; the process is stopped.
     */
    public function run(array $command, ?array $environment, string $payloadPath, string $outputPath, float $timeoutSeconds, int $recycleAfterRuns = 0): CriticalCssGeneratorWorkerResult
    {
        $process = $this->processFor($command, $environment, $recycleAfterRuns);
        $id = ++$this->sequence;
        $this->runsInProcess++;
        $deadline = microtime(true) + $timeoutSeconds;
        // A long-lived process keeps everything it printed; only this run's output matters.
        $process->clearErrorOutput();
        $this->input?->write(json_encode([
            'id' => $id,
            'payload' => $payloadPath,
            'output' => $outputPath,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");

        while (true) {
            $this->buffer .= $process->getIncrementalOutput();

            while (($newline = strpos($this->buffer, "\n")) !== false) {
                $line = substr($this->buffer, 0, $newline);
                $this->buffer = substr($this->buffer, $newline + 1);
                $reply = $this->decode($line);

                if ($reply === null || ($reply['id'] ?? null) !== $id) {
                    continue;
                }

                $result = CriticalCssGeneratorWorkerResult::fromReply($reply, $process->getErrorOutput());
                $process->clearOutput();
                $process->clearErrorOutput();

                return $result;
            }

            if (! $process->isRunning()) {
                $errorOutput = trim($process->getErrorOutput());
                $this->forget();

                return CriticalCssGeneratorWorkerResult::exited($errorOutput);
            }

            if (microtime(true) >= $deadline) {
                // The worker has no timeout of its own (it outlives each run), so the
                // exception would otherwise name an empty limit.
                $process->setTimeout($timeoutSeconds);
                $exception = new ProcessTimedOutException($process, ProcessTimedOutException::TYPE_GENERAL);
                $process->setTimeout(null);
                $this->stop();

                throw $exception;
            }

            Sleep::usleep(10_000);
        }
    }

    /**
     * A worker that idled out stays defunct until PHP asks after it. Asking is
     * what reaps it, so the queue calls this between jobs.
     */
    public function reap(): void
    {
        if ($this->process instanceof Process && ! $this->process->isRunning()) {
            $this->stop();
        }
    }

    public function stop(): void
    {
        $this->input?->close();

        if ($this->process?->isRunning() === true) {
            $this->process->stop(5);
        }

        $this->forget();
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $environment
     */
    private function processFor(array $command, ?array $environment, int $recycleAfterRuns): Process
    {
        $identity = hash('sha256', json_encode([$command, $environment], JSON_THROW_ON_ERROR));

        if (
            $this->process?->isRunning() === true
            && $this->identity === $identity
            && ($recycleAfterRuns < 1 || $this->runsInProcess < $recycleAfterRuns)
        ) {
            return $this->process;
        }

        $this->stop();
        $this->input = new InputStream;
        $this->process = new Process([...$command, '--worker'], env: $environment, input: $this->input, timeout: null);
        $this->process->start();

        $this->identity = $identity;

        return $this->process;
    }

    /** @return array<string, mixed>|null */
    private function decode(string $line): ?array
    {
        try {
            $reply = json_decode(trim($line), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($reply)) {
            return null;
        }

        /** @var array<string, mixed> $reply */
        return $reply;
    }

    private function forget(): void
    {
        $this->process = null;
        $this->input = null;
        $this->identity = null;
        $this->buffer = '';
        $this->runsInProcess = 0;
    }
}
