<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\Schedule;
use Symfony\Component\Console\Attribute\AsCommand;

use function sprintf;

#[AsCommand(name: 'schedule:clear-cache')]
class ScheduleClearCacheCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'schedule:clear-cache';

    /**
     * The console command description.
     */
    protected string $description = 'Delete the cached mutex files created by scheduler';

    /**
     * Execute the console command.
     */
    public function handle(Schedule $schedule): void
    {
        $mutexCleared = false;

        foreach ($schedule->events() as $event) {
            if ($event->mutex->exists($event)) {
                $this->components->info(sprintf('Deleting mutex for [%s]', $event->command));

                $event->mutex->forget($event);

                $mutexCleared = true;
            }
        }

        if (! $mutexCleared) {
            $this->components->info('No mutex files were found.');
        }
    }
}
