<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\RestoreTenant;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:restore')]
class RestoreTenantCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:restore {tenant : The tenant key or slug}';

    /**
     * The console command description.
     */
    protected string $description = 'Restore an archived customer tenant';

    /**
     * Create the tenant restoration command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected RestoreTenant $restore,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $this->restore->handle($tenant);
        $this->components->info("Restored tenant [{$tenant->getTenantKey()}].");

        return self::SUCCESS;
    }
}
