<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ActivateTenant;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Actions\CloseRecoveryWindow;
use Hypervel\Tenancy\Actions\EnterMaintenance;
use Hypervel\Tenancy\Actions\ExitMaintenance;
use Hypervel\Tenancy\Actions\PurgeTenant;
use Hypervel\Tenancy\Actions\RestoreTenant;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantActivated;
use Hypervel\Tenancy\Events\TenantArchived;
use Hypervel\Tenancy\Events\TenantEarlyPurgeAuthorized;
use Hypervel\Tenancy\Events\TenantEnteredMaintenance;
use Hypervel\Tenancy\Events\TenantExitedMaintenance;
use Hypervel\Tenancy\Events\TenantRestored;
use Hypervel\Tenancy\Events\TenantSuspended;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\TenancyManager;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;
use function strtolower;

class TenantLifecycleActionsTest extends TestCase
{
    use DatabaseMigrations;
    use VerifiesDoubles;

    /**
     * The lock store used by lifecycle actions.
     */
    protected ArrayStore $lockStore;

    /**
     * Install a refreshable in-memory lock store.
     */
    protected function setUpInCoroutine(): void
    {
        $this->lockStore = new ArrayStore;
        $cache = Double::for(CacheFactory::class)->strict();
        $cache->allows('store')
            ->with('locks')
            ->returns(new CacheRepository($this->lockStore));

        $this->app->instance(
            DataOperationLocks::class,
            new DataOperationLocks(
                new Repository([
                    'tenancy' => [
                        'data_operations' => [
                            'lock_store' => 'locks',
                            'timeout' => 3600,
                            'overlap_expire_after' => 7200,
                        ],
                    ],
                ]),
                $cache,
            ),
        );
    }

    /**
     * Assert every accepted lifecycle transition reaches its target and emits its owning event.
     *
     * @param class-string $action
     * @param class-string $event
     */
    #[DataProvider('acceptedLifecycleTransitions')]
    public function testAcceptsEveryOwnedLifecycleTransition(
        string $action,
        TenantStatus $source,
        TenantStatus $target,
        string $event,
    ): void {
        $tenant = $this->tenant($source);
        $dispatched = null;

        $this->app->make('events')->listen(
            $event,
            static function (object $event) use (&$dispatched): void {
                $dispatched = $event;
            },
        );

        $updated = $this->app->make($action)->handle($tenant);

        $this->assertSame($target, $updated->status);
        $this->assertInstanceOf($event, $dispatched);
        $this->assertSame(
            $tenant->getTenantKey(),
            $dispatched instanceof TenantEarlyPurgeAuthorized
                ? $dispatched->tenantKey
                : $dispatched->tenant->getTenantKey(),
        );
    }

    /**
     * Provide every accepted ordinary lifecycle transition.
     *
     * @return array<string, array{class-string, TenantStatus, TenantStatus, class-string}>
     */
    public static function acceptedLifecycleTransitions(): array
    {
        return [
            'suspend active' => [
                SuspendTenant::class,
                TenantStatus::Active,
                TenantStatus::Suspended,
                TenantSuspended::class,
            ],
            'suspend maintenance' => [
                SuspendTenant::class,
                TenantStatus::Maintenance,
                TenantStatus::Suspended,
                TenantSuspended::class,
            ],
            'activate provisioning' => [
                ActivateTenant::class,
                TenantStatus::Provisioning,
                TenantStatus::Active,
                TenantActivated::class,
            ],
            'activate suspended' => [
                ActivateTenant::class,
                TenantStatus::Suspended,
                TenantStatus::Active,
                TenantActivated::class,
            ],
            'enter maintenance' => [
                EnterMaintenance::class,
                TenantStatus::Active,
                TenantStatus::Maintenance,
                TenantEnteredMaintenance::class,
            ],
            'exit maintenance' => [
                ExitMaintenance::class,
                TenantStatus::Maintenance,
                TenantStatus::Active,
                TenantExitedMaintenance::class,
            ],
            'archive active' => [
                ArchiveTenant::class,
                TenantStatus::Active,
                TenantStatus::Archived,
                TenantArchived::class,
            ],
            'archive suspended' => [
                ArchiveTenant::class,
                TenantStatus::Suspended,
                TenantStatus::Archived,
                TenantArchived::class,
            ],
            'archive maintenance' => [
                ArchiveTenant::class,
                TenantStatus::Maintenance,
                TenantStatus::Archived,
                TenantArchived::class,
            ],
            'restore archived' => [
                RestoreTenant::class,
                TenantStatus::Archived,
                TenantStatus::Suspended,
                TenantRestored::class,
            ],
            'close recovery window' => [
                CloseRecoveryWindow::class,
                TenantStatus::Archived,
                TenantStatus::Archived,
                TenantEarlyPurgeAuthorized::class,
            ],
        ];
    }

    public function testVetoedActivationPreservesTheStoredStatusAndSkipsTheEvent(): void
    {
        $tenant = $this->tenant(TenantStatus::Provisioning);
        $failure = new TenancyException('Rejected.');
        Tenant::updating(static fn () => throw $failure);
        $this->app->make('events')->listen(TenantActivated::class, fn () => $this->fail('Activation was vetoed.'));

        try {
            $this->app->make(ActivateTenant::class)->handle($tenant);
            $this->fail('Expected activation to stop on the model veto.');
        } catch (TenancyException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame(TenantStatus::Provisioning, $tenant->refresh()->status);
    }

    public function testVetoedPurgeFencePreventsJobDispatch(): void
    {
        config()->set([
            'queue.connections.tenancy-test' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-test',
        ]);
        $tenant = $this->tenant(TenantStatus::Provisioning);
        $jobs = Double::for(Dispatcher::class)->strict();
        $jobs->expects('dispatch')->never();
        $this->app->instance(Dispatcher::class, $jobs->instance());
        $action = $this->app->make(PurgeTenant::class);
        $plan = $action->plan($tenant);
        $failure = new TenancyException('Rejected.');
        Tenant::updating(static fn () => throw $failure);

        try {
            $action->handle($tenant, $plan);
            $this->fail('Expected the purge fence to stop on the model veto.');
        } catch (TenancyException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame(TenantStatus::Provisioning, $tenant->refresh()->status);
        $this->assertFalse(TenantPurgeRecord::query()->where('target_tenant_id', $tenant->getTenantKey())->exists());
    }

    /**
     * Assert activation owns the tenant's current open boundary.
     */
    public function testActivationStampsTheOpenBoundaryWhileMaintenancePreservesIt(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00.250000');
        $tenant = $this->tenant(TenantStatus::Active);
        $initialBoundary = $tenant->activated_at;
        $this->assertSame(
            '2026-07-26 12:00:01',
            $initialBoundary?->format('Y-m-d H:i:s'),
        );

        CarbonImmutable::setTestNow('2026-07-26 12:05:00');
        $tenant = $this->app->make(EnterMaintenance::class)->handle($tenant);
        $this->assertTrue($tenant->activated_at?->equalTo($initialBoundary) ?? false);

        CarbonImmutable::setTestNow('2026-07-26 12:10:00');
        $tenant = $this->app->make(ExitMaintenance::class)->handle($tenant);
        $this->assertTrue($tenant->activated_at?->equalTo($initialBoundary) ?? false);

        $tenant = $this->app->make(SuspendTenant::class)->handle($tenant);
        CarbonImmutable::setTestNow('2026-07-26 12:15:00.500000');
        $tenant = $this->app->make(ActivateTenant::class)->handle($tenant);

        $this->assertSame(
            '2026-07-26 12:15:01',
            $tenant->activated_at?->format('Y-m-d H:i:s'),
        );
    }

    /**
     * Assert every unowned source and action pair is rejected without mutation.
     *
     * @param class-string $action
     */
    #[DataProvider('rejectedLifecycleTransitions')]
    public function testRejectsEveryUnownedLifecycleTransition(
        string $action,
        TenantStatus $source,
    ): void {
        $tenant = $this->tenant($source);
        $before = $tenant->fresh()->getRawOriginal();

        try {
            $this->app->make($action)->handle($tenant);
            $this->fail("Expected [{$action}] to reject [{$source->value}].");
        } catch (TenantLifecycleException) {
        }

        $this->assertSame($before, $tenant->fresh()->getRawOriginal());
        $this->assertNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );
    }

    /**
     * Provide every rejected ordinary lifecycle transition.
     *
     * @return array<string, array{class-string, TenantStatus}>
     */
    public static function rejectedLifecycleTransitions(): array
    {
        return [
            'suspend provisioning' => [SuspendTenant::class, TenantStatus::Provisioning],
            'suspend suspended' => [SuspendTenant::class, TenantStatus::Suspended],
            'suspend archived' => [SuspendTenant::class, TenantStatus::Archived],
            'activate active' => [ActivateTenant::class, TenantStatus::Active],
            'activate maintenance' => [ActivateTenant::class, TenantStatus::Maintenance],
            'activate archived' => [ActivateTenant::class, TenantStatus::Archived],
            'enter maintenance from provisioning' => [EnterMaintenance::class, TenantStatus::Provisioning],
            'enter maintenance from suspended' => [EnterMaintenance::class, TenantStatus::Suspended],
            'enter maintenance from maintenance' => [EnterMaintenance::class, TenantStatus::Maintenance],
            'enter maintenance from archived' => [EnterMaintenance::class, TenantStatus::Archived],
            'exit maintenance from provisioning' => [ExitMaintenance::class, TenantStatus::Provisioning],
            'exit maintenance from active' => [ExitMaintenance::class, TenantStatus::Active],
            'exit maintenance from suspended' => [ExitMaintenance::class, TenantStatus::Suspended],
            'exit maintenance from archived' => [ExitMaintenance::class, TenantStatus::Archived],
            'archive provisioning' => [ArchiveTenant::class, TenantStatus::Provisioning],
            'archive archived' => [ArchiveTenant::class, TenantStatus::Archived],
            'restore provisioning' => [RestoreTenant::class, TenantStatus::Provisioning],
            'restore active' => [RestoreTenant::class, TenantStatus::Active],
            'restore suspended' => [RestoreTenant::class, TenantStatus::Suspended],
            'restore maintenance' => [RestoreTenant::class, TenantStatus::Maintenance],
            'close recovery from provisioning' => [CloseRecoveryWindow::class, TenantStatus::Provisioning],
            'close recovery from active' => [CloseRecoveryWindow::class, TenantStatus::Active],
            'close recovery from suspended' => [CloseRecoveryWindow::class, TenantStatus::Suspended],
            'close recovery from maintenance' => [CloseRecoveryWindow::class, TenantStatus::Maintenance],
        ];
    }

    /**
     * Assert provisioning cancellation names the reviewed immediate purge path.
     *
     * @param class-string $action
     */
    #[DataProvider('provisioningCancellationActions')]
    public function testDirectsProvisioningCancellationThroughPurge(string $action): void
    {
        $tenant = $this->tenant(TenantStatus::Provisioning);

        try {
            $this->app->make($action)->handle($tenant);
            $this->fail("Expected [{$action}] to reject Provisioning.");
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                'Review a fresh purge plan',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'immediate purge workflow',
                $exception->getMessage(),
            );
        }

        $this->assertSame(
            TenantStatus::Provisioning,
            $tenant->fresh()->status,
        );
        $this->assertNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );
    }

    /**
     * Provide actions that cannot cancel a provisioning tenant.
     *
     * @return array<string, array{class-string}>
     */
    public static function provisioningCancellationActions(): array
    {
        return [
            'suspend' => [SuspendTenant::class],
            'archive' => [ArchiveTenant::class],
        ];
    }

    /**
     * Assert an incomplete import shell cannot be activated.
     */
    public function testRejectsActivationOfAnImportShell(): void
    {
        $tenant = new Tenant([
            'name' => 'Imported',
            'slug' => 'imported',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
            'imported_manifest_hash' => str_repeat('a', 32),
        ]);
        $tenant->withLifecycleMutation(
            static fn () => $tenant->save(),
        );

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('incomplete import shell');

        $this->app->make(ActivateTenant::class)->handle($tenant);
    }

    /**
     * Assert data-destructive lifecycle actions refuse the landlord.
     *
     * @param class-string $action
     */
    #[DataProvider('landlordRefusingActions')]
    public function testRejectsLandlordDataLifecycleActions(string $action): void
    {
        /** @var Tenant $landlord */
        $landlord = Tenant::query()->findOrFail(Tenant::LANDLORD_KEY);

        try {
            $this->app->make($action)->handle($landlord);
            $this->fail("Expected [{$action}] to reject the landlord.");
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                "landlord's only lifecycle transitions",
                $exception->getMessage(),
            );
        }

        $this->assertSame(TenantStatus::Active, $landlord->fresh()->status);
        $this->assertNull(
            $this->lockStore->getLockRecord("tenancy:data:{$landlord->id}"),
        );
    }

    /**
     * Provide lifecycle actions that refuse the landlord.
     *
     * @return array<string, array{class-string}>
     */
    public static function landlordRefusingActions(): array
    {
        return [
            'suspend' => [SuspendTenant::class],
            'archive' => [ArchiveTenant::class],
            'restore' => [RestoreTenant::class],
            'close recovery window' => [CloseRecoveryWindow::class],
        ];
    }

    /**
     * Assert only the maintenance actions move the landlord between its two states.
     */
    public function testMovesTheLandlordOnlyThroughMaintenanceActions(): void
    {
        /** @var Tenant $landlord */
        $landlord = Tenant::query()->findOrFail(Tenant::LANDLORD_KEY);

        $landlord = $this->app
            ->make(EnterMaintenance::class)
            ->handle($landlord);
        $this->assertSame(TenantStatus::Maintenance, $landlord->status);

        try {
            $this->app->make(ActivateTenant::class)->handle($landlord);
            $this->fail('Expected activation to reject a landlord in maintenance.');
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                'Cannot move a tenant from [maintenance] to [active] through [ActivateTenant]',
                $exception->getMessage(),
            );
        }

        $landlord = $this->app
            ->make(ExitMaintenance::class)
            ->handle($landlord);
        $this->assertSame(TenantStatus::Active, $landlord->status);
    }

    /**
     * Assert closing an open recovery window records one security fact.
     */
    public function testClosesAnOpenRecoveryWindow(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');
        $tenant = $this->app
            ->make(ArchiveTenant::class)
            ->handle($this->tenant(TenantStatus::Active));
        CarbonImmutable::setTestNow('2026-07-27 12:00:00');
        $dispatched = null;

        $this->app->make('events')->listen(
            TenantEarlyPurgeAuthorized::class,
            static function (TenantEarlyPurgeAuthorized $event) use (&$dispatched): void {
                $dispatched = $event;
            },
        );

        $closed = $this->app
            ->make(CloseRecoveryWindow::class)
            ->handle($tenant);

        $this->assertSame(
            CarbonImmutable::now()->getTimestamp(),
            $closed->purge_eligible_at?->getTimestamp(),
        );
        $this->assertInstanceOf(
            TenantEarlyPurgeAuthorized::class,
            $dispatched,
        );
    }

    /**
     * Assert both recovery actions reject at and after the persisted deadline.
     *
     * @param class-string $action
     */
    #[DataProvider('closedRecoveryWindowCases')]
    public function testRejectsRecoveryAtOrAfterTheDeadline(
        string $action,
        int $secondsAfterDeadline,
    ): void {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');
        $tenant = $this->tenant(TenantStatus::Archived);
        $deadline = $tenant->purge_eligible_at;
        $archivedAt = $tenant->archived_at;
        CarbonImmutable::setTestNow($deadline?->addSeconds($secondsAfterDeadline));

        try {
            $this->app->make($action)->handle($tenant);
            $this->fail("Expected [{$action}] to reject a closed recovery window.");
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                'recovery window has closed',
                $exception->getMessage(),
            );
        }

        $fresh = $tenant->fresh();
        $this->assertSame(TenantStatus::Archived, $fresh->status);
        $this->assertTrue($fresh->archived_at?->equalTo($archivedAt) ?? false);
        $this->assertTrue(
            $fresh->purge_eligible_at?->equalTo($deadline) ?? false,
        );
        $this->assertNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );
    }

    /**
     * Provide closed recovery-window cases.
     *
     * @return array<string, array{class-string, int}>
     */
    public static function closedRecoveryWindowCases(): array
    {
        return [
            'restore at deadline' => [RestoreTenant::class, 0],
            'restore after deadline' => [RestoreTenant::class, 1],
            'close at deadline' => [CloseRecoveryWindow::class, 0],
            'close after deadline' => [CloseRecoveryWindow::class, 1],
        ];
    }

    /**
     * Assert actions validate the authoritative locked row instead of stale input.
     */
    public function testValidatesTheAuthoritativeLockedRow(): void
    {
        $stale = $this->tenant(TenantStatus::Suspended);

        $this->app->make(ActivateTenant::class)->handle($stale);
        $this->assertSame(TenantStatus::Suspended, $stale->status);

        try {
            $this->app->make(ActivateTenant::class)->handle($stale);
            $this->fail('Expected the second activation to use the authoritative Active state.');
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                'Cannot move a tenant from [active] to [active]',
                $exception->getMessage(),
            );
        }

        $this->assertSame(TenantStatus::Active, $stale->fresh()->status);
    }

    /**
     * Assert effects and lease release wait for the true outermost commit.
     */
    public function testDefersEffectsAndLeaseReleaseUntilOutermostCommit(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $connection = $tenant->getConnection();
        $dispatched = null;

        $this->app->make('events')->listen(
            TenantArchived::class,
            static function (TenantArchived $event) use (&$dispatched): void {
                $dispatched = $event;
            },
        );

        $connection->beginTransaction();
        $updated = $this->app->make(ArchiveTenant::class)->handle($tenant);

        $this->assertSame(TenantStatus::Archived, $updated->status);
        $this->assertNull($dispatched);
        $this->assertSame(
            TenantStatus::Active,
            $tenancy->tenant()?->getTenantStatus(),
        );
        $this->assertNotNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );

        $connection->commit();

        $this->assertInstanceOf(TenantArchived::class, $dispatched);
        $this->assertSame(
            TenantStatus::Archived,
            $tenancy->tenant()?->getTenantStatus(),
        );
        $this->assertNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );
        $this->assertSame(TenantStatus::Archived, $tenant->fresh()->status);
    }

    /**
     * Assert rollback suppresses effects and releases the operation lease.
     */
    public function testSuppressesEffectsAndReleasesTheLeaseAfterOutermostRollback(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $connection = $tenant->getConnection();
        $dispatched = null;

        $this->app->make('events')->listen(
            TenantArchived::class,
            static function (TenantArchived $event) use (&$dispatched): void {
                $dispatched = $event;
            },
        );

        $connection->beginTransaction();
        $this->app->make(ArchiveTenant::class)->handle($tenant);

        $this->assertNull($dispatched);
        $this->assertSame(
            TenantStatus::Active,
            $tenancy->tenant()?->getTenantStatus(),
        );
        $this->assertNotNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );

        $connection->rollBack();

        $this->assertNull($dispatched);
        $this->assertSame(
            TenantStatus::Active,
            $tenancy->tenant()?->getTenantStatus(),
        );
        $this->assertNull(
            $this->lockStore->getLockRecord("tenancy:data:{$tenant->id}"),
        );
        $this->assertSame(TenantStatus::Active, $tenant->fresh()->status);
    }

    /**
     * Assert the archive action and archived factory state share one time contract.
     */
    public function testArchivedFactoryMatchesTheArchiveAction(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');
        config()->set('tenancy.purge.grace_days', 12);

        $archived = $this->app
            ->make(ArchiveTenant::class)
            ->handle($this->tenant(TenantStatus::Active));
        $fixture = Tenant::factory()->archived()->create();

        $this->assertSame($archived->status, $fixture->status);
        $this->assertTrue(
            $archived->archived_at?->equalTo($fixture->archived_at) ?? false,
        );
        $this->assertTrue(
            $archived->purge_eligible_at?->equalTo($fixture->purge_eligible_at) ?? false,
        );
    }

    public function testTenantRootKeyCannotChangeAfterCreation(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);
        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('[id]');
        $tenant->update(['id' => (string) Str::uuid7()]);
    }

    /**
     * Create a tenant in the requested status.
     */
    protected function tenant(TenantStatus $status): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme-' . strtolower($status->value),
            'status' => $status === TenantStatus::Provisioning
                ? TenantStatus::Provisioning
                : TenantStatus::Active,
            'settings' => [],
        ]);

        if ($status === TenantStatus::Provisioning
            || $status === TenantStatus::Active) {
            return $tenant;
        }

        $now = CarbonImmutable::now();

        $tenant->withLifecycleMutation(function () use ($tenant, $status, $now): void {
            $tenant->status = $status;
            $tenant->archived_at = $status === TenantStatus::Archived
                ? $now
                : null;
            $tenant->purge_eligible_at = $status === TenantStatus::Archived
                ? $now->addDays(30)
                : null;
            $tenant->save();
        });

        return $tenant;
    }
}
