<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Countable;
use IteratorAggregate;
use Traversable;

use function is_callable;

/**
 * @template TKey
 * @template TValue
 *
 * @implements IteratorAggregate<TKey, TValue>
 */
class RewindableGenerator implements Countable, IteratorAggregate
{
    /**
     * The generator callback.
     *
     * @var callable(): Traversable<TKey, TValue>
     */
    protected $generator;

    /**
     * The number of tagged services.
     *
     * @var (callable(): int<0, max>)|int<0, max>
     */
    protected $count;

    /**
     * Create a new generator instance.
     *
     * @param callable(): Traversable<TKey, TValue> $generator
     * @param (callable(): int<0, max>)|int<0, max> $count
     */
    public function __construct(callable $generator, callable|int $count)
    {
        $this->count = $count;
        $this->generator = $generator;
    }

    /**
     * Get an iterator from the generator.
     *
     * @return Traversable<TKey, TValue>
     */
    public function getIterator(): Traversable
    {
        return ($this->generator)();
    }

    /**
     * Get the total number of tagged services.
     *
     * @return int<0, max>
     */
    public function count(): int
    {
        if (is_callable($count = $this->count)) {
            $this->count = $count();
        }

        return $this->count;
    }
}
