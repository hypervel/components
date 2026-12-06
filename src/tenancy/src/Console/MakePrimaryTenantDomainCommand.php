<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:make-primary')]
class MakePrimaryTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:make-primary {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Make a tenant domain primary for its role';

    /**
     * Create the primary-tenant-domain command.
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

        $primary = $this->domains->makePrimary($domain);
        $this->components->info(
            "Made domain [{$primary->id}] primary for [{$primary->type}].",
        );

        return self::SUCCESS;
    }
}
