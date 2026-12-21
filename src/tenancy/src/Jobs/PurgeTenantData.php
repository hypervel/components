<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Jobs;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantPurgePlanChangedException;
use Hypervel\Tenancy\Jobs\Concerns\ContinuesTenantDataOperation;
use Psr\Log\LoggerInterface;

use function count;
use function min;

#[MaxExceptions(5)]
class PurgeTenantData implements NotTenantAware, ShouldQueue
{
    use Queueable;
    use ContinuesTenantDataOperation;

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

            if ($result->initialStageCompleted) {
                $dispatcher->dispatch($next);
            } else {
                $this->continueAfterBackoff($next, $result->blockedBy, $dispatcher, $logger);
            }
        } finally {
            $delivery->release();
        }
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
