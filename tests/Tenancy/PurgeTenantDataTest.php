<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Purge\PurgeDeliveryResult;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Integrations\Scout\TenantScoutIndexPurger;
use Hypervel\Tenancy\Jobs\PurgeTenantData;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Psr\Log\LoggerInterface;

class PurgeTenantDataTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert a completed delivery releases both locks without dispatching.
     */
    public function testCompletesAndReleasesTheOperationLease(): void
    {
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->with('tenant-a', 'operation-a')
            ->returns($delivery)
            ->ordered();
        $locks->expects('restore')
            ->with('tenant-a', 'operation-a')
            ->returns($lease)
            ->ordered();
        $purger->expects('purge')
            ->with('tenant-a', 'operation-a', true, 'reviewed-plan')
            ->returns(new PurgeDeliveryResult(
                completed: true,
                initialStageCompleted: true,
            ));
        $lease->expects('release')->returns(true);
        $delivery->expects('release')->returns(true);
        $dispatcher->expects('dispatch')->never();

        $job->handle(
            $locks,
            $purger,
            $dispatcher,
            Double::for(LoggerInterface::class)->strict(),
        );
    }

    /**
     * Assert an incomplete delivery dispatches exactly one routed successor.
     */
    public function testDispatchesOneContinuationWithoutReleasingTheLease(): void
    {
        $job = $this->job()
            ->onConnection('data')
            ->onQueue('tenancy-data');
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery)
            ->ordered();
        $locks->expects('restore')
            ->returns($lease)
            ->ordered();
        $purger->expects('purge')
            ->returns(new PurgeDeliveryResult(
                completed: false,
                initialStageCompleted: true,
            ));
        $lease->expects('release')->never();
        $delivery->expects('release')->returns(true);
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(function (PurgeTenantData $continuation): bool {
                return $continuation->tenantKey === 'tenant-a'
                    && $continuation->operationUuid === 'operation-a'
                    && $continuation->planFingerprint === 'reviewed-plan'
                    && ! $continuation->initial
                    && $continuation->delay === null
                    && $continuation->timeout === 1800
                    && $continuation->tries === 7
                    && $continuation->backoff === [30, 480]
                    && $continuation->connection === 'data'
                    && $continuation->queue === 'tenancy-data';
            }))
            ->returns('job-id');

        $job->handle(
            $locks,
            $purger,
            $dispatcher,
            Double::for(LoggerInterface::class)->strict(),
        );
    }

    public function testChangedPlanFailsTheJobAndReleasesBothLocks(): void
    {
        $job = $this->job()->withFakeQueueInteractions();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $exception = TenantDataOperationException::purgePlanChanged('tenant-a');

        $locks->expects('acquireDelivery')->returns($delivery);
        $locks->expects('restore')->returns($lease);
        $purger->expects('purge')->throws($exception);
        $lease->expects('release')->returns(true);
        $delivery->expects('release')->returns(true);

        $this->expectExceptionObject($exception);

        try {
            $job->handle($locks, $purger, Double::for(Dispatcher::class)->strict(), Double::for(LoggerInterface::class)->strict());
        } finally {
            $job->assertFailedWith($exception);
        }
    }

    /**
     * Assert incomplete external cleanup retains and paces the initial stage.
     */
    public function testPacesAnIncompleteInitialStage(): void
    {
        $job = $this->job();
        $job->blockedCleanupCleaner = TenantExternalStateCleaner::class;
        $job->blockedCleanupPasses = 42;
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')->returns($delivery);
        $locks->expects('restore')->returns($lease);
        $purger->expects('purge')
            ->returns(new PurgeDeliveryResult(
                completed: false,
                initialStageCompleted: false,
            ));
        $lease->expects('release')->never();
        $delivery->expects('release')->returns(true);
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(function (PurgeTenantData $continuation): bool {
                return $continuation->initial
                    && $continuation->delay === 30
                    && $continuation->blockedCleanupCleaner === null
                    && $continuation->blockedCleanupPasses === 0;
            }))
            ->returns('job-id');

        $job->handle(
            $locks,
            $purger,
            $dispatcher,
            Double::for(LoggerInterface::class)->strict(),
        );
    }

    /**
     * Assert prolonged blocked cleanup warns only at derived doublings.
     */
    public function testReportsProlongedBlockedCleanupAtDerivedDoublings(): void
    {
        foreach ([
            0 => false,
            59 => false,
            60 => true,
            119 => false,
            120 => true,
            180 => false,
        ] as $previousPasses => $warningExpected) {
            $continuation = $this->dispatchBlockedContinuation(
                $previousPasses,
                $warningExpected,
            );

            $this->assertSame(
                $previousPasses + 1,
                $continuation->blockedCleanupPasses,
            );
        }

        foreach ([
            29 => false,
            30 => true,
            59 => false,
            60 => true,
        ] as $previousPasses => $warningExpected) {
            $continuation = $this->dispatchBlockedContinuation(
                previousPasses: $previousPasses,
                warningExpected: $warningExpected,
                firstBackoff: 60,
            );

            $this->assertSame(
                $previousPasses + 1,
                $continuation->blockedCleanupPasses,
            );
        }
    }

    /**
     * Assert a different blocking cleaner starts a fresh warning interval.
     */
    public function testRestartsBlockedCleanupTrackingForANewCleaner(): void
    {
        $continuation = $this->dispatchBlockedContinuation(
            previousPasses: 120,
            warningExpected: false,
            previousCleaner: TenantScoutIndexPurger::class,
        );

        $this->assertSame(
            TenantExternalStateCleaner::class,
            $continuation->blockedCleanupCleaner,
        );
        $this->assertSame(1, $continuation->blockedCleanupPasses);
    }

    /**
     * Assert a completed purge makes a lease-loss straggler a quiet success.
     */
    public function testLeaseLossReturnsQuietlyAfterDurableCompletion(): void
    {
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery)
            ->ordered();
        $locks->expects('restore')
            ->returns(null)
            ->ordered();
        $purger->expects('resumeCompletedPurge')
            ->with('tenant-a', 'operation-a')
            ->returns(new PurgeDeliveryResult(
                completed: true,
                initialStageCompleted: true,
            ));
        $purger->expects('purge')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        $this->job()->handle(
            $locks,
            $purger,
            $dispatcher,
            Double::for(LoggerInterface::class)->strict(),
        );
    }

    /**
     * Assert incomplete lease loss fails before any mutation.
     */
    public function testLeaseLossFailsWhenNoCompletionFactExists(): void
    {
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery)
            ->ordered();
        $locks->expects('restore')
            ->returns(null)
            ->ordered();
        $purger->expects('resumeCompletedPurge')->returns(null);
        $delivery->expects('release')->returns(true);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'Resume or restart it through the owning command',
        );

        $this->job()->handle(
            $locks,
            $purger,
            $dispatcher,
            Double::for(LoggerInterface::class)->strict(),
        );
    }

    /**
     * Assert a duplicate delivery is released with bounded backoff.
     */
    public function testDuplicateDeliveryReleasesWithoutDoingWork(): void
    {
        $job = $this->job()->withFakeQueueInteractions();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $locks->expects('acquireDelivery')->returns(null);
        $locks->expects('restore')->never();
        $purger->expects('purge')->never();
        $purger->expects('resumeCompletedPurge')->never();
        $dispatcher->expects('dispatch')->never();

        $job->handle(
            $locks,
            $purger,
            $dispatcher,
            Double::for(LoggerInterface::class)->strict(),
        );

        $job->assertReleased(30);
    }

    /**
     * Dispatch one blocked cleanup successor.
     *
     * @param class-string<TenantExternalStateCleaner> $previousCleaner
     */
    protected function dispatchBlockedContinuation(
        int $previousPasses,
        bool $warningExpected,
        string $previousCleaner = TenantExternalStateCleaner::class,
        int $firstBackoff = 30,
    ): PurgeTenantData {
        $job = $this->job($firstBackoff);
        $job->blockedCleanupCleaner = $previousCleaner;
        $job->blockedCleanupPasses = $previousPasses;
        $locks = Double::for(DataOperationLocks::class)->strict();
        $purger = Double::for(TenantPurger::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $logger = Double::for(LoggerInterface::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $continuation = null;

        $locks->expects('acquireDelivery')->returns($delivery);
        $locks->expects('restore')->returns($lease);
        $purger->expects('purge')
            ->returns(new PurgeDeliveryResult(
                completed: false,
                initialStageCompleted: false,
                blockedBy: TenantExternalStateCleaner::class,
            ));
        $lease->expects('release')->never();
        $delivery->expects('release')->returns(true);
        $dispatcher->expects('dispatch')
            ->with(Argument::capture($continuation))
            ->returns('job-id');

        if ($warningExpected) {
            $passes = $previousPasses + 1;
            $logger->expects('warning')
                ->with(
                    'Tenant external-state cleanup has made no progress for a prolonged period; automatic retry continues.',
                    [
                        'tenant_key' => 'tenant-a',
                        'operation_uuid' => 'operation-a',
                        'cleaner' => TenantExternalStateCleaner::class,
                        'blocked_deliveries' => $passes,
                        'minimum_blocked_seconds' => ($passes - 1)
                            * $firstBackoff,
                    ],
                );
        } else {
            $logger->expects('warning')->never();
        }

        $job->handle($locks, $purger, $dispatcher, $logger);

        $this->assertInstanceOf(PurgeTenantData::class, $continuation);
        $this->assertTrue($continuation->initial);
        $this->assertSame($firstBackoff, $continuation->delay);

        return $continuation;
    }

    /**
     * Create a purge-delivery job.
     */
    protected function job(int $firstBackoff = 30): PurgeTenantData
    {
        return new PurgeTenantData(
            'tenant-a',
            'operation-a',
            true,
            1800,
            7,
            [$firstBackoff, 480],
            'reviewed-plan',
        );
    }
}
