<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:change-type')]
class ChangeTenantDomainTypeCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:change-type
    {domain : The stable domain UUID}
    {type : The new domain role}';

    /**
     * The console command description.
     */
    protected string $description = 'Change the role of a custom tenant domain';

    /**
     * Create the tenant-domain type command.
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

        $changed = $this->domains->changeType(
            $domain,
            (string) $this->argument('type'),
        );
        $this->components->info(
            "Changed domain [{$changed->id}] to role [{$changed->type}].",
        );

        return self::SUCCESS;
    }
}
