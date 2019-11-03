<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Console\Commands;

use Capell\FrontendOptimizer\Actions\ResumeCriticalCssGenerationAction;
use Illuminate\Console\Command;

final class ResumeCriticalCssGenerationCommand extends Command
{
    protected $signature = 'capell:frontend-optimizer:resume-generation
        {--token= : Required owner token used to pause generation}';

    protected $description = 'Resume queued critical CSS generation when the pause belongs to this token.';

    public function handle(): int
    {
        $token = $this->option('token');

        if (! is_string($token) || trim($token) === '') {
            $this->components->error((string) __('capell-frontend-optimizer::commands.generation_pause.token_required'));

            return self::INVALID;
        }

        $resumed = ResumeCriticalCssGenerationAction::run($token);
        $this->components->info($resumed
            ? (string) __('capell-frontend-optimizer::commands.generation_pause.resumed')
            : (string) __('capell-frontend-optimizer::commands.generation_pause.unchanged'));

        return self::SUCCESS;
    }
}
