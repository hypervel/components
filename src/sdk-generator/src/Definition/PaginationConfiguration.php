<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use function array_map;
use function array_unique;
use function array_values;
use function ksort;
use function sort;
use function strtolower;

readonly class PaginationConfiguration
{
    /**
     * Retain the provider's pagination fields without a runtime path interpreter.
     *
     * @param array<'cursor'|'limit'|'offset'|'page'|'perPage', string> $parameters
     * @param list<int|string> $items
     * @param array<string, array{header: string}|array{path: list<int|string>}> $fields
     * @param list<null|bool|float|int|string> $terminalValues
     * @param list<int> $emptyStatuses
     */
    public function __construct(
        public PaginationStrategy $strategy,
        public array $parameters,
        public array $items,
        public array $fields,
        public int $firstPage,
        public ?int $perPageLimit,
        public array $terminalValues,
        public bool $stopWhenMissing,
        public string $nextRelation,
        public string $lastRelation,
        public array $emptyStatuses = [],
        public bool $emptyItemsWhenMissing = false,
    ) {
    }

    /**
     * Compare protocol behavior independently of setter order and header spelling.
     */
    public function key(): string
    {
        $fields = $this->fields;

        foreach ($fields as &$field) {
            if (isset($field['header'])) {
                $field['header'] = strtolower($field['header']);
            }
        }

        unset($field);
        ksort($fields, SORT_STRING);
        $terminals = array_values(array_unique(array_map(serialize(...), $this->terminalValues)));
        sort($terminals, SORT_STRING);

        return \serialize([
            $this->strategy,
            $this->parameters,
            $this->items,
            $fields,
            $this->firstPage,
            $this->perPageLimit,
            $terminals,
            $this->stopWhenMissing,
            $this->nextRelation,
            $this->lastRelation,
            $this->emptyStatuses,
            $this->emptyItemsWhenMissing,
        ]);
    }
}
