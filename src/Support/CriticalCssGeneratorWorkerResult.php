<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Support;

/** How one run in the generator worker ended. */
final readonly class CriticalCssGeneratorWorkerResult
{
    private function __construct(
        public bool $successful,
        public bool $unreachable,
        public bool $workerExited,
        public string $message,
    ) {}

    /** @param array<string, mixed> $reply */
    public static function fromReply(array $reply, string $errorOutput): self
    {
        $status = $reply['status'] ?? null;
        $message = is_string($reply['message'] ?? null) ? $reply['message'] : '';

        return new self(
            successful: $status === 'ok',
            unreachable: $status === 'unreachable',
            workerExited: false,
            message: trim($message !== '' ? $message : $errorOutput),
        );
    }

    /** The process ended without answering, so the run never finished. */
    public static function exited(string $errorOutput): self
    {
        return new self(
            successful: false,
            unreachable: false,
            workerExited: true,
            message: $errorOutput,
        );
    }
}
