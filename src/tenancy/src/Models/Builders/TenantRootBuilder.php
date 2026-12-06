<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Builders;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;

use function in_array;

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
     * The tenant whose model-instance write this builder is performing.
     */
    private ?Tenant $persistingTenant = null;

    /**
     * Permit this builder's model-instance persistence SQL.
     *
     * @internal
     */
    public function allowInstancePersistence(Tenant $tenant): void
    {
        $this->persistingTenant = $tenant;
    }

    /**
     * Update tenant roots.
     */
    public function update(array $values): int
    {
        $model = $this->tenantForWrite('update');
        if ($model->lifecycleMutationAllowed()) {
            return parent::update($values);
        }

        // Check the stored state in the same statement: a loaded model can predate an archive.
        $this->where('status', '!=', TenantStatus::Archived)
            ->where(static function (Builder $query): void {
                $query->where('status', '!=', TenantStatus::Provisioning)->orWhereNull('imported_manifest_hash');
            });
        $affected = parent::update($values);

        if ($affected === 0) {
            $stored = $model->newModelQuery()->useWritePdo()->find($model->getKey(), ['status', 'imported_manifest_hash']);
            if ($stored !== null && Tenant::isWriteFrozenState($stored->getTenantStatus(), $stored->imported_manifest_hash)) {
                throw $stored->getTenantStatus() === TenantStatus::Archived
                    ? TenantArchivedException::forWrite($model::class)
                    : TenantLifecycleException::importShellWrite($model::class);
            }
        }

        return $affected;
    }

    /**
     * Update tenant roots with PostgreSQL's FROM syntax.
     */
    public function updateFrom(array $values): int
    {
        $this->tenantForWrite('updateFrom');

        return parent::updateFrom($values);
    }

    /**
     * Insert or update tenant roots.
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        $this->tenantForWrite('upsert');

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
        $this->tenantForWrite('incrementOrCreate');

        return parent::incrementOrCreate($attributes, $column, $default, $step, $extra);
    }

    /**
     * Increment a tenant-root column.
     */
    public function increment(Expression|string $column, mixed $amount = 1, array $extra = []): int
    {
        $this->tenantForWrite('increment');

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
        $this->tenantForWrite('incrementEach');

        return parent::incrementEach($columns, $extra);
    }

    /**
     * Decrement a tenant-root column.
     */
    public function decrement(Expression|string $column, mixed $amount = 1, array $extra = []): int
    {
        $this->tenantForWrite('decrement');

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
        $this->tenantForWrite('decrementEach');

        return parent::decrementEach($columns, $extra);
    }

    /**
     * Touch tenant-root timestamps.
     */
    public function touch(array|string|null $column = null): false|int
    {
        $this->tenantForWrite('touch');

        return parent::touch($column);
    }

    /**
     * Delete tenant roots.
     */
    public function delete(): mixed
    {
        $this->tenantForWrite('delete');

        return parent::delete();
    }

    /**
     * Force-delete tenant roots.
     */
    public function forceDelete(): mixed
    {
        $this->tenantForWrite('forceDelete');

        return parent::forceDelete();
    }

    /**
     * Forward calls while guarding query-builder mutations.
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (in_array($method, self::FORWARDED_QUERY_MUTATIONS, true)) {
            $this->tenantForWrite($method);
        }

        return parent::__call($method, $parameters);
    }

    /**
     * Return the tenant that authorized this instance write.
     */
    protected function tenantForWrite(string $method): Tenant
    {
        return $this->persistingTenant ?? throw TenantLifecycleException::rootBulkWrite($method);
    }
}
