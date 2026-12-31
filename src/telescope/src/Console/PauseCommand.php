<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;

class PauseCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'telescope:pause';

    /**
     * The console command description.
     */
    protected string $description = 'Pause all Telescope watchers';

    /**
     * Execute the console command.
     */
    public function handle(CacheManager $manager): void
    {
        $cache = $manager->coordinationStore();
        if (! $cache->get('telescope:pause-recording')) {
            $cache->put('telescope:pause-recording', true, now()->addDays(30));
        }

        $this->info('Telescope watchers paused successfully.');
    }
}
