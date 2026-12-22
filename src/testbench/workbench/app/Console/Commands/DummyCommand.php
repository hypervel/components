<?php

declare(strict_types=1);

namespace Workbench\App\Console\Commands;

use Hypervel\Console\Command;

class DummyCommand extends Command
{
    protected ?string $signature = 'sample:command';

    protected string $description = 'Sample command';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('It works!');

        return 0;
    }
}
