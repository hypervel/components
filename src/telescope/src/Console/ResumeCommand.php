<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Telescope\Telescope;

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
        Telescope::setRecordingPaused($manager, false);

        $this->info('Telescope watchers resumed successfully.');
    }
}
