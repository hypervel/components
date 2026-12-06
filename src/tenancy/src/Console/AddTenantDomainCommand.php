<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

use function is_string;

#[AsCommand(name: 'tenants:domains:add')]
class AddTenantDomainCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:domains:add
    {tenant : The tenant key or slug}
    {hostname : The custom hostname or platform subdomain label}
    {--type= : The role for a custom domain}
    {--platform-domain= : The configured platform-domain key}';

    /**
     * The console command description.
     */
    protected string $description = 'Add a domain to a customer tenant';

    /**
     * Create the add-tenant-domain command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected TenantDomainManager $domains,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $hostname = (string) $this->argument('hostname');
        $type = $this->option('type');
        $platformDomain = $this->option('platform-domain');

        if (is_string($platformDomain) && $platformDomain !== '') {
            if ($type !== null) {
                $this->components->error(
                    'The --type and --platform-domain options are mutually exclusive.',
                );

                return self::FAILURE;
            }

            $domain = $this->domains->addPlatform(
                $tenant,
                $platformDomain,
                $hostname,
            );
        } else {
            if (! is_string($type) || $type === '') {
                $this->components->error(
                    'Custom domains require a non-empty --type role.',
                );

                return self::FAILURE;
            }

            $domain = $this->domains->add($tenant, $hostname, $type);
        }

        $this->components->info(
            "Added domain [{$domain->id}] as [{$domain->domain}].",
        );

        return self::SUCCESS;
    }
}
