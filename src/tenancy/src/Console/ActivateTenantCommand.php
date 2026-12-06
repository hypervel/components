<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\ActivateTenant;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:activate')]
class ActivateTenantCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:activate {tenant : The tenant key or slug}';

    /**
     * The console command description.
     */
    protected string $description = 'Activate a customer tenant';

    /**
     * Create the tenant activation command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected ActivateTenant $activate,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $this->activate->handle($tenant);
        $this->components->info("Activated tenant [{$tenant->getTenantKey()}].");

        return self::SUCCESS;
    }
}
