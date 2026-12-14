<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\PurgeTenant;
use Hypervel\Tenancy\Console\Concerns\ResolvesTenantArgument;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlan;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlanTable;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_map;
use function implode;

#[AsCommand(name: 'tenants:purge')]
class PurgeTenantCommand extends Command
{
    use ResolvesTenantArgument;

    protected ?string $signature = 'tenants:purge
    {tenant : The tenant key or slug}
    {--plan : Show the purge plan without starting it}';

    /**
     * The console command description.
     */
    protected string $description = 'Permanently purge a tenant and its owned data';

    /**
     * Create the tenant purge command.
     */
    public function __construct(
        protected TenantRepository $tenants,
        protected PurgeTenant $purge,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenant = $this->tenantArgument();

        $plan = $this->purge->plan($tenant);
        $this->renderPlan($tenant, $plan);

        if ($this->option('plan') === true) {
            return self::SUCCESS;
        }

        if (! $tenant->isOrdinaryPurgeEligible()) {
            $this->components->error(
                "Tenant [{$tenant->getTenantKey()}] is not currently eligible for ordinary purge.",
            );

            return self::FAILURE;
        }

        if (! $this->confirm(
            "Permanently purge tenant [{$tenant->getTenantKey()}] and all of its owned data?",
        )) {
            $this->components->warn('The tenant was not purged.');

            return self::FAILURE;
        }

        $operationUuid = $this->purge->handle($tenant, $plan);
        $this->components->info(
            "Started tenant purge operation [{$operationUuid}].",
        );

        return self::SUCCESS;
    }

    /**
     * Render the reviewed purge plan and eligibility snapshot.
     */
    protected function renderPlan(
        Tenant $tenant,
        TenantPurgePlan $plan,
    ): void {
        $this->table(
            [
                'Tenant Key',
                'Status',
                'Purge Deadline',
                'Ordinary Purge Eligible (Snapshot)',
            ],
            [[
                $tenant->getTenantKey(),
                $tenant->getTenantStatus()->value,
                (string) ($tenant->purge_eligible_at ?? 'none'),
                $tenant->isOrdinaryPurgeEligible() ? 'yes' : 'no',
            ]],
        );

        $this->table(
            [
                'Table',
                'Strategy',
                'Purge Model',
                'Deferred Columns',
                'Estimated Rows',
            ],
            array_map(
                static fn (TenantPurgePlanTable $table): array => [
                    $table->table,
                    $table->strategy->value,
                    $table->purgeModel ?? 'none',
                    $table->deferredColumns === []
                        ? 'none'
                        : implode(', ', $table->deferredColumns),
                    $table->estimatedRows,
                ],
                $plan->tables,
            ),
        );
    }
}
