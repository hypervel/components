<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenancy:install')]
class InstallCommand extends Command
{
    /**
     * The console command description.
     */
    protected string $description = 'Install the tenancy configuration and migrations';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        foreach (['tenancy-config', 'tenancy-migrations'] as $tag) {
            if ($this->callSilent('vendor:publish', [
                '--tag' => $tag,
            ]) !== self::SUCCESS) {
                $this->components->error(
                    "Unable to publish the [{$tag}] resources.",
                );

                return self::FAILURE;
            }
        }

        $this->components->info('Tenancy resources installed successfully.');
        $this->newLine();
        $this->line(
            'Add HasTenantAccessGrants to global authenticatable models that may access tenants.',
        );
        $this->line(
            'If you use database notifications, create and migrate the notifications table before publishing the [tenancy-notification-migrations] tag. Add TenantNotifiable to the models that write notifications.',
        );
        $this->line(
            'Include the package tenant-cors.php routes inside each path-resolved tenant route group.',
        );
        $this->line(
            'Include the package handoff.php routes inside each tenant surface that accepts session handoffs.',
        );
        $this->line(
            'Include the package impersonation.php routes inside each tenant surface that accepts impersonation.',
        );
        $this->line(
            'Run the application scheduler for domain checks and token pruning.',
        );
        $this->line(
            'Configure the durable data-operation queue, visibility timeout, and retry attempts before running data operations.',
        );
        $this->line(
            'If you use Sanctum, publish the [tenancy-sanctum-migrations] tag.',
        );
        $this->line(
            'If you store Saloon connected accounts, publish the [tenancy-saloon-migrations] tag instead of running make:oauth-accounts-table.',
        );

        return self::SUCCESS;
    }
}
