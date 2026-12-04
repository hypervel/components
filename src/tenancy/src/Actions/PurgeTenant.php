<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlan;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlanTable;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\PurgeTenantData;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Throwable;

class PurgeTenant
{
    /**
     * Create the purge-tenant action.
     */
    public function __construct(
        protected Repository $config,
        protected DatabaseTransactionsManager $transactions,
        protected DataOperationLocks $locks,
        protected DataOperationPreflight $preflight,
        protected TenantPurger $purger,
        protected Dispatcher $dispatcher,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Build the tenant purge plan for operator review.
     */
    public function plan(Tenant $tenant): TenantPurgePlan
    {
        $tenantKey = $tenant->getTenantKey();
        $rootTable = $tenant->getTable();
        $nodes = $this->preflight->validateForPurge();

        return $this->tenancy->forTenant(
            $tenant,
            function () use ($tenant, $tenantKey, $rootTable, $nodes): TenantPurgePlan {
                $connection = $tenant->getConnection();
                $tables = [];

                foreach ($nodes as $node) {
                    $query = $connection->table($node->table);
                    $estimatedRows = $node->table === $rootTable
                        ? $query
                            ->where($tenant->getKeyName(), $tenantKey)
                            ->count()
                        : $query
                            ->where('tenant_id', $tenantKey)
                            ->count();
                    $tables[] = new TenantPurgePlanTable(
                        table: $node->table,
                        strategy: $node->purge,
                        deferredColumns: $node->deferredColumns(),
                        estimatedRows: $estimatedRows,
                    );
                }

                return new TenantPurgePlan($tables);
            },
        );
    }

    /**
     * Start the reviewed queued tenant-purge pipeline.
     */
    public function handle(
        Tenant $tenant,
        TenantPurgePlan $reviewedPlan,
    ): string {
        $tenantKey = $tenant->getTenantKey();

        if ($this->transactions->getPendingTransactions()->isNotEmpty()) {
            throw TenantDataOperationException::insideTransaction(
                $tenantKey,
            );
        }

        $operationUuid = (string) Str::uuid7();
        $lease = $this->locks->acquire($tenantKey, $operationUuid);
        $fenced = false;

        try {
            $nodes = $this->preflight->validateForPurge();
            $this->ensurePlanMatches(
                $tenantKey,
                $reviewedPlan,
                $nodes,
            );

            /** @var list<int> $backoff */
            $backoff = $this->config->array(
                'tenancy.data_operations.backoff',
            );
            $job = (new PurgeTenantData(
                tenantKey: $tenantKey,
                operationUuid: $operationUuid,
                tableStats: [],
                initial: true,
                timeout: $this->config->integer(
                    'tenancy.data_operations.timeout',
                ),
                tries: $this->config->integer(
                    'tenancy.data_operations.tries',
                ),
                backoff: $backoff,
            ))
                ->onConnection($this->config->string(
                    'tenancy.data_operations.connection',
                ))
                ->onQueue($this->config->string(
                    'tenancy.data_operations.queue',
                ));

            $this->purger->fenceForDestruction(
                $tenant,
                $operationUuid,
                true,
            );
            $fenced = true;

            $this->dispatcher->dispatch($job);
        } catch (Throwable $throwable) {
            $lease->release();

            if ($fenced) {
                throw TenantDataOperationException::purgeDispatchFailed(
                    $tenantKey,
                    $operationUuid,
                    $throwable,
                );
            }

            throw $throwable;
        }

        return $operationUuid;
    }

    /**
     * Ensure the reviewed purge structure remains current.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function ensurePlanMatches(
        string $tenantKey,
        TenantPurgePlan $reviewedPlan,
        array $nodes,
    ): void {
        $tableCount = max(count($reviewedPlan->tables), count($nodes));

        for ($index = 0; $index < $tableCount; ++$index) {
            $reviewed = $reviewedPlan->tables[$index] ?? null;
            $current = $nodes[$index] ?? null;
            $table = $current->table ?? $reviewed->table ?? 'unknown';

            if (
                $reviewed === null
                || $current === null
                || $reviewed->table !== $current->table
                || $reviewed->strategy !== $current->purge
                || $reviewed->deferredColumns
                    !== $current->deferredColumns()
            ) {
                throw TenantDataOperationException::purgePlanChanged(
                    $tenantKey,
                    $table,
                );
            }
        }
    }
}
