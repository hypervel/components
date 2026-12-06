<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;

use function array_diff_key;
use function array_flip;
use function array_key_exists;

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
        $read = function () use ($tenantKey, $subject): ?array {
            $grant = $this->tenancy->withoutTenantScope(
                fn (): ?TenantAccessGrant => $this->newGrantModel()->newQuery()->useWritePdo()
                    ->where('tenant_id', $tenantKey)
                    ->where('subject_type', $subject->getMorphClass())
                    ->where('subject_id', (string) $subject->getKey())
                    ->first(),
            );

            return $grant !== null && $grant->is_active ? [
                'grant_type' => $grant->grant_type,
                'is_active' => true,
            ] : null;
        };

        if ($this->cache->hasApplicableTransaction($this->newGrantModel(...))) {
            return $this->decodeRecord($read());
        }

        $memo = $this->memo();

        if (array_key_exists($cacheKey, $memo)) {
            return $memo[$cacheKey];
        }

        $cached = $this->cache->remember($cacheKey, $this->newGrantModel(...), $read);
        $record = $this->decodeRecord($cached);
        $this->remember($cacheKey, $record);

        return $record;
    }

    /**
     * Invalidate a changed grant after commit without loading its subject.
     */
    public function forgetGrant(TenantAccessGrant $grant): void
    {
        $cacheKey = $this->subjectCacheKey($grant->tenant_id, $grant->subject_type, $grant->subject_id);

        $grant->getConnection()->afterCommitOrNow(
            fn () => $this->forgetMany([$cacheKey]),
        );
    }

    /**
     * Forget committed grants from this request and the shared store.
     *
     * @param list<string> $keys
     */
    public function forgetMany(array $keys): void
    {
        CoroutineContext::set(self::MEMO_CONTEXT_KEY, array_diff_key($this->memo(), array_flip($keys)));
        $this->cache->forget($keys);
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
    private function decodeRecord(?array $value): ?TenantAccessGrantRecord
    {
        return $value === null ? null : new TenantAccessGrantRecord($value['grant_type'], $value['is_active']);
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
