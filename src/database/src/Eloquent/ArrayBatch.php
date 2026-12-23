<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Countable;
use Hypervel\Support\Collection as BaseCollection;

use function count;

/**
 * Keep the original rows and their matched owners until the reader knows which rows to serialize.
 *
 * @internal
 */
class ArrayBatch implements Countable
{
    /** @var array<array-key, array<int, ?Model>> */
    public array $relations = [];

    /**
     * Create a batch for one query.
     *
     * @param array<int, array<array-key, mixed>> $rows
     */
    public function __construct(
        public readonly Model $prototype,
        public readonly SerializationPlan $plan,
        public readonly array $rows,
    ) {
    }

    /**
     * Count the rows before serialization.
     */
    public function count(): int
    {
        return count($this->rows);
    }

    /**
     * Convert the requested rows in one pass so parents can share related models.
     *
     * @param null|array<int, array<array-key, mixed>> $rows
     * @return BaseCollection<int, array<array-key, mixed>>
     */
    public function toCollection(?array $rows = null): BaseCollection
    {
        $rows ??= $this->rows;
        $convert = fn (?SerializationPass $pass): array => $this->prototype->serializeAttributeRows($rows, $this->plan, $this->relations, $pass);

        return new BaseCollection(count($rows) < 2 ? $convert(SerializationPass::current()) : SerializationPass::run($convert));
    }
}
