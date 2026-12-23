<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Commands;

use Illuminate\Console\Command;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\StateRepositories\EloquentWorkflowStateRepository;

/**
 * Permanently delete workflow state that has not been updated for a while.
 */
class WorkflowsPruneCommand extends Command
{
    /** Keeps the cutoff date within what every database can compare. */
    protected const MAX_DAYS = 36500;

    protected $signature = 'workflows:prune
                            {--days= : Delete state not updated for this many days (default: livewire-workflows.prune.days)}';

    protected $description = 'Permanently delete abandoned workflow state';

    public function handle(WorkflowStateRepository $repository): int
    {
        // A bare --days has no value, and must not fall back to the config.
        $days = filter_var(
            $this->input->hasParameterOption('--days') ? $this->option('days') : config('livewire-workflows.prune.days', 30),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_DAYS]],
        );

        if ($days === false) {
            $this->error('The retention period must be a whole number of days, from 1 to '.self::MAX_DAYS.'. Nothing was deleted.');

            return self::FAILURE;
        }

        if (! $repository instanceof EloquentWorkflowStateRepository) {
            $this->warn('Nothing to prune: only the eloquent state repository is supported. Nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $repository->hasTable()) {
            $this->error('The workflow state table does not exist. Publish the migration and run it, then try again.');

            return self::FAILURE;
        }

        $deleted = $repository->prune(now()->subDays($days));

        $this->info("Deleted {$deleted} workflow state row(s) not updated in {$days} day(s).");

        return self::SUCCESS;
    }
}
