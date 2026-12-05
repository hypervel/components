<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\CustomDomainChecker;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:domains:check')]
class CheckTenantDomainsCommand extends Command
{
    /**
     * The console command description.
     */
    protected string $description = 'Check due custom tenant domains';

    /**
     * Create the tenant-domain check command.
     */
    public function __construct(
        protected CustomDomainChecker $domains,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $checked = $this->domains->checkDue();

        $this->components->info(
            $checked === 1
                ? 'Checked 1 custom tenant domain.'
                : "Checked {$checked} custom tenant domains.",
        );

        return self::SUCCESS;
    }
}
