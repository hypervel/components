<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Cache\RefreshableLock;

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
}
