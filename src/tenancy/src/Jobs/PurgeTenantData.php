<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Jobs;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantPurgePlanChangedException;
use Psr\Log\LoggerInterface;

use function count;
use function intdiv;
use function min;

#[MaxExceptions(5)]
class PurgeTenantData implements NotTenantAware, ShouldQueue
{
    use Queueable;

    // Keep both properties declared with defaults instead of promoting them into
    // the constructor. Jobs queued by older code do not contain this state and
    // would otherwise deserialize with uninitialized properties.

    /**
     * Cleaner classes are the available identity, so repeated instances share state.
     *
     * @var null|class-string<TenantExternalStateCleaner>
     */
    public ?string $blockedCleanupCleaner = null;

    public int $blockedCleanupPasses = 0;

    /**
     * Create a tenant-purge delivery.
     *
     * @param list<int> $backoff
     */
    public function __construct(
        public string $tenantKey,
        public string $operationUuid,
        public bool $initial,
        public int $timeout,
        public int $tries,
        public array $backoff,
        public string $planFingerprint,
    ) {
    }

    /**
     * Run one bounded tenant-purge delivery.
     */
    public function handle(
        DataOperationLocks $locks,
        TenantPurger $purger,
        Dispatcher $dispatcher,
        LoggerInterface $logger,
    ): void {
        $delivery = $locks->acquireDelivery(
            $this->tenantKey,
            $this->operationUuid,
        );

        if ($delivery === null) {
            $this->release($this->releaseDelay());

            return;
        }

        try {
            $lease = $locks->restore(
                $this->tenantKey,
                $this->operationUuid,
            );

            if ($lease === null) {
                if (
                    $purger->resumeCompletedPurge(
                        $this->tenantKey,
                        $this->operationUuid,
                    ) !== null
                ) {
                    return;
                }

                throw TenantDataOperationException::leaseLost(
                    $this->tenantKey,
                    $this->operationUuid,
                );
            }

            try {
                $result = $purger->purge($this->tenantKey, $this->operationUuid, $this->initial, $this->planFingerprint);
            } catch (TenantPurgePlanChangedException $exception) {
                $lease->release();
                $this->fail($exception);

                throw $exception;
            }

            if ($result->completed) {
                $lease->release();

                return;
            }

            $blockedCleaner = $result->blockedBy;
            $blockedPasses = 0;

            if ($blockedCleaner !== null) {
                $blockedPasses = $this->blockedCleanupCleaner === $blockedCleaner
                    ? $this->blockedCleanupPasses + 1
                    : 1;
            }

            $next = (new self(
                $this->tenantKey,
                $this->operationUuid,
                ! $result->initialStageCompleted,
                $this->timeout,
                $this->tries,
                $this->backoff,
                $this->planFingerprint,
            ))
                ->onConnection($this->connection)
                ->onQueue($this->queue);
            $next->blockedCleanupCleaner = $blockedCleaner;
            $next->blockedCleanupPasses = $blockedPasses;

            if (! $result->initialStageCompleted) {
                $next->delay($this->backoff[0]);
            }

            $dispatcher->dispatch($next);

            if (
                $blockedCleaner !== null
                && $this->shouldReportBlockedCleanup($blockedPasses)
            ) {
                $logger->warning(
                    'Tenant external-state cleanup has made no progress for a prolonged period; automatic retry continues.',
                    [
                        'tenant_key' => $this->tenantKey,
                        'operation_uuid' => $this->operationUuid,
                        'cleaner' => $blockedCleaner,
                        'blocked_deliveries' => $blockedPasses,
                        'minimum_blocked_seconds' => ($blockedPasses - 1)
                            * $this->backoff[0],
                    ],
                );
            }
        } finally {
            $delivery->release();
        }
    }

    /**
     * Determine whether a blocked cleanup has reached an escalation boundary.
     */
    protected function shouldReportBlockedCleanup(int $passes): bool
    {
        $blockedIntervals = $passes - 1;
        $thresholdIntervals = intdiv(
            $this->timeout - 1,
            $this->backoff[0],
        ) + 1;

        // Zero is divisible by the threshold and also passes the bit test.
        if (
            $blockedIntervals < $thresholdIntervals
            || $blockedIntervals % $thresholdIntervals !== 0
        ) {
            return false;
        }

        $multiple = intdiv($blockedIntervals, $thresholdIntervals);

        return ($multiple & ($multiple - 1)) === 0;
    }

    /**
     * Return the configured delay for this delivery attempt.
     */
    protected function releaseDelay(): int
    {
        $index = min(
            $this->attempts() - 1,
            count($this->backoff) - 1,
        );

        return $this->backoff[$index];
    }
}
