<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\CloseRecoveryWindow;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:purge:authorize-early')]
class AuthorizeEarlyPurgeCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:purge:authorize-early
    {tenant : The tenant key or slug}';

    /**
     * The console command description.
     */
    protected string $description = 'Irreversibly close a tenant recovery window';

    /**
     * Create the early-purge authorization command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected CloseRecoveryWindow $closeRecoveryWindow,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $this->components->info(
            'Recovery deadline: ' . ($tenant->purge_eligible_at ?? 'none'),
        );

        if (! $tenant->isRecoveryWindowOpen()) {
            $this->components->error(
                "Tenant [{$tenant->getTenantKey()}] does not have an open recovery window.",
            );

            return self::FAILURE;
        }

        if (! $this->confirm(
            "Close the recovery window for tenant [{$tenant->getTenantKey()}]?",
        )) {
            $this->components->warn('The recovery window was not changed.');

            return self::FAILURE;
        }

        $this->closeRecoveryWindow->handle($tenant);
        $this->components->info(
            "Closed the recovery window for tenant [{$tenant->getTenantKey()}].",
        );

        return self::SUCCESS;
    }
}
