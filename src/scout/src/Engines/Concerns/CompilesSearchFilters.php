<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines\Concerns;

use Hypervel\Scout\Builder;
use Hypervel\Support\Number;
use InvalidArgumentException;

use function is_finite;
use function preg_match;

trait CompilesSearchFilters
{
    protected function validateFieldName(string $field): void
    {
        if (! preg_match('/\A[\p{L}\p{M}\p{N}_-]+(?:\.[\p{L}\p{M}\p{N}_-]+)*\z/u', $field)) {
            throw new InvalidArgumentException('Use a single field name or dotted path. Pass engine expressions through options().');
        }
    }

    /**
     * @param Builder<*> $builder
     * @return list<string>
     */
    protected function buildSortFromOrderByClauses(Builder $builder): array
    {
        $sort = [];
        foreach ($builder->orders as $order) {
            $this->validateFieldName($order['column']);
            $sort[] = $order['column'] . ':' . $order['direction'];
        }

        return $sort;
    }

    protected function formatFilterFloat(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('Meilisearch and Typesense filters require finite floats.');
        }

        return Number::toString($value);
    }
}
