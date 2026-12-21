<?php

declare(strict_types=1);

namespace Hypervel\Workbench\Console;

use Hypervel\Console\Command;

class SyncSkeletonCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'workbench:sync-skeleton';

    protected string $description = 'Sync skeleton folder to be served externally';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->call('package:sync-skeleton');
    }
}
