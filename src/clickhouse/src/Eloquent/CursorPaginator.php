<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Eloquent;

use DateTimeInterface;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Pagination\CursorPaginator as BaseCursorPaginator;
use Hypervel\Support\Collection;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 * @template-covariant TCollection of Collection = Collection<array-key, mixed>
 *
 * @extends BaseCursorPaginator<TKey, TValue, TCollection>
 */
class CursorPaginator extends BaseCursorPaginator
{
    /**
     * Preserve timezone offsets and microseconds for ClickHouse datetime cursors.
     */
    protected function dateParameter(DateTimeInterface $date, Model $model, string $parameterName): string
    {
        return $date->format('Y-m-d\TH:i:s.uP');
    }
}
