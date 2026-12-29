<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\Schedule;

use function sprintf;

class ScheduleClearCacheCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'schedule:clear-cache';

    /**
     * The console command description.
     */
    protected string $description = 'Force release scheduler overlap locks';

    /**
     * Execute the console command.
     */
    public function handle(Schedule $schedule): void
    {
        $mutexCleared = false;

        foreach ($schedule->events() as $event) {
            if ($event->mutex->exists($event)) {
                $this->components->info(sprintf('Clearing lock for [%s]', $event->command ?? $event->getSummaryForDisplay()));

                $event->mutex->forceRelease($event);

                $mutexCleared = true;
            }
        }

        if (! $mutexCleared) {
            $this->components->info('No overlap locks were found.');
        }
    }
}
