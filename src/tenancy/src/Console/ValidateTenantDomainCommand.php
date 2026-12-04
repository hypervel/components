<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:validate')]
class ValidateTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:validate {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Validate routing for a custom tenant domain';

    /**
     * Create the tenant-domain validation command.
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

        $validated = $this->domains->validate($domain);
        $this->components->info(
            $validated->is_validated
                ? "Validated domain [{$validated->id}]."
                : "Domain [{$validated->id}] is not routing-valid.",
        );

        return $validated->is_validated
            ? self::SUCCESS
            : self::FAILURE;
    }
}
