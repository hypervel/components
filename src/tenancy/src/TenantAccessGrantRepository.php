<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Models\TenantAccessGrant;

class TenantAccessGrantRepository
{
    /**
     * The coroutine-local access-grant memo key.
     */
    public const string MEMO_CONTEXT_KEY = '__tenancy.access_grants';

    /**
     * Create the tenant access-grant repository.
     */
    public function __construct(
        protected TenancyCache $cache,
        protected Repository $config,
        protected ExceptionHandler $exceptions,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Find an active access grant for one tenant-subject pair.
     */
    public function find(
        Model $subject,
        Tenant|string $tenant,
    ): ?TenantAccessGrantRecord {
        $tenantKey = $tenant instanceof Tenant
            ? $tenant->getTenantKey()
            : $tenant;
        $cacheKey = $this->cacheKey($tenantKey, $subject);
        $memo = $this->memo();

        if (array_key_exists($cacheKey, $memo)) {
            return $memo[$cacheKey];
        }

        $cached = $this->cache->get($cacheKey);

        if ($cached === false) {
            $this->remember($cacheKey, null);

            return null;
        }

        if ($cached !== null) {
            $record = $this->decodeRecord($cached);

            if ($record === null) {
                $this->exceptions->report(new TenancyException(
                    "Invalid tenancy access-grant cache record at [{$cacheKey}]; the entry was discarded and the database was used.",
                ));
                $this->cache->forget($cacheKey);
            } else {
                $this->remember($cacheKey, $record);

                return $record;
            }
        }

        $grant = $this->tenancy->withoutTenantScope(
            fn (): ?TenantAccessGrant => $this->newGrantModel()
                ->newQuery()
                ->where('tenant_id', $tenantKey)
                ->where('subject_type', $subject->getMorphClass())
                ->where('subject_id', (string) $subject->getKey())
                ->first(),
        );

        if ($grant === null || ! $grant->is_active) {
            $this->cache->put($cacheKey, false, $this->cache->negativeTtl());
            $this->remember($cacheKey, null);

            return null;
        }

        $record = new TenantAccessGrantRecord(
            grantType: $grant->grant_type,
            isActive: true,
        );
        $this->cache->put($cacheKey, [
            'grant_type' => $record->grantType,
            'is_active' => true,
        ], $this->cache->ttl());
        $this->remember($cacheKey, $record);

        return $record;
    }

    /**
     * Forget one tenant-subject pair from every cache tier.
     */
    public function forget(
        string $tenantKey,
        Model $subject,
    ): void {
        $this->forgetCacheKey($this->cacheKey($tenantKey, $subject));
    }

    /**
     * Invalidate a deleted grant after commit without loading its subject.
     */
    public function forgetGrant(TenantAccessGrant $grant): void
    {
        $cacheKey = $this->subjectCacheKey($grant->tenant_id, $grant->subject_type, $grant->subject_id);

        $grant->getConnection()->afterCommitOrNow(
            fn () => $this->forgetCacheKey($cacheKey),
        );
    }

    /**
     * Forget a pair's local memo and shared entry.
     */
    protected function forgetCacheKey(string $cacheKey): void
    {
        $memo = $this->memo();
        unset($memo[$cacheKey]);
        CoroutineContext::set(self::MEMO_CONTEXT_KEY, $memo);

        $this->cache->forget($cacheKey);
    }

    /**
     * Return the pair's cache key.
     */
    public function cacheKey(
        string $tenantKey,
        Model $subject,
    ): string {
        return $this->subjectCacheKey($tenantKey, $subject->getMorphClass(), (string) $subject->getKey());
    }

    /**
     * Return the cache key for a stored subject identity.
     */
    protected function subjectCacheKey(string $tenantKey, string $subjectType, string $subjectId): string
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
     * Decode one positive access-grant cache record.
     */
    private function decodeRecord(mixed $value): ?TenantAccessGrantRecord
    {
        if (
            ! is_array($value)
            || count($value) !== 2
            || ! array_key_exists('grant_type', $value)
            || ! array_key_exists('is_active', $value)
            || ($value['grant_type'] !== null && ! is_string($value['grant_type']))
            || $value['is_active'] !== true
        ) {
            return null;
        }

        return new TenantAccessGrantRecord(
            grantType: $value['grant_type'],
            isActive: true,
        );
    }

    /**
     * Return the coroutine-local pair memo.
     *
     * @return array<string, ?TenantAccessGrantRecord>
     */
    protected function memo(): array
    {
        return CoroutineContext::get(self::MEMO_CONTEXT_KEY, []);
    }

    /**
     * Remember one pair in the coroutine-local memo.
     */
    protected function remember(
        string $key,
        ?TenantAccessGrantRecord $record,
    ): void {
        $memo = $this->memo();
        $memo[$key] = $record;
        CoroutineContext::set(self::MEMO_CONTEXT_KEY, $memo);
    }
}
