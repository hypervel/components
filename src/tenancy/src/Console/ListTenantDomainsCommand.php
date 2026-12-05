<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:list')]
class ListTenantDomainsCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:domains:list {tenant : The tenant key or slug}';

    /**
     * The console command description.
     */
    protected string $description = 'List every domain owned by a customer tenant';

    /**
     * Create the tenant-domain list command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected TenancyManager $tenancy,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $domains = $this->tenancy->forTenant(
            $tenant,
            static fn () => TenantDomain::query()
                ->orderBy('id')
                ->get(),
        );
        $rows = $domains->map(
            static fn (TenantDomain $domain): array => [
                $domain->id,
                $domain->domain,
                $domain->type,
                $domain->platform_domain_key ?? '',
                $domain->is_primary ? 'yes' : 'no',
                $domain->is_primary ? 'serve' : $domain->canonical_behavior->value,
                $domain->is_verified ? 'yes' : 'no',
                $domain->is_validated ? 'yes' : 'no',
                $domain->activated_at?->toDateTimeString() ?? '',
                $domain->disabled_at?->toDateTimeString() ?? '',
            ],
        )->all();

        $this->table([
            'ID',
            'Hostname',
            'Type',
            'Platform Key',
            'Primary',
            'Canonical',
            'Verified',
            'Validated',
            'Activated At',
            'Disabled At',
        ], $rows);

        return self::SUCCESS;
    }
}
