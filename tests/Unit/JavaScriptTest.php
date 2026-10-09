<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('passes the frontend optimizer JavaScript tests', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $testFiles = glob($packageRoot . '/tests/JavaScript/*.test.mjs');

    if ($testFiles === false || $testFiles === []) {
        throw new RuntimeException('No frontend optimizer JavaScript tests matched tests/JavaScript/*.test.mjs.');
    }

    $node = (new ExecutableFinder)->find('node');

    if ($node === null) {
        $this->markTestSkipped('Node.js is unavailable; frontend optimizer JavaScript tests require node on PATH.');
    }

    $process = new Process([$node, '--test', ...$testFiles], $packageRoot);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput());
});
