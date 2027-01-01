<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Console\Commands;

use Capell\FrontendOptimizer\Actions\GenerateCriticalCssArtifactsAction;
use Capell\FrontendOptimizer\Models\FrontendCriticalCssArtifact;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class GenerateCriticalCssArtifactsCommand extends Command
{
    protected $signature = 'capell:frontend-optimizer:generate-critical-css
        {--artifact=* : Artifact ID or hash to generate or verify}
        {--all : Select every critical CSS artifact}
        {--verify : Verify selected artifacts without generating them}
        {--force : Generate selected artifacts again, even when their files are valid}
        {--json : Output the result as JSON}';

    protected $description = 'Generate or verify Frontend Optimiser critical CSS artifacts synchronously.';

    public function handle(): int
    {
        $artifactOption = $this->option('artifact');
        $identifiers = collect(is_array($artifactOption) ? $artifactOption : [])
            ->filter(static fn (mixed $identifier): bool => is_string($identifier) && $identifier !== '')
            ->unique()
            ->values();

        if (! $this->option('all') && $identifiers->isEmpty()) {
            $this->components->error((string) __('capell-frontend-optimizer::commands.generate_critical_css.selection_required'));

            return self::FAILURE;
        }

        $artifacts = $this->artifacts($identifiers);

        if ($artifacts->isEmpty() || (! $this->option('all') && $artifacts->count() !== $identifiers->count())) {
            $this->components->error((string) __('capell-frontend-optimizer::commands.generate_critical_css.selection_missing'));

            return self::FAILURE;
        }

        $result = GenerateCriticalCssArtifactsAction::run(
            artifacts: $artifacts,
            verifyOnly: (bool) $this->option('verify'),
            force: (bool) $this->option('force') && ! $this->option('verify'),
        );

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        } else {
            $this->components->info((string) __('capell-frontend-optimizer::commands.generate_critical_css.summary', [
                'selected' => $result->selectedArtifacts,
                'generated' => $result->generatedArtifacts,
                'verified' => $result->verifiedArtifacts,
                'skipped' => $result->skippedArtifacts,
                'failed' => count($result->failures),
            ]));

            foreach ($result->failures as $failure) {
                $this->components->error($failure);
            }
        }

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  Collection<int, non-empty-string>  $identifiers
     * @return Collection<int, FrontendCriticalCssArtifact>
     */
    private function artifacts(Collection $identifiers): Collection
    {
        return FrontendCriticalCssArtifact::query()
            ->unless($this->option('all'), function (Builder $query) use ($identifiers): void {
                $numericIds = $identifiers
                    ->filter(static fn (string $identifier): bool => ctype_digit($identifier))
                    ->map(static fn (string $identifier): int => (int) $identifier)
                    ->all();

                $query->where(function (Builder $query) use ($identifiers, $numericIds): void {
                    $query->whereIn('hash', $identifiers->all());

                    if ($numericIds !== []) {
                        $query->orWhereIn('id', $numericIds);
                    }
                });
            })
            ->orderBy('id')
            ->get();
    }
}
