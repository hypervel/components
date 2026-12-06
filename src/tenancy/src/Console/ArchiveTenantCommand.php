<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:archive')]
class ArchiveTenantCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:archive {tenant : The tenant key or slug}';

    /**
     * The console command description.
     */
    protected string $description = 'Archive a customer tenant';

    /**
     * Create the tenant archive command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected ArchiveTenant $archive,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $this->archive->handle($tenant);
        $this->components->info("Archived tenant [{$tenant->getTenantKey()}].");

        return self::SUCCESS;
    }
}
