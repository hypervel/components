<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:rename')]
class RenameTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:rename
    {domain : The stable domain UUID}
    {hostname : The new hostname}';

    /**
     * The console command description.
     */
    protected string $description = 'Rename a tenant domain';

    /**
     * Create the rename-tenant-domain command.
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

        $renamed = $this->domains->rename(
            $domain,
            (string) $this->argument('hostname'),
        );
        $this->components->info(
            "Renamed domain [{$renamed->id}] to [{$renamed->domain}].",
        );

        return self::SUCCESS;
    }
}
