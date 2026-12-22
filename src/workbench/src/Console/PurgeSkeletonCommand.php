<?php

declare(strict_types=1);

namespace Hypervel\Workbench\Console;

use Hypervel\Console\Command;

class PurgeSkeletonCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'workbench:purge-skeleton
                                {--pretend : Outputs the operations but will not execute anything}';

    protected string $description = 'Purge skeleton folder to original state';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->call('package:purge-skeleton', [
            '--pretend' => $this->option('pretend'),
        ]);
    }
}
