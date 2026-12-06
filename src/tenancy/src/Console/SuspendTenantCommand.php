<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:suspend')]
class SuspendTenantCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:suspend {tenant : The tenant key or slug}';

    /**
     * The console command description.
     */
    protected string $description = 'Suspend a customer tenant';

    /**
     * Create the tenant suspension command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected SuspendTenant $suspend,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $this->suspend->handle($tenant);
        $this->components->info("Suspended tenant [{$tenant->getTenantKey()}].");

        return self::SUCCESS;
    }
}
