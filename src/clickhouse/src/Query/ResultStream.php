<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Generator;
use Hypervel\ClickHouse\Client\Stream;
use Hypervel\Support\Collection;
use LogicException;
use stdClass;

/**
 * @template TKey of array-key = int
 * @template TValue = stdClass
 *
 * @extends Stream<TKey, TValue>
 */
class ResultStream extends Stream
{
    /**
     * Transform rows lazily while retaining the source's metadata and cleanup.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return self<TKey, TMapValue>
     */
    public function mapRows(callable $callback): self
    {
        $source = $this;

        return new self(
            $this->context,
            static function () use ($source, $callback): Generator {
                foreach ($source as $key => $value) {
                    yield $key => $callback($value, $key);
                }
            },
            static fn () => $source->close(),
        );
    }

    /**
     * Apply collection callbacks per row, omitting empty replacements.
     *
     * @template TMapKey of array-key
     * @template TMapValue
     *
     * @param callable(Collection<int, TValue>): Collection<TMapKey, TMapValue> $callback
     * @return self<TKey, TMapValue>
     */
    public function afterQueryRows(callable $callback): self
    {
        $source = $this;

        return new self(
            $this->context,
            static function () use ($source, $callback): Generator {
                foreach ($source as $key => $value) {
                    $rows = $callback(new Collection([$value]));

                    if ($rows->isNotEmpty()) {
                        yield $key => $rows->first();
                    }
                }
            },
            static fn () => $source->close(),
        );
    }

    /**
     * Get the output columns once their metadata has arrived.
     *
     * @return list<Column>
     */
    public function columns(): array
    {
        return $this->context->response->columns
            ?? throw new LogicException('ClickHouse column metadata is not available before it has been received.');
    }

    /**
     * Get the raw aggregate row produced by WITH TOTALS, when requested.
     */
    public function totals(): ?stdClass
    {
        $this->ensureCompleted();

        return $this->context->response->totals;
    }

    /**
     * Get the per-column extremes, when requested.
     */
    public function extremes(): ?Extremes
    {
        $this->ensureCompleted();

        return $this->context->response->extremes;
    }

    /**
     * Get the final cumulative progress snapshot.
     */
    public function progress(): Progress
    {
        $this->ensureCompleted();

        return $this->context->response->progress();
    }

    /**
     * Get the completed query's server counters.
     */
    public function summary(): Summary
    {
        $this->ensureCompleted();

        return $this->context->response->summary();
    }

    /**
     * Get the server's pre-limit row estimate, not an exact pagination total.
     */
    public function rowsBeforeLimitAtLeast(): ?int
    {
        $this->ensureCompleted();

        return $this->context->response->rowsBeforeLimitAtLeast;
    }

    /**
     * Require successful exhaustion before exposing final response metadata.
     */
    protected function ensureCompleted(): void
    {
        if (! $this->completed()) {
            throw new LogicException('Final ClickHouse response metadata is only available after successful exhaustion.');
        }
    }
}
