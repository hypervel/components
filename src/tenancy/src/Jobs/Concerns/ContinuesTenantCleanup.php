<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Jobs\Concerns;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Psr\Log\LoggerInterface;

use function intdiv;

trait ContinuesTenantCleanup
{
    /**
     * Cleaner classes are the available identity, so repeated instances share state.
     *
     * @var null|class-string<TenantExternalStateCleaner>
     */
    public ?string $blockedCleanupCleaner = null;

    public int $blockedCleanupPasses = 0;

    /**
     * Schedule the next cleanup pass before reporting a prolonged block.
     *
     * @param null|class-string<TenantExternalStateCleaner> $blockedCleaner
     */
    protected function continueCleanup(self $next, ?string $blockedCleaner, Dispatcher $dispatcher, LoggerInterface $logger): void
    {
        if ($blockedCleaner !== null) {
            $next->blockedCleanupCleaner = $blockedCleaner;
            $next->blockedCleanupPasses = $this->blockedCleanupCleaner === $blockedCleaner
                ? $this->blockedCleanupPasses + 1
                : 1;
        }

        $dispatcher->dispatch($next->delay($this->backoff[0]));

        if ($blockedCleaner !== null && $this->shouldReportBlockedCleanup($next->blockedCleanupPasses)) {
            $logger->warning(
                'Tenant external-state cleanup has made no progress for a prolonged period; automatic retry continues.',
                [
                    'tenant_key' => $this->tenantKey,
                    'operation_uuid' => $this->operationUuid,
                    'cleaner' => $blockedCleaner,
                    'blocked_deliveries' => $next->blockedCleanupPasses,
                    'minimum_blocked_seconds' => ($next->blockedCleanupPasses - 1) * $this->backoff[0],
                ],
            );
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
}
