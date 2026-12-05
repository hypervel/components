<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Enums\TenantStatus;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:create')]
class CreateTenantCommand extends Command
{
    protected ?string $signature = 'tenants:create
    {name : The tenant name}
    {slug : The public tenant slug}
    {--status=active : The initial lifecycle status}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a customer tenant';

    /**
     * Create the tenant creation command.
     */
    public function __construct(
        protected CreateTenant $tenants,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenants->handle(
            [
                'name' => (string) $this->argument('name'),
                'slug' => (string) $this->argument('slug'),
            ],
            TenantStatus::from((string) $this->option('status')),
        );

        $this->components->info(
            "Created tenant [{$tenant->getTenantKey()}].",
        );

        return self::SUCCESS;
    }
}
