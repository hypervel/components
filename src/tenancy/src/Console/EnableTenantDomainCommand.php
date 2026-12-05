<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesDomainArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:enable')]
class EnableTenantDomainCommand extends Command
{
    use ResolvesDomainArgument;

    protected ?string $signature = 'tenants:domains:enable {domain : The stable domain UUID}';

    /**
     * The console command description.
     */
    protected string $description = 'Enable a tenant domain';

    /**
     * Create the tenant-domain enable command.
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

        $enabled = $this->domains->enable($domain);
        if ($enabled->disabled_at !== null) {
            $verification = $enabled->verification_outcome->value ?? 'unknown';
            $validation = $enabled->validation_outcome->value ?? 'unknown';
            $this->components->error("Domain [{$enabled->id}] remains disabled (verification: {$verification}, validation: {$validation}).");

            return self::FAILURE;
        }

        $this->components->info("Enabled domain [{$enabled->id}].");

        return self::SUCCESS;
    }
}
