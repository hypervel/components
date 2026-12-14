<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\Support\Concerns\ValidatesAuthenticatableIdentifiers;

class TenantAccessGrantRepository
{
    use ValidatesAuthenticatableIdentifiers;

    /**
     * Create the tenant access-grant repository.
     */
    public function __construct(
        protected TenantAccessCache $accessCache,
        protected Repository $config,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Find an active access grant for one tenant-subject pair.
     */
    public function find(
        Model $subject,
        TenantContract|string $tenant,
    ): ?TenantAccessGrantRecord {
        $subjectId = $this->canonicalModelKey($subject);

        if ($subjectId === null) {
            return null;
        }

        $tenantKey = $tenant instanceof TenantContract
            ? $tenant->getTenantKey()
            : $tenant;
        $cacheKey = $this->subjectCacheKey($tenantKey, $subject->getMorphClass(), $subjectId);
        $cached = $this->accessCache->remember(
            $cacheKey,
            $this->newGrantModel(...),
            function () use ($tenantKey, $subject, $subjectId): ?array {
                $grant = $this->tenancy->withoutTenantScope(
                    fn (): ?TenantAccessGrant => $this->newGrantModel()->newQuery()->useWritePdo()
                        ->where('tenant_id', $tenantKey)
                        ->where('subject_type', $subject->getMorphClass())
                        ->where('subject_id', $subjectId)
                        ->first(),
                );

                return $grant !== null && $grant->is_active ? [
                    'grant_type' => $grant->grant_type,
                    'is_active' => true,
                ] : null;
            },
        );

        return $this->decodeRecord($cached);
    }

    /**
     * Return a page of active customer tenants this subject may access.
     *
     * @return CursorPaginator<int, Tenant, Collection<int, Tenant>>
     */
    public function accessibleTenants(
        Model $subject,
        int $perPage = 20,
        string $cursorName = 'cursor',
        Cursor|string|null $cursor = null,
    ): CursorPaginator {
        $subjectId = $this->canonicalModelKey($subject);
        $tenantModel = $this->newTenantModel();
        $tenantsTable = $tenantModel->getTable();
        $tenantKeyName = $tenantModel->getKeyName();

        if ($subjectId === null) {
            /** @var CursorPaginator<int, Tenant, Collection<int, Tenant>> $empty */
            $empty = new CursorPaginator(
                new Collection,
                $perPage,
                $cursor instanceof Cursor ? $cursor : null,
                [
                    'path' => Paginator::resolveCurrentPath(),
                    'cursorName' => $cursorName,
                    'parameters' => ["{$tenantsTable}.name", "{$tenantsTable}.{$tenantKeyName}"],
                ],
            );

            return $empty;
        }

        $grantsTable = $this->newGrantModel()->getTable();
        $subjectType = $subject->getMorphClass();

        return $this->tenancy->withoutTenantScope(
            static function () use (
                $tenantModel,
                $tenantsTable,
                $tenantKeyName,
                $grantsTable,
                $subjectType,
                $subjectId,
                $perPage,
                $cursorName,
                $cursor,
            ): CursorPaginator {
                /** @var CursorPaginator<int, Tenant, Collection<int, Tenant>> */
                return $tenantModel->newQuery()
                    ->join($grantsTable, static function (JoinClause $join) use (
                        $grantsTable,
                        $tenantsTable,
                        $tenantKeyName,
                        $subjectType,
                        $subjectId,
                    ): void {
                        $join->on("{$grantsTable}.tenant_id", '=', "{$tenantsTable}.{$tenantKeyName}")
                            ->where("{$grantsTable}.subject_type", '=', $subjectType)
                            ->where("{$grantsTable}.subject_id", '=', $subjectId)
                            ->where("{$grantsTable}.is_active", '=', true);
                    })
                    ->where("{$tenantsTable}.{$tenantKeyName}", '!=', Tenant::LANDLORD_KEY)
                    ->where("{$tenantsTable}.status", TenantStatus::Active->value)
                    ->orderBy("{$tenantsTable}.name")
                    ->orderBy("{$tenantsTable}.{$tenantKeyName}")
                    ->cursorPaginate($perPage, ["{$tenantsTable}.*"], $cursorName, $cursor);
            },
        );
    }

    /**
     * Invalidate a changed grant after commit without loading its subject.
     */
    public function forgetGrant(TenantAccessGrant $grant): void
    {
        $subjectId = $this->normalizeIdentifier($grant->subject_id);

        if ($subjectId === null) {
            return;
        }

        $cacheKey = $this->subjectCacheKey($grant->tenant_id, $grant->subject_type, $subjectId);

        $this->accessCache->forgetAfterCommit($grant->getConnection(), [$cacheKey]);
    }

    /**
     * Forget committed grants from this request and the shared store.
     *
     * @param list<string> $keys
     */
    public function forgetMany(array $keys): void
    {
        $this->accessCache->forget($keys);
    }

    /**
     * Return the cache key for a stored subject identity.
     */
    public function subjectCacheKey(string $tenantKey, string $subjectType, int|string $subjectId): string
    {
        return "tenancy:v1:g:{$tenantKey}:{$subjectType}:{$subjectId}";
    }

    /**
     * Return the configured access-grant model.
     */
    protected function newGrantModel(): TenantAccessGrant
    {
        $class = $this->config->string('tenancy.access_grants.model');

        return new $class;
    }

    /**
     * Return the configured tenant model.
     */
    protected function newTenantModel(): Tenant
    {
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }

    /**
     * Decode one positive access-grant cache record.
     *
     * @param null|array{grant_type: ?string, is_active: bool} $value
     */
    private function decodeRecord(?array $value): ?TenantAccessGrantRecord
    {
        return $value === null ? null : new TenantAccessGrantRecord($value['grant_type'], $value['is_active']);
    }
}
