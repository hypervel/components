<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Console;

use Hypervel\Console\Command;

class PublishCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'telescope:publish {--force : Overwrite any existing files}';

    /**
     * The console command description.
     */
    protected string $description = 'Publish all of the Telescope resources';

    public function handle(): int
    {
        return $this->call('vendor:publish', [
            '--tag' => 'telescope-config',
            '--force' => $this->option('force'),
        ]);
    }
}
