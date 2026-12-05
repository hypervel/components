<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:run')]
class RunForTenantsCommand extends Command
{
    use TenantAwareCommand;

    protected ?string $signature = 'tenants:run {command_line : The Artisan command and arguments to run}';

    /**
     * The console command description.
     */
    protected string $description = 'Run an Artisan command in tenant context';

    /**
     * Execute the console command.
     */
    public function handle(Kernel $kernel): int
    {
        $command = (string) $this->argument('command_line');

        return $kernel->call(
            $this->input->isInteractive() ? $command : "--no-interaction {$command}",
            [],
            $this->output,
        );
    }
}
