<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:verify')]
class VerifyTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:verify {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Verify ownership of a custom tenant domain';

    /**
     * Create the tenant-domain verification command.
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

        $verified = $this->domains->verify($domain);
        $this->components->info(
            $verified->is_verified
                ? "Verified domain [{$verified->id}]."
                : "Domain [{$verified->id}] is not verified.",
        );

        return $verified->is_verified
            ? self::SUCCESS
            : self::FAILURE;
    }
}
