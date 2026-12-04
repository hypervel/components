<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\PurgeTenant;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlan;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlanTable;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\PurgeTenantData;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use stdClass;
use Throwable;

class PurgeTenantTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert a successful dispatch fences first and transfers the lease.
     */
    public function testFencesBeforeDispatchAndRetainsTheLease(): void
    {
        $steps = [];
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $operationUuid = null;
        $node = $this->node('projects', PurgeStrategy::Raw);
        $reviewed = new TenantPurgePlan([
            new TenantPurgePlanTable(
                table: 'projects',
                strategy: PurgeStrategy::Raw,
                deferredColumns: [],
                estimatedRows: 99,
            ),
        ]);

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')
            ->with('tenant-a', Argument::capture($operationUuid))
            ->returns($lease);
        $preflight->expects('validateForPurge')
            ->resolves(function () use (&$steps, $node): array {
                $steps[] = 'preflight';

                return [$node];
            });
        $purger->expects('fenceForDestruction')
            ->with(
                Argument::type(Tenant::class),
                Argument::satisfies(function (string $candidate) use (
                    &$operationUuid,
                ): bool {
                    return $candidate === $operationUuid;
                }),
                true,
            )
            ->resolves(function (Tenant $tenant) use (&$steps): Tenant {
                $steps[] = 'fence';

                return $tenant;
            });
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(function (PurgeTenantData $job) use (
                &$operationUuid,
            ): bool {
                return $job->tenantKey === 'tenant-a'
                    && $job->operationUuid === $operationUuid
                    && $job->tableStats === []
                    && $job->initial
                    && $job->timeout === 1800
                    && $job->tries === 7
                    && $job->backoff === [30, 480]
                    && $job->connection === 'data'
                    && $job->queue === 'tenancy-data';
            }))
            ->resolves(function () use (&$steps): string {
                $steps[] = 'dispatch';

                return 'job-id';
            });
        $lease->expects('release')->never();

        $result = $this->action(
            $transactions,
            $locks,
            $preflight,
            $purger,
            $dispatcher,
        )->handle($this->tenant(), $reviewed);

        $this->assertTrue(Str::isUuid($result, 7));
        $this->assertSame($operationUuid, $result);
        $this->assertSame(
            ['preflight', 'fence', 'dispatch'],
            $steps,
        );
    }

    /**
     * Assert dispatch is refused before acquiring a lease in a transaction.
     */
    public function testRejectsDispatchInsideAnyPendingTransaction(): void
    {
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection([new stdClass]));
        $locks->expects('acquire')->never();
        $preflight->expects('validateForPurge')->never();
        $purger->expects('fenceForDestruction')->never();
        $dispatcher->expects('dispatch')->never();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'Commit or roll back the current database work',
        );

        $this->action(
            $transactions,
            $locks,
            $preflight,
            $purger,
            $dispatcher,
        )->handle($this->tenant(), new TenantPurgePlan([]));
    }

    /**
     * Assert a failure before fencing releases the lease and remains unchanged.
     */
    public function testReleasesTheLeaseAndRethrowsBeforeFencing(): void
    {
        $failure = new RuntimeException('preflight failed');
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')->returns($lease);
        $preflight->expects('validateForPurge')
            ->throws($failure);
        $lease->expects('release')->returns(true);
        $purger->expects('fenceForDestruction')->never();
        $dispatcher->expects('dispatch')->never();

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $purger,
                $dispatcher,
            )->handle($this->tenant(), new TenantPurgePlan([]));

            $this->fail('Expected the preflight failure.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Assert a dispatch failure after fencing releases and reports remediation.
     */
    public function testReleasesAndWrapsAnUnconfirmedDispatchAfterFencing(): void
    {
        $failure = new RuntimeException('queued listener failed');
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')->returns($lease);
        $preflight->expects('validateForPurge')
            ->returns([]);
        $purger->expects('fenceForDestruction')
            ->resolves(fn (Tenant $tenant): Tenant => $tenant);
        $dispatcher->expects('dispatch')
            ->with(Argument::type(PurgeTenantData::class))
            ->throws($failure);
        $lease->expects('release')->returns(true);

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $purger,
                $dispatcher,
            )->handle($this->tenant(), new TenantPurgePlan([]));

            $this->fail('Expected the dispatch failure.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString(
                'could not confirm dispatch',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'cannot be restored',
                $exception->getMessage(),
            );
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * Assert the reviewed plan contains ordered structure and target-scoped estimates.
     */
    public function testBuildsAReviewedPurgePlan(): void
    {
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $tenancy = Double::for(TenancyManager::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $rootQuery = Double::for(Builder::class)->strict();
        $childQuery = Double::for(Builder::class)->strict();
        $tenant = Double::for(new Tenant)->passthru();
        $tenant->id = 'tenant-a';
        $tenant->expects('getTenantKey')
            ->returns('tenant-a');

        $nodes = [
            $this->node('tenants', PurgeStrategy::Raw),
            $this->node(
                'projects',
                PurgeStrategy::ViaModel,
                [['parent_id'], ['owner_id', 'parent_id']],
            ),
        ];

        $preflight->expects('validateForPurge')
            ->returns($nodes);
        $tenancy->expects('forTenant')
            ->with(Argument::same($tenant), Argument::type('Closure'))
            ->resolves(
                static fn (Tenant $target, callable $callback): mixed => $callback(),
            );
        $tenant->expects('getTable')
            ->returns('tenants');
        $tenant->expects('getConnection')
            ->returns($connection);
        $connection->expects('table')
            ->with('tenants')
            ->returns($rootQuery);
        $rootQuery->expects('where')
            ->with('id', 'tenant-a');
        $rootQuery->expects('count')->returns(1);
        $connection->expects('table')
            ->with('projects')
            ->returns($childQuery);
        $childQuery->expects('where')
            ->with('tenant_id', 'tenant-a');
        $childQuery->expects('count')->returns(42);

        $plan = $this->action(
            $transactions,
            $locks,
            $preflight,
            $purger,
            $dispatcher,
            $tenancy,
        )->plan($tenant);

        $this->assertCount(2, $plan->tables);
        $this->assertSame('tenants', $plan->tables[0]->table);
        $this->assertSame(1, $plan->tables[0]->estimatedRows);
        $this->assertSame('projects', $plan->tables[1]->table);
        $this->assertSame(
            PurgeStrategy::ViaModel,
            $plan->tables[1]->strategy,
        );
        $this->assertSame(
            ['owner_id', 'parent_id'],
            $plan->tables[1]->deferredColumns,
        );
        $this->assertSame(42, $plan->tables[1]->estimatedRows);
    }

    /**
     * Assert structural drift is refused before fencing or dispatch.
     */
    public function testRejectsAChangedReviewedPurgePlan(): void
    {
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $reviewed = new TenantPurgePlan([
            new TenantPurgePlanTable(
                table: 'projects',
                strategy: PurgeStrategy::Raw,
                deferredColumns: [],
                estimatedRows: 10,
            ),
        ]);

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')->returns($lease);
        $preflight->expects('validateForPurge')
            ->returns([
                $this->node('projects', PurgeStrategy::ViaModel),
            ]);
        $lease->expects('release')->returns(true);
        $purger->expects('fenceForDestruction')->never();
        $dispatcher->expects('dispatch')->never();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'changed at table [projects] after review',
        );

        $this->action(
            $transactions,
            $locks,
            $preflight,
            $purger,
            $dispatcher,
        )->handle($this->tenant(), $reviewed);
    }

    /**
     * Create the purge action.
     */
    protected function action(
        DatabaseTransactionsManager $transactions,
        DataOperationLocks $locks,
        DataOperationPreflight $preflight,
        TenantPurger $purger,
        Dispatcher $dispatcher,
        ?TenancyManager $tenancy = null,
    ): PurgeTenant {
        return new PurgeTenant(
            new Repository([
                'tenancy' => [
                    'data_operations' => [
                        'connection' => 'data',
                        'queue' => 'tenancy-data',
                        'timeout' => 1800,
                        'tries' => 7,
                        'backoff' => [30, 480],
                    ],
                ],
            ]),
            $transactions,
            $locks,
            $preflight,
            $purger,
            $dispatcher,
            $tenancy ?? Double::for(TenancyManager::class)->strict(),
        );
    }

    /**
     * Create a tenant fixture.
     */
    protected function tenant(): Tenant
    {
        $tenant = new Tenant;
        $tenant->id = 'tenant-a';

        return $tenant;
    }

    /**
     * Create a tenant-table graph node.
     *
     * @param list<list<string>> $deferredReferences
     */
    protected function node(
        string $table,
        PurgeStrategy $strategy,
        array $deferredReferences = [],
    ): TenantTableNode {
        return new TenantTableNode(
            driver: 'sqlite',
            table: $table,
            columns: [],
            rlsExempt: false,
            exportExcluded: false,
            portableKey: null,
            transformer: null,
            transformerVersion: null,
            purge: $strategy,
            purgeModel: $strategy === PurgeStrategy::ViaModel
                ? Tenant::class
                : null,
            foreignKeys: [],
            deferredReferences: $deferredReferences,
            globalReferences: [],
            globalMorphs: [],
        );
    }
}
