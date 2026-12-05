<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:disable')]
class DisableTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:disable {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Disable a tenant domain';

    /**
     * Create the tenant-domain disable command.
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

        $disabled = $this->domains->disable($domain);
        $this->components->info("Disabled domain [{$disabled->id}].");

        return self::SUCCESS;
    }
}
