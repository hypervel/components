<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:activate')]
class ActivateTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:activate {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Activate a ready custom tenant domain';

    /**
     * Create the tenant-domain activation command.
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

        $activated = $this->domains->activate($domain);
        $this->components->info(
            "Activated domain [{$activated->id}].",
        );

        return self::SUCCESS;
    }
}
