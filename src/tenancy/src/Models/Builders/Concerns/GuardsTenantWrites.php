<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Builders\Concerns;

use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Support\TenantColumn;

use function array_key_exists;
use function array_keys;
use function array_map;
use function in_array;
use function is_array;
use function is_callable;
use function is_int;
use function is_string;
use function reset;

/**
 * Enforce tenant ownership and frozen-state rules on bulk Eloquent writes.
 *
 * Using builders receive the tenancy manager as their $tenancy property.
 */
trait GuardsTenantWrites
{
    /**
     * Insert tenant-owned rows.
     *
     * @param array<array-key, mixed> $values
     */
    public function insert(array $values): bool
    {
        return $this->baseQueryForWrite()->insert($this->ownedRows($values));
    }

    /**
     * Insert tenant-owned rows while ignoring errors.
     *
     * @param array<array-key, mixed> $values
     */
    public function insertOrIgnore(array $values): int
    {
        return $this->baseQueryForWrite()->insertOrIgnore($this->ownedRows($values));
    }

    /**
     * Insert tenant-owned rows and return the specified columns.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<string> $returning
     * @return Collection<int, object>
     */
    public function insertReturning(array $values, array $returning = ['*']): Collection
    {
        return $this->baseQueryForWrite()->insertReturning($this->ownedRows($values), $returning);
    }

    /**
     * Insert tenant-owned rows while ignoring conflicts and return inserted rows.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<string> $returning
     * @param null|non-empty-array<non-empty-string>|non-empty-string $uniqueBy
     * @return Collection<int, object>
     */
    public function insertOrIgnoreReturning(
        array $values,
        array $returning = ['*'],
        array|string|null $uniqueBy = null,
    ): Collection {
        return $this->baseQueryForWrite()->insertOrIgnoreReturning(
            $this->ownedRows($values),
            $returning,
            $uniqueBy,
        );
    }

    /**
     * Insert a tenant-owned row and return its key.
     *
     * @param array<array-key, mixed> $values
     */
    public function insertGetId(array $values, ?string $sequence = null): int|string
    {
        return $this->baseQueryForWrite()->insertGetId(
            $this->ownedRow($values),
            $sequence,
        );
    }

    /**
     * Reject an insert sourced from an arbitrary query.
     *
     * @param array<array-key, Expression|string> $columns
     * @param Closure|QueryBuilder|Builder<*>|string $query
     */
    #[Unsupported('Materialize and validate the source rows before insert().')]
    public function insertUsing(
        array $columns,
        Closure|QueryBuilder|Builder|string $query,
    ): int {
        throw $this->unsupported(
            'insertUsing',
            'Materialize and validate the source rows before insert(), or use a deliberate raw DB::table() operation.',
        );
    }

    /**
     * Reject an ignored insert sourced from an arbitrary query.
     *
     * @param array<array-key, Expression|string> $columns
     * @param Closure|QueryBuilder|Builder<*>|string $query
     */
    #[Unsupported('Materialize and validate the source rows before insertOrIgnore().')]
    public function insertOrIgnoreUsing(
        array $columns,
        Closure|QueryBuilder|Builder|string $query,
    ): int {
        throw $this->unsupported(
            'insertOrIgnoreUsing',
            'Materialize and validate the source rows before insertOrIgnore(), or use a deliberate raw DB::table() operation.',
        );
    }

    /**
     * Insert or update tenant-owned rows.
     */
    public function upsert(
        array $values,
        array|string $uniqueBy,
        ?array $update = null,
    ): int {
        $driver = $this->getModel()->getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            throw $this->unsupported(
                'upsert',
                'MySQL and MariaDB ignore the conflict target. Use scoped writes, updateOrInsert(), or deliberate raw SQL.',
            );
        }

        $tenantColumn = $this->tenantColumn();
        $uniqueColumns = (array) $uniqueBy;

        if (! in_array($tenantColumn, $uniqueColumns, true)) {
            $model = $this->getModel()::class;

            throw new TenancyException(
                "Tenant-scoped upsert on [{$model}] must include [{$tenantColumn}] in the conflict target.",
            );
        }

        if ($update === null && $values !== []) {
            $first = reset($values);
            $first = is_array($first) ? $first : $values;
            $update = [];

            foreach ($first as $column => $value) {
                if ($column !== $tenantColumn) {
                    $update[] = (string) $column;
                }
            }
        }

        $this->rejectOwnershipColumnPayload($update ?? []);

        // Only upsert accepts a list of column names alongside keyed assignments.
        foreach ($update ?? [] as $key => $column) {
            if (is_int($key) && is_string($column)) {
                $this->rejectOwnershipColumnName($column);
            }
        }

        return parent::upsert(
            $this->ownedRows($values),
            $uniqueBy,
            $update,
        );
    }

    /**
     * Insert or update one tenant-owned row.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(callable(bool): array<array-key, mixed>) $values
     */
    public function updateOrInsert(
        array $attributes,
        array|callable $values = [],
    ): bool {
        $tenantKey = $this->tenantKeyForBulkWrite();
        $tenantColumn = $this->tenantColumn();

        if ($tenantKey === null) {
            if (! array_key_exists($tenantColumn, $attributes)) {
                throw TenantContextMissingException::forBulkInsert(
                    $this->getModel()::class,
                );
            }
        } else {
            $given = $attributes[$tenantColumn] ?? null;

            if ($given !== null && $given !== $tenantKey) {
                throw TenantMismatchException::onCreate(
                    $this->getModel()::class,
                    $given,
                    $tenantKey,
                );
            }

            $attributes[$tenantColumn] = $tenantKey;
        }

        if (is_callable($values)) {
            $callback = $values;
            $values = function (bool $exists) use ($callback): array {
                $resolved = $callback($exists);
                $this->rejectOwnershipColumnPayload($resolved);

                return $resolved;
            };
        } else {
            $this->rejectOwnershipColumnPayload($values);
        }

        return $this->baseQueryForWrite()->updateOrInsert($attributes, $values);
    }

    /**
     * Update tenant-owned rows.
     */
    public function update(array $values): int
    {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnPayload($values);

        return parent::update($values);
    }

    /**
     * Update tenant-owned rows with PostgreSQL's FROM syntax.
     */
    public function updateFrom(array $values): int
    {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnPayload($values);

        return parent::updateFrom($values);
    }

    /**
     * Increment a tenant-owned column.
     */
    public function increment(
        string $column,
        mixed $amount = 1,
        array $extra = [],
    ): int {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnName($column);
        $this->rejectOwnershipColumnPayload($extra);

        return parent::increment($column, $amount, $extra);
    }

    /**
     * Increment several tenant-owned columns.
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnName(array_keys($columns));
        $this->rejectOwnershipColumnPayload($extra);

        return parent::incrementEach($columns, $extra);
    }

    /**
     * Decrement a tenant-owned column.
     */
    public function decrement(
        string $column,
        mixed $amount = 1,
        array $extra = [],
    ): int {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnName($column);
        $this->rejectOwnershipColumnPayload($extra);

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * Decrement several tenant-owned columns.
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnName(array_keys($columns));
        $this->rejectOwnershipColumnPayload($extra);

        return parent::decrementEach($columns, $extra);
    }

    /**
     * Delete tenant-owned rows.
     */
    public function delete(): mixed
    {
        $this->guardBulkWrite();

        return parent::delete();
    }

    /**
     * Force-delete tenant-owned rows while retaining the tenant predicate.
     */
    public function forceDelete(): mixed
    {
        $this->guardBulkWrite();

        return $this->baseQueryForWrite()->delete();
    }

    /**
     * Return a builder carrying the scopes that tenant forceDelete() retains.
     *
     * @internal
     */
    public function applyForceDeleteScopes(): static
    {
        return $this->applyScopes()->withoutGlobalScopes();
    }

    /**
     * Touch tenant-owned rows.
     */
    public function touch(array|string|null $column = null): false|int
    {
        $this->guardBulkWrite();
        $this->rejectOwnershipColumnName($column);

        return parent::touch($column);
    }

    /**
     * Reject whole-table truncation.
     */
    #[Unsupported('Use a tenant-scoped delete() or a raw DB::table() operation for whole-table maintenance.')]
    public function truncate(): void
    {
        throw $this->unsupported(
            'truncate',
            'Use a deliberate raw DB::table() operation for whole-table maintenance.',
        );
    }

    /**
     * Add current ownership to an insert payload.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    protected function ownedRow(array $values): array
    {
        $tenantColumn = $this->tenantColumn();
        $tenantKey = $this->tenantKeyForBulkWrite();
        $given = $values[$tenantColumn] ?? null;

        if ($tenantKey === null) {
            if ($given === null) {
                throw TenantContextMissingException::forBulkInsert(
                    $this->getModel()::class,
                );
            }

            return $values;
        }

        if ($given !== null && $given !== $tenantKey) {
            throw TenantMismatchException::onCreate(
                $this->getModel()::class,
                $given,
                $tenantKey,
            );
        }

        $values[$tenantColumn] = $tenantKey;

        return $values;
    }

    /**
     * Add current ownership to every insert payload.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    protected function ownedRows(array $values): array
    {
        if ($values === []) {
            return [];
        }

        if (! is_array(reset($values))) {
            return $this->ownedRow($values);
        }

        return array_map(
            fn (array $row): array => $this->ownedRow($row),
            $values,
        );
    }

    private function baseQueryForWrite(): QueryBuilder
    {
        $this->ensureWritableConnection();

        return $this->toBase();
    }

    /**
     * Guard a bulk update or delete.
     */
    protected function guardBulkWrite(): void
    {
        $this->tenantKeyForBulkWrite();
    }

    /**
     * Return the current tenant key for a bulk write.
     */
    protected function tenantKeyForBulkWrite(): ?string
    {
        if ($this->tenancy->isBypassed()) {
            return null;
        }

        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forWrite(
                $this->getModel()::class,
            );

        $this->tenancy->ensureTenantWriteAllowed($this->getModel()::class);

        return $tenantKey;
    }

    /**
     * Return the model's tenant key column.
     */
    private function tenantColumn(): string
    {
        return 'tenant_id';
    }

    /**
     * Reject ownership changes in update payloads.
     *
     * @param array<array-key, mixed> $values
     */
    protected function rejectOwnershipColumnPayload(array $values): void
    {
        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $this->rejectOwnershipColumnName($key);
            }
        }
    }

    /**
     * Reject assignments to the physical ownership column, including qualified names.
     *
     * @param null|array<int, array-key>|string $column
     */
    protected function rejectOwnershipColumnName(array|string|null $column): void
    {
        foreach (Arr::wrap($column) as $name) {
            if (! is_string($name)) {
                continue;
            }

            if (TenantColumn::isOwnershipColumn($name)) {
                throw TenantMismatchException::onOwnershipColumnWrite(
                    $this->getModel()::class,
                    $this->tenantColumn(),
                    $this->tenancy->tenantKey() ?? 'bypass',
                );
            }
        }
    }

    /**
     * Create an exception for an unsupported bulk write.
     */
    protected function unsupported(string $method, string $remediation): TenancyException
    {
        $model = $this->getModel()::class;

        return new TenancyException(
            "Tenant-scoped bulk operation [{$method}] is unsafe on [{$model}]. {$remediation}",
        );
    }
}
