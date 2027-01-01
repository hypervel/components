<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Console\Events\ScheduleResumed;
use Hypervel\Contracts\Events\Dispatcher;

class ScheduleResumeCommand extends Command
{
    protected ?string $name = 'schedule:resume';

    /**
     * The console command description.
     */
    protected string $description = 'Resume the schedule';

    /**
     * The console command name aliases.
     *
     * @var list<string>
     */
    protected array $aliases = ['schedule:continue'];

    /**
     * Execute the console command.
     */
    public function handle(CacheManager $cache, Dispatcher $dispatcher): int
    {
        $cache->coordinationStore()->forget('hypervel:schedule:paused');

        if ($dispatcher->hasListeners(ScheduleResumed::class)) {
            $dispatcher->dispatch(new ScheduleResumed);
        }

        $this->components->info('Scheduled task processing has resumed.');

        return self::SUCCESS;
    }
}
