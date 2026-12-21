<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Support\Collection;
use stdClass;

/**
 * @template TKey of array-key = int
 * @template TValue = stdClass
 */
readonly class Result implements Transient
{
    /**
     * Capture buffered rows and the metadata of a completed query.
     *
     * @param Collection<TKey, TValue> $rows
     * @param list<Column> $columns
     */
    public function __construct(
        protected Collection $rows,
        protected array $columns,
        protected string $queryId,
        protected ?stdClass $totals = null,
        protected ?Extremes $extremes = null,
        protected Progress $progress = new Progress,
        protected Summary $summary = new Summary,
        protected ?int $rowsBeforeLimitAtLeast = null,
    ) {
    }

    /**
     * Get the query's buffered rows.
     *
     * @return Collection<TKey, TValue>
     */
    public function rows(): Collection
    {
        return $this->rows;
    }

    /**
     * Transform the row collection once, preserving its replacement type and query metadata.
     *
     * @template TMapKey of array-key
     * @template TMapValue
     *
     * @param callable(Collection<TKey, TValue>): Collection<TMapKey, TMapValue> $callback
     * @return self<TMapKey, TMapValue>
     */
    public function mapRows(callable $callback): self
    {
        return $this->withRows($callback($this->rows));
    }

    /**
     * Replace the buffered rows while retaining the query metadata.
     *
     * @template TRowKey of array-key
     * @template TRow
     *
     * @param Collection<TRowKey, TRow> $rows
     * @return self<TRowKey, TRow>
     *
     * @internal
     */
    public function withRows(Collection $rows): self
    {
        return new self(
            $rows,
            $this->columns,
            $this->queryId,
            $this->totals,
            $this->extremes,
            $this->progress,
            $this->summary,
            $this->rowsBeforeLimitAtLeast,
        );
    }

    /**
     * Get the output columns in server order.
     *
     * @return list<Column>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * Get the raw aggregate row produced by WITH TOTALS, when requested.
     */
    public function totals(): ?stdClass
    {
        return $this->totals;
    }

    /**
     * Get the per-column extremes, when requested.
     */
    public function extremes(): ?Extremes
    {
        return $this->extremes;
    }

    /**
     * Get the final cumulative progress snapshot.
     */
    public function progress(): Progress
    {
        return $this->progress;
    }

    /**
     * Get the completed query's server counters.
     */
    public function summary(): Summary
    {
        return $this->summary;
    }

    /**
     * Get the server's pre-limit row estimate, not an exact pagination total.
     */
    public function rowsBeforeLimitAtLeast(): ?int
    {
        return $this->rowsBeforeLimitAtLeast;
    }

    /**
     * Get the query identifier.
     */
    public function queryId(): string
    {
        return $this->queryId;
    }
}
