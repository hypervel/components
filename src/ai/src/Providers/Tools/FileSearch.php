<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers\Tools;

use Closure;
use Hypervel\Ai\Store;

use function array_map;
use function array_values;
use function is_array;

class FileSearch extends ProviderTool
{
    /**
     * The file search filters.
     *
     * @var array<int, array{type: 'eq'|'in'|'ne'|'nin', key: string, value: mixed}>
     */
    public array $filters = [];

    /**
     * Create a new file search tool instance.
     *
     * @param array<int, Store|string> $stores
     * @param null|array<array-key, mixed>|(Closure(FileSearchQuery): mixed) $where
     */
    public function __construct(
        public array $stores,
        Closure|array|null $where = null,
    ) {
        $this->filters = $this->resolveFilters($where);
    }

    /**
     * Get the string store IDs assigned to the tool.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(
            fn (Store|string $store): string => $store instanceof Store ? $store->id : $store,
            array_values($this->stores),
        );
    }

    /**
     * Resolve the filters from the given value.
     *
     * @param null|array<array-key, mixed>|(Closure(FileSearchQuery): mixed) $where
     * @return array<int, array{type: 'eq'|'in'|'ne'|'nin', key: string, value: mixed}>
     */
    protected function resolveFilters(Closure|array|null $where): array
    {
        if ($where === null) {
            return [];
        }

        $query = new FileSearchQuery;

        if (is_array($where)) {
            foreach ($where as $key => $value) {
                $query->where((string) $key, $value);
            }
        } else {
            $where($query);
        }

        return $query->toArray();
    }
}
