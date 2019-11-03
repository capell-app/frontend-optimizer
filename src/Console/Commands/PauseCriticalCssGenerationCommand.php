<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Console\Commands;

use Capell\FrontendOptimizer\Actions\PauseCriticalCssGenerationAction;
use Capell\FrontendOptimizer\Support\CriticalCssGenerationPause;
use Illuminate\Console\Command;

final class PauseCriticalCssGenerationCommand extends Command
{
    protected $signature = 'capell:frontend-optimizer:pause-generation
        {--seconds= : Required pause TTL in seconds (1-86400)}
        {--token= : Required owner token for resuming generation}';

    protected $description = 'Temporarily pause queued critical CSS generation.';

    public function handle(): int
    {
        $seconds = filter_var($this->option('seconds'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => CriticalCssGenerationPause::MAX_SECONDS],
        ]);
        $token = $this->option('token');

        if (! is_int($seconds) || ! is_string($token) || trim($token) === '') {
            $this->components->error((string) __('capell-frontend-optimizer::commands.generation_pause.invalid_options'));

            return self::INVALID;
        }

        if (! PauseCriticalCssGenerationAction::run($seconds, $token)) {
            $this->components->error((string) __('capell-frontend-optimizer::commands.generation_pause.not_acquired'));

            return self::FAILURE;
        }

        $this->components->info((string) __('capell-frontend-optimizer::commands.generation_pause.paused', ['seconds' => $seconds]));

        return self::SUCCESS;
    }
}
