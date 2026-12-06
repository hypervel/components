<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\EnterMaintenance;
use Hypervel\Tenancy\Actions\ExitMaintenance;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:maintenance')]
class TenantMaintenanceCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:maintenance
    {tenant : The tenant key or slug}
    {--disable : End maintenance mode}';

    /**
     * The console command description.
     */
    protected string $description = 'Start or end maintenance mode for a tenant';

    /**
     * Create the tenant maintenance command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected EnterMaintenance $enter,
        protected ExitMaintenance $exit,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        if ($this->option('disable') === true) {
            $this->exit->handle($tenant);
            $message = 'Ended maintenance mode for';
        } else {
            $this->enter->handle($tenant);
            $message = 'Started maintenance mode for';
        }

        $this->components->info(
            "{$message} tenant [{$tenant->getTenantKey()}].",
        );

        return self::SUCCESS;
    }
}
