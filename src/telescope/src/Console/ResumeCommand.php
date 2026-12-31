<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;

class ResumeCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'telescope:resume';

    /**
     * The console command description.
     */
    protected string $description = 'Unpause all Telescope watchers';

    /**
     * Execute the console command.
     */
    public function handle(CacheManager $manager): void
    {
        $cache = $manager->coordinationStore();
        if ($cache->get('telescope:pause-recording')) {
            $cache->forget('telescope:pause-recording');
        }

        $this->info('Telescope watchers resumed successfully.');
    }
}
