<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:remove')]
class RemoveTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:remove {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Remove a tenant domain';

    /**
     * Create the tenant-domain removal command.
     */
    public function __construct(
        protected TenantDomainManager $domains,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $domain = $this->domainArgument();

        $this->domains->remove($domain);
        $this->components->info("Removed domain [{$domain->id}].");

        return self::SUCCESS;
    }
}
