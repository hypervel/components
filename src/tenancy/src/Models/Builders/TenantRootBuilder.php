<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Builders;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;

/**
 * Restrict tenant-root writes to lifecycle-owned model persistence.
 *
 * @template TModel of Model
 * @extends Builder<TModel>
 */
class TenantRootBuilder extends Builder
{
    /**
     * Query-builder mutations reached through Eloquent's forwarding boundary.
     *
     * @var list<string>
     */
    private const array FORWARDED_QUERY_MUTATIONS = [
        'insert',
        'insertOrIgnore',
        'insertOrIgnoreReturning',
        'insertGetId',
        'insertUsing',
        'insertOrIgnoreUsing',
        'updateOrInsert',
        'truncate',
    ];

    /**
     * Whether this exact builder owns one model-instance persistence call.
     */
    private bool $allowsInstancePersistence = false;

    /**
     * Permit this builder's model-instance persistence SQL.
     *
     * @internal
     */
    public function allowInstancePersistence(): void
    {
        $this->allowsInstancePersistence = true;
    }

    /**
     * Update tenant roots.
     */
    public function update(array $values): int
    {
        $this->reject('update');

        return parent::update($values);
    }

    /**
     * Update tenant roots with PostgreSQL's FROM syntax.
     */
    public function updateFrom(array $values): int
    {
        $this->reject('updateFrom');

        return parent::updateFrom($values);
    }

    /**
     * Insert or update tenant roots.
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        $this->reject('upsert');

        return parent::upsert($values, $uniqueBy, $update);
    }

    /**
     * Increment or create a tenant root.
     */
    public function incrementOrCreate(
        array $attributes,
        string $column = 'count',
        float|int $default = 1,
        float|int $step = 1,
        array $extra = [],
    ): Model {
        $this->reject('incrementOrCreate');

        return parent::incrementOrCreate($attributes, $column, $default, $step, $extra);
    }

    /**
     * Increment a tenant-root column.
     */
    public function increment(Expression|string $column, mixed $amount = 1, array $extra = []): int
    {
        $this->reject('increment');

        return parent::increment($column, $amount, $extra);
    }

    /**
     * Increment several tenant-root columns.
     *
     * @param array<string, float|int|numeric-string> $columns
     * @param array<string, mixed> $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->reject('incrementEach');

        return parent::incrementEach($columns, $extra);
    }

    /**
     * Decrement a tenant-root column.
     */
    public function decrement(Expression|string $column, mixed $amount = 1, array $extra = []): int
    {
        $this->reject('decrement');

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * Decrement several tenant-root columns.
     *
     * @param array<string, float|int|numeric-string> $columns
     * @param array<string, mixed> $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->reject('decrementEach');

        return parent::decrementEach($columns, $extra);
    }

    /**
     * Touch tenant-root timestamps.
     */
    public function touch(array|string|null $column = null): false|int
    {
        $this->reject('touch');

        return parent::touch($column);
    }

    /**
     * Delete tenant roots.
     */
    public function delete(): mixed
    {
        $this->reject('delete');

        return parent::delete();
    }

    /**
     * Force-delete tenant roots.
     */
    public function forceDelete(): mixed
    {
        $this->reject('forceDelete');

        return parent::forceDelete();
    }

    /**
     * Forward calls while guarding query-builder mutations.
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (in_array($method, self::FORWARDED_QUERY_MUTATIONS, true)) {
            $this->reject($method);
        }

        return parent::__call($method, $parameters);
    }

    /**
     * Reject a root bulk write unless this exact builder belongs to model persistence.
     */
    protected function reject(string $method): void
    {
        if (! $this->allowsInstancePersistence) {
            throw TenantLifecycleException::rootBulkWrite($method);
        }
    }
}
