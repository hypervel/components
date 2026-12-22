<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Jobs\Concerns;

use Hypervel\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

use function intdiv;
use function str_starts_with;
use function strlen;
use function substr;

trait ContinuesTenantDataOperation
{
    public ?string $blockedBy = null;

    public int $blockedPasses = 0;

    /**
     * Schedule the next pass before reporting a prolonged block.
     */
    protected function continueAfterBackoff(self $next, ?string $blockedBy, Dispatcher $dispatcher, LoggerInterface $logger): void
    {
        if ($blockedBy !== null) {
            $next->blockedBy = $blockedBy;
            $next->blockedPasses = $this->blockedBy === $blockedBy
                ? $this->blockedPasses + 1
                : 1;
        }

        $dispatcher->dispatch($next->delay($this->backoff[0]));

        if ($blockedBy !== null && $this->shouldReportBlock($next->blockedPasses)) {
            $dataset = str_starts_with($blockedBy, 'participant:');
            $logger->warning(
                $dataset
                    ? 'Tenant dataset processing is blocked. Automatic retry continues.'
                    : 'Tenant external-state cleanup has made no progress for a prolonged period; automatic retry continues.',
                [
                    'tenant_key' => $this->tenantKey,
                    'operation_uuid' => $this->operationUuid,
                    ($dataset ? 'participant' : 'cleaner') => $dataset ? substr($blockedBy, strlen('participant:')) : $blockedBy,
                    'blocked_deliveries' => $next->blockedPasses,
                    'minimum_blocked_seconds' => ($next->blockedPasses - 1) * $this->backoff[0],
                ],
            );
        }
    }

    /**
     * Determine whether to report the current run of blocked deliveries.
     */
    protected function shouldReportBlock(int $passes): bool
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
}
