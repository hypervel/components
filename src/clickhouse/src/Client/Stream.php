<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Closure;
use Generator;
use Hypervel\Contracts\Container\Transient;
use IteratorAggregate;
use LogicException;

/**
 * @template TKey of array-key
 * @template TValue
 *
 * @implements IteratorAggregate<TKey, TValue>
 */
abstract class Stream implements IteratorAggregate, Transient
{
    /** @var null|Closure(): Generator<TKey, TValue> */
    protected ?Closure $factory;

    /** @var null|Generator<TKey, TValue> */
    protected ?Generator $iterator = null;

    protected bool $iterated = false;

    /**
     * Defer execution while keeping the consumer iterator outside this owner.
     *
     * @param Closure(): Generator<TKey, TValue> $factory
     * @param null|Closure(): void $closeSource
     */
    public function __construct(
        protected readonly StreamContext $context,
        Closure $factory,
        protected ?Closure $closeSource = null,
    ) {
        $this->factory = $factory;
    }

    /**
     * Acquire this stream's single consumer iterator without starting execution.
     *
     * @return Generator<TKey, TValue>
     */
    public function getIterator(): Generator
    {
        if ($this->iterated || $this->context->closed) {
            throw new LogicException('The ClickHouse response stream is closed or has already been consumed.');
        }

        $this->iterated = true;

        return $this->iterate();
    }

    /**
     * Release execution and join all attempt cleanup, including overlapping closes.
     */
    public function close(): void
    {
        try {
            $this->context->close();
        } finally {
            $this->factory = null;
            $this->iterator = null;

            try {
                if ($this->closeSource !== null) {
                    ($this->closeSource)();
                }
            } finally {
                $this->closeSource = null;
            }
        }
    }

    /**
     * Get the server-confirmed or locally assigned query identifier.
     */
    public function queryId(): string
    {
        return $this->context->response->queryId;
    }

    /**
     * Determine whether execution and response consumption completed successfully.
     */
    public function completed(): bool
    {
        return $this->context->response->completed;
    }

    /**
     * Advance the owned generator without retaining it in a suspended foreach frame.
     *
     * @return Generator<TKey, TValue>
     */
    protected function iterate(): Generator
    {
        try {
            $this->context->ensureOpen();
            // @phpstan-ignore callable.nonCallable (only the first iteration runs the factory and closing prevents iteration)
            $this->iterator = ($this->factory)();
            $this->factory = null;
            $this->context->ensureOpen();
            $this->iterator->rewind();

            while ($this->iterator?->valid()) {
                $this->context->ensureOpen();

                yield $this->iterator->key() => $this->iterator->current();

                $this->context->ensureOpen();
                $this->iterator->next();
            }

            // A mapped source can close normally while exhausting its delegate.
            // An external close instead detaches this generator before it returns.
            if ($this->iterator === null) {
                $this->context->ensureOpen();
            }
        } finally {
            $this->close();
        }
    }
}
