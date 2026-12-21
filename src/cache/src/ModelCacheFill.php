<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Cache\Repository;

/**
 * @internal
 */
final class ModelCacheFill implements NonCopyableContext
{
    public bool $invalidated = false;

    /**
     * Track a fill while this coroutine owns its lock.
     */
    public function __construct(public readonly RefreshableLock $lock)
    {
    }

    /**
     * Resolve the writer only while the fill still owns the lock.
     *
     * @param null|Closure(): Repository $resolve
     */
    public function writer(Repository $cache, ?Closure $resolve): ?Repository
    {
        if ($this->invalidated || ! $this->lock->refresh()) {
            return null;
        }

        $writer = $resolve === null ? $cache : $resolve();

        return $this->invalidated ? null : $writer;
    }
}
