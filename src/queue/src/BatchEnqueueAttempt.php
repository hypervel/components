<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Closure;
use Throwable;

use function array_fill_keys;
use function array_keys;

/**
 * An unmarked offset is definitely unsent and can be withdrawn. Mark uncertain
 * sends before calling the transport so a lost reply cannot finish the batch early.
 *
 * @internal
 */
class BatchEnqueueAttempt
{
    /** @var array<int, true> */
    private array $accepted = [];

    /** @var array<int, true> */
    private array $unknown = [];

    /**
     * Track only this call and the callbacks registered for it.
     *
     * @param Closure(list<int>): void $onDeferredRejection
     */
    public function __construct(
        public readonly Closure $onDeferredRejection,
        public readonly ?string $batchTransactionConnection,
    ) {
    }

    /**
     * Keep the weight of sends that may have reached the transport.
     *
     * @param array<int, decimal-int-string|int> $offsets
     */
    public function attempting(array $offsets): void
    {
        $this->unknown += array_fill_keys($offsets, true);
    }

    /**
     * Record a confirmed write before running any post-send listeners.
     *
     * @param array<int, decimal-int-string|int> $offsets
     */
    public function accepted(array $offsets): void
    {
        $this->accepted += array_fill_keys($offsets, true);
        $this->rejected($offsets);
    }

    /**
     * Clear uncertainty when the transport confirms rejection.
     *
     * @param array<int, decimal-int-string|int> $offsets
     */
    public function rejected(array $offsets): void
    {
        foreach ($offsets as $offset) {
            unset($this->unknown[$offset]);
        }
    }

    /**
     * Withdraw only jobs this deferred operation definitely did not publish.
     *
     * @param array<int, mixed> $jobs
     */
    public function releaseRejected(Throwable $failure, array $jobs): void
    {
        $rejected = $this->failed($failure, $jobs)->rejected;
        if ($rejected !== []) {
            ($this->onDeferredRejection)($rejected);
        }
    }

    /**
     * Classify the original offsets after a failure.
     *
     * @param array<int, mixed> $jobs
     */
    public function failed(Throwable $failure, array $jobs): BatchEnqueueResult
    {
        return BatchEnqueueResult::failed($failure, $jobs, array_keys($this->accepted), array_keys($this->unknown));
    }
}
