<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ReturnTypeWillChange;

use const PHP_INT_MAX;

/**
 * Serializable version of SplPriorityQueue.
 *
 * Also, provides predictable heap order for datums added with the same priority
 * (i.e., they will be emitted in the same order they are enqueued).
 *
 * @template TValue
 * @template TPriority
 * @extends \SplPriorityQueue<array{TPriority, int}, TValue>
 */
class SplPriorityQueue extends \SplPriorityQueue
{
    /**
     * Seed used to ensure queue order for items of the same priority.
     */
    protected int $serial = PHP_INT_MAX;

    /**
     * Insert a value with a given priority.
     *
     * The serial number preserves insertion order for equal priorities.
     *
     * @param TValue $value
     * @param TPriority $priority
     */
    #[ReturnTypeWillChange]
    public function insert(mixed $value, mixed $priority): bool
    {
        return parent::insert($value, [$priority, $this->serial--]);
    }

    /**
     * Serialize to an array.
     *
     * Each item follows the queue's extraction mode.
     *
     * @return list<array{data: TValue, priority: array{TPriority, int}}>|list<array{TPriority, int}>|list<TValue>
     */
    public function toArray(): array
    {
        $array = [];
        foreach (clone $this as $item) {
            $array[] = $item;
        }
        return $array;
    }
}
