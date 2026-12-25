<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Generator;
use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;
use IteratorAggregate;
use stdClass;

use function array_any;
use function array_diff_key;
use function array_flip;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_replace;
use function array_unique;
use function count;
use function implode;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use function str_starts_with;

/**
 * @implements IteratorAggregate<int, string>
 */
readonly class JsonEachRowEncoder extends BinaryJsonEncoder implements IteratorAggregate, Transient
{
    /**
     * @var list<string>
     */
    public array $columns;

    /**
     * Whether this source declares or requires pair-form Maps.
     */
    public bool $mapsAsPairs;

    /**
     * @var iterable<array-key, array<array-key, mixed>>
     */
    protected iterable $rows;

    /**
     * Prepare array batches without consuming a streaming row source.
     *
     * @param iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function __construct(iterable $rows, array $columns = [], bool $mapsAsPairs = false)
    {
        if (! array_is_list($columns)) {
            throw new InvalidArgumentException('Insert columns must be a list of unique names.');
        }

        foreach ($columns as $column) {
            if (! is_string($column) || $column === '') {
                throw new InvalidArgumentException('Insert column names must be nonempty strings.');
            }
        }

        if (count(array_unique($columns)) !== count($columns)) {
            throw new InvalidArgumentException('Insert columns must be a list of unique names.');
        }

        $expected = $columns === [] ? null : $columns;
        $columnKeys = null;

        if (is_array($rows)) {
            foreach ($rows as $key => $row) {
                $expected ??= array_map(strval(...), array_keys($row));
                $columnKeys ??= array_flip($expected);
                $this->validateRow($row, $columnKeys);
                $normalized = $this->normalizeArray($row, $mapsAsPairs, 0);

                if ($normalized !== $row) {
                    $rows[$key] = $normalized;
                }
            }
        }

        $this->rows = $rows;
        $this->columns = $expected ?? [];
        $this->mapsAsPairs = $mapsAsPairs;
    }

    /**
     * Encode rows using this source's declared or discovered Map mode.
     *
     * @return Generator<int, string>
     */
    public function getIterator(): Generator
    {
        return $this->encodeRows($this->mapsAsPairs);
    }

    /**
     * Encode prepared rows under the input mode shared by the entire request.
     *
     * @return Generator<int, string>
     */
    public function encodeRows(bool $mapsAsPairs): Generator
    {
        $columns = $this->columns === [] ? null : $this->columns;
        $columnKeys = null;
        $prefixes = null;
        $useJsonEncode = true;

        foreach ($this->rows as $row) {
            $columns ??= array_map(strval(...), array_keys($row));

            if ($columnKeys === null) {
                $columnKeys = array_flip($columns);
                // json_encode omits NUL-prefixed object properties, including valid column names.
                $useJsonEncode = ! array_any($columns, static fn (string $column): bool => str_starts_with($column, "\0"));
            }

            if (! is_array($this->rows)) {
                $this->validateRow($row, $columnKeys);
                $requiresPairs = $mapsAsPairs;
                $row = $this->normalizeArray($row, $requiresPairs, 0);

                if ($requiresPairs && ! $mapsAsPairs) {
                    throw new InvalidArgumentException('Declare pair-form Maps before streaming with InsertOptions::make()->mapsAsPairs() or the external table\'s mapsAsPairs option.');
                }
            }

            if ($useJsonEncode && $this->canUseJsonEncode($row)) {
                $encoded = json_encode((object) array_replace($columnKeys, $row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION);

                if ($encoded !== false) {
                    yield $encoded . "\n";

                    continue;
                }
            }

            // After an unsupported row, skip the scan and native attempt for this iteration.
            $useJsonEncode = false;
            $prefixes ??= array_map(fn (string $column): string => $this->encodeString($column) . ':', $columns);
            $members = [];

            foreach ($columns as $index => $column) {
                $members[] = $prefixes[$index] . $this->encodeValue($row[$column], $mapsAsPairs, 1);
            }

            yield '{' . implode(',', $members) . "}\n";
        }
    }

    /**
     * Determine whether native JSON can represent the normalized value's objects.
     *
     * @param array<array-key, mixed>|stdClass $value
     */
    protected function canUseJsonEncode(array|stdClass $value): bool
    {
        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($value as $entry) {
            if (is_array($entry) || $entry instanceof stdClass) {
                if (! $this->canUseJsonEncode($entry)) {
                    return false;
                }
            } elseif (is_object($entry)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Require the same column keys without imposing input key order.
     *
     * @param array<array-key, mixed> $row
     * @param array<array-key, int> $columnKeys
     */
    protected function validateRow(array $row, array $columnKeys): void
    {
        if (count($row) !== count($columnKeys) || array_diff_key($row, $columnKeys) !== []) {
            throw new InvalidArgumentException('Every insert row must contain exactly the same column keys.');
        }
    }
}
