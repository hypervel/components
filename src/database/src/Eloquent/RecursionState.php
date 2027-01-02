<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Context\NonCopyableContext;
use WeakMap;

/**
 * The recursion cache of one coroutine.
 *
 * The cache follows one call stack, so it is not copied to child coroutines. A child that shared
 * it would take a model its parent is in the middle of converting for one in its own call stack.
 *
 * @internal
 */
class RecursionState implements NonCopyableContext
{
    /**
     * The values of the methods being called recursively, by object.
     *
     * @var WeakMap<object, array<string, mixed>>
     */
    public WeakMap $cache;

    /** @var array<string, true> */
    public array $touchingRows = [];

    /** @var array<int, true> */
    public array $pendingInsertTouches = [];

    /**
     * Create the recursion state of one coroutine.
     */
    public function __construct()
    {
        $this->cache = new WeakMap;
    }
}
