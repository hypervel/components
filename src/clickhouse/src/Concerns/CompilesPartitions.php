<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Concerns;

use Hypervel\ClickHouse\Partition;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Grammar;

use function array_filter;
use function array_values;
use function is_array;
use function is_string;

/**
 * @phpstan-require-extends Grammar
 */
trait CompilesPartitions
{
    /**
     * Compile a partition value, tuple, exact ID, or trusted expression.
     */
    public function compilePartition(mixed $partition): string
    {
        if ($partition instanceof Partition) {
            return (is_string($partition->value) ? 'id ' : '') . $this->parameter($partition->value);
        }

        return is_array($partition)
            ? 'tuple(' . $this->parameterize($partition) . ')'
            : $this->parameter($partition);
    }

    /**
     * Preserve partition tuple members as individual bindings in SQL order.
     *
     * @return list<mixed>
     */
    public function prepareBindingsForPartition(mixed $partition): array
    {
        $value = $partition instanceof Partition ? $partition->value : $partition;

        return array_values(array_filter(is_array($value) ? $value : [$value], static fn (mixed $value): bool => ! $value instanceof Expression));
    }
}
