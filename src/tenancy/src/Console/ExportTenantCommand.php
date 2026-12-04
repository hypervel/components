<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\ExportTenant;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:export')]
class ExportTenantCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:export
    {tenant : The tenant key or slug}
    {path : The relative archive prefix}';

    /**
     * The console command description.
     */
    protected string $description = 'Export an archived tenant';

    /**
     * Create the tenant export command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected ExportTenant $export,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $operationUuid = $this->export->handle(
            $tenant,
            (string) $this->argument('path'),
        );
        $this->components->info(
            "Started tenant export operation [{$operationUuid}].",
        );

        return self::SUCCESS;
    }
}
