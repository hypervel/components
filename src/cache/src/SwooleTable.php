<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Cache\Exceptions\ValueTooLargeForColumnException;
use Swoole\Table;

use function sprintf;
use function strlen;

class SwooleTable extends Table
{
    /**
     * The table columns.
     *
     * @var array<string, array{int, int}>
     */
    protected array $columns;

    /**
     * Set the data type and size of the columns.
     */
    public function column(string $name, int $type, int $size = 0): bool
    {
        $this->columns[$name] = [$type, $size];

        return parent::column($name, $type, $size);
    }

    /**
     * Update a row of the table.
     *
     * @param array<string, mixed> $values
     */
    public function set(string $key, array $values): bool
    {
        foreach ($values as $column => $value) {
            if (! isset($this->columns[$column])) {
                continue;
            }

            [$type, $size] = $this->columns[$column];

            if ($type !== Table::TYPE_STRING) {
                continue;
            }

            $length = strlen($value);

            if ($length > $size) {
                // The value itself is left out: a cached secret would end up in logs and error pages.
                throw new ValueTooLargeForColumnException(sprintf(
                    'Value is too large for the [%s] column. It may be at most %d bytes but is %d bytes.',
                    $column,
                    $size,
                    $length
                ));
            }
        }

        return parent::set($key, $values);
    }
}
