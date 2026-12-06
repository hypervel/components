<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Symfony\Component\Console\Attribute\AsCommand;

use function is_string;

#[AsCommand(name: 'tenants:list')]
class ListTenantsCommand extends Command
{
    protected ?string $signature = 'tenants:list {--status= : Filter by lifecycle status}';

    /**
     * The console command description.
     */
    protected string $description = 'List customer tenants';

    /**
     * Create the tenant list command.
     */
    public function __construct(
        protected Repository $config,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $query = $this->tenantModel()
            ->newQuery()
            ->customers()
            ->orderBy('created_at')
            ->orderBy('id');
        $status = $this->option('status');

        if (is_string($status) && $status !== '') {
            $query->where('status', TenantStatus::from($status));
        }

        $rows = $query->cursor()->map(
            static fn (Tenant $tenant): array => [
                $tenant->getTenantKey(),
                $tenant->getTenantIdentifier(),
                $tenant->getTenantStatus()->value,
                (string) $tenant->getAttribute('created_at'),
            ],
        )->all();

        $this->table(
            ['Key', 'Slug', 'Status', 'Created At'],
            $rows,
        );

        return self::SUCCESS;
    }

    /**
     * Create the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }
}
