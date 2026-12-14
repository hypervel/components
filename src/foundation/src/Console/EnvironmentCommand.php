<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

use function sprintf;

#[AsCommand(name: 'env')]
class EnvironmentCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'env';

    /**
     * The console command description.
     */
    protected string $description = 'Display the current framework environment';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->components->info(sprintf(
            'The application environment is [%s].',
            $this->hypervel->make('env'),
        ));
    }
}
