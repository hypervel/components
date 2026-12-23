<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console\Fixtures\CachedCommands\App\Console\Commands;

use Hypervel\Console\Command;

class DiscoveredCommand extends Command
{
    protected ?string $signature = 'discovered-command';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}
