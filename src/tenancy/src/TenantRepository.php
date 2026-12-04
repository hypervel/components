<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;

class TenantRepository
{
    /**
     * Create the tenant repository.
     */
    public function __construct(
        protected TenancyCache $cache,
        protected Repository $config,
        protected ExceptionHandler $exceptions,
        protected DatabaseManager $database,
        protected TenantBindingFieldFormatter $bindingFields,
    ) {
    }

    /**
     * Find a tenant by its stable key.
     */
    public function findByKey(string $key): (TenantContract&Model)|null
    {
        if (! Tenant::isCanonicalKey($key)) {
            return null;
        }

        $cacheKey = $this->tenantCacheKey($key);
        $cached = $this->cache->get($cacheKey);

        if ($cached === false) {
            return null;
        }

        if (
            is_array($cached)
            && $this->isTenantSnapshot($cached, $key)
        ) {
            return $this->hydrate($cached);
        }

        if ($cached !== null) {
            $this->discardInvalidCacheRecord($cacheKey, 'snapshot');
        }

        $tenant = $this->newTenantQuery()->whereKey($key)->first();

        if ($tenant === null) {
            $this->cache->put(
                $this->tenantCacheKey($key),
                false,
                $this->cache->negativeTtl(),
            );

            return null;
        }

        $this->cacheTenant($tenant);

        return $tenant;
    }

    /**
     * Find a tenant by its public slug.
     */
    public function findBySlug(string $slug): (TenantContract&Model)|null
    {
        return $this->findByColumn('slug', strtolower($slug));
    }

    /**
     * Find a tenant by its stable key or public slug for operator tooling.
     */
    public function findByKeyOrSlug(string $value): (TenantContract&Model)|null
    {
        return $this->findByKey($value)
            ?? $this->findBySlug($value);
    }

    /**
     * Find a tenant by an exact serialized physical binding field.
     */
    public function findByColumn(
        string $field,
        string $value,
    ): (TenantContract&Model)|null {
        $cacheKey = $this->bindingCacheKey($field, $value);
        $cached = $this->cache->get($cacheKey);

        if ($cached === false) {
            return null;
        }

        if (is_string($cached)) {
            $tenant = $this->findByKey($cached);

            if (
                $tenant !== null
                && $this->bindingFields->format($tenant, $field) === $value
            ) {
                return $tenant;
            }

            $this->cache->forget($cacheKey);
        }

        $tenant = $this->newTenantQuery()->where($field, $value)->first();

        if (
            $tenant === null
            || $this->bindingFields->format($tenant, $field) !== $value
        ) {
            $this->cache->put($cacheKey, false, $this->cache->negativeTtl());

            return null;
        }

        $this->cacheTenant($tenant);
        $this->cache->put(
            $cacheKey,
            $tenant->getTenantKey(),
            $this->cache->ttl(),
        );

        return $tenant;
    }

    /**
     * Find a serving domain and cache its tenant in one database query.
     */
    public function findByHostname(string $hostname): ?DomainRecord
    {
        $cacheKey = $this->domainCacheKey($hostname);
        $cached = $this->cache->get($cacheKey);

        if ($cached === false) {
            return null;
        }

        if ($cached !== null) {
            $record = $this->decodeDomainRecord($cached, $hostname);

            if ($record !== null) {
                return $record;
            }

            $this->discardInvalidCacheRecord($cacheKey, 'domain');
        }

        $row = $this->database
            ->connection($this->tenantModel()->getConnectionName())
            ->table('tenants as tenant')
            ->join('tenant_domains as domain', 'domain.tenant_id', '=', 'tenant.id')
            ->where('domain.domain', $hostname)
            ->where('domain.is_verified', true)
            ->where('domain.is_validated', true)
            ->whereNotNull('domain.activated_at')
            ->whereNull('domain.disabled_at')
            ->select([
                'tenant.*',
                'domain.domain as __tenancy_domain',
                'domain.tenant_id as __tenancy_domain_tenant_id',
                'domain.type as __tenancy_domain_role',
                'domain.is_primary as __tenancy_domain_is_primary',
                'domain.canonical_behavior as __tenancy_domain_canonical_behavior',
            ])
            ->first();

        if ($row === null) {
            $this->cache->put($cacheKey, false, $this->cache->negativeTtl());

            return null;
        }

        $attributes = (array) $row;
        $record = new DomainRecord(
            hostname: (string) $attributes['__tenancy_domain'],
            tenantKey: (string) $attributes['__tenancy_domain_tenant_id'],
            role: (string) $attributes['__tenancy_domain_role'],
            isPrimary: (bool) $attributes['__tenancy_domain_is_primary'],
            canonicalBehavior: DomainCanonicalBehavior::from(
                (string) $attributes['__tenancy_domain_canonical_behavior'],
            ),
        );

        unset(
            $attributes['__tenancy_domain'],
            $attributes['__tenancy_domain_tenant_id'],
            $attributes['__tenancy_domain_role'],
            $attributes['__tenancy_domain_is_primary'],
            $attributes['__tenancy_domain_canonical_behavior'],
        );

        $this->cache->put(
            $this->tenantCacheKey($record->tenantKey),
            $attributes,
            $this->cache->ttl(),
        );
        $this->cache->put(
            $cacheKey,
            $this->serializeDomainRecord($record),
            $this->cache->ttl(),
        );

        return $record;
    }

    /**
     * Ensure no tenant domain occupies the landlord boundary.
     */
    public function ensureLandlordDomainIsAvailable(
        ?string $registrableDomain,
    ): void {
        if ($registrableDomain === null) {
            throw new TenancyException(
                'A landlord surface matched while the surface matcher held no landlord registrable domain.',
            );
        }

        if ($this->hasTenantDomainOnRegistrableDomain($registrableDomain)) {
            throw MisconfigurationException::because(
                'the landlord surface registrable domain must not be used by any tenant_domains row. Move the landlord surface to a separate registrable domain or remove the conflicting tenant domains.',
            );
        }
    }

    /**
     * Determine whether any tenant domain occupies a registrable domain.
     *
     * This security boundary is deliberately uncached because a stale
     * negative result would let a conflicting landlord surface fail open.
     */
    protected function hasTenantDomainOnRegistrableDomain(
        string $registrableDomain,
    ): bool {
        return $this->database
            ->connection($this->tenantModel()->getConnectionName())
            ->table('tenant_domains')
            ->where('registrable_domain', $registrableDomain)
            ->exists();
    }

    /**
     * Return the primary serving hostname for a tenant role.
     */
    public function primaryHostname(string $tenantKey, string $type): ?string
    {
        $cacheKey = $this->primaryHostnameCacheKey($tenantKey, $type);
        $cached = $this->cache->get($cacheKey);

        if ($cached === false) {
            return null;
        }

        if (is_string($cached)) {
            return $cached;
        }

        $hostname = $this->database
            ->connection($this->tenantModel()->getConnectionName())
            ->table('tenant_domains')
            ->where('tenant_id', $tenantKey)
            ->where('type', $type)
            ->where('is_primary', true)
            ->where('is_verified', true)
            ->where('is_validated', true)
            ->whereNotNull('activated_at')
            ->whereNull('disabled_at')
            ->value('domain');

        $value = is_string($hostname) ? $hostname : false;
        $this->cache->put(
            $cacheKey,
            $value,
            $value === false
                ? $this->cache->negativeTtl()
                : $this->cache->ttl(),
        );

        return $value === false ? null : $value;
    }

    /**
     * Begin a tenant enumeration query.
     *
     * @return Builder<Tenant>
     */
    public function tenantSelection(bool $includeLandlord = false): Builder
    {
        $query = $this->newTenantQuery();

        return $includeLandlord
            ? $query
            : $query->whereKeyNot(Tenant::LANDLORD_KEY);
    }

    /**
     * Cache a tenant attribute snapshot.
     */
    protected function cacheTenant(TenantContract&Model $tenant): void
    {
        $this->cache->put(
            $this->tenantCacheKey($tenant->getTenantKey()),
            $tenant->getRawOriginal(),
            $this->cache->ttl(),
        );
    }

    /**
     * Forget exact resolution cache keys.
     *
     * @param list<string> $keys
     */
    public function forgetMany(array $keys): void
    {
        foreach (array_unique($keys) as $key) {
            $this->cache->forget($key);
        }
    }

    /**
     * Return a tenant snapshot cache key.
     */
    public function tenantCacheKey(string $key): string
    {
        return "tenancy:v1:t:{$key}";
    }

    /**
     * Return a physical tenant binding cache key.
     */
    public function bindingCacheKey(string $field, string $value): string
    {
        return "tenancy:v1:b:{$field}:{$value}";
    }

    /**
     * Return a domain cache key.
     */
    public function domainCacheKey(string $hostname): string
    {
        return "tenancy:v1:d:{$hostname}";
    }

    /**
     * Return a primary-domain cache key.
     */
    public function primaryHostnameCacheKey(
        string $tenantKey,
        string $type,
    ): string {
        return "tenancy:v1:p:{$tenantKey}:{$type}";
    }

    /**
     * Begin a query for the configured tenant model.
     *
     * @return Builder<Tenant>
     */
    protected function newTenantQuery(): Builder
    {
        return $this->tenantModel()->newQuery();
    }

    /**
     * Create an instance of the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }

    /**
     * Hydrate a fresh tenant model from raw attributes.
     *
     * Pinning the effective connection keeps cache hydration identical to query hydration
     * without borrowing a pooled connection on the warm path.
     *
     * @param array<string, mixed> $attributes
     */
    protected function hydrate(array $attributes): Model&TenantContract
    {
        $model = $this->tenantModel();

        return $model
            ->newInstance([], true)
            ->setConnection(
                $model->getConnectionName()
                    ?? $this->database->getDefaultConnection(),
            )
            ->setRawAttributes($attributes, true);
    }

    /**
     * Serialize a domain record for cache storage.
     *
     * @return array{hostname: string, tenant_key: string, role: string, is_primary: bool, canonical_behavior: string}
     */
    private function serializeDomainRecord(DomainRecord $record): array
    {
        return [
            'hostname' => $record->hostname,
            'tenant_key' => $record->tenantKey,
            'role' => $record->role,
            'is_primary' => $record->isPrimary,
            'canonical_behavior' => $record->canonicalBehavior->value,
        ];
    }

    /**
     * Decode a domain record from cache storage.
     */
    private function decodeDomainRecord(
        mixed $value,
        string $hostname,
    ): ?DomainRecord {
        if (
            ! is_array($value)
            || count($value) !== 5
            || ! array_key_exists('hostname', $value)
            || ! is_string($value['hostname'])
            || $value['hostname'] !== $hostname
            || ! array_key_exists('tenant_key', $value)
            || ! is_string($value['tenant_key'])
            || ! Tenant::isCanonicalKey($value['tenant_key'])
            || ! array_key_exists('role', $value)
            || ! is_string($value['role'])
            || $value['role'] === ''
            || ! array_key_exists('is_primary', $value)
            || ! is_bool($value['is_primary'])
            || ! array_key_exists('canonical_behavior', $value)
            || ! is_string($value['canonical_behavior'])
        ) {
            return null;
        }

        $canonicalBehavior = DomainCanonicalBehavior::tryFrom(
            $value['canonical_behavior'],
        );

        if ($canonicalBehavior === null) {
            return null;
        }

        return new DomainRecord(
            hostname: $value['hostname'],
            tenantKey: $value['tenant_key'],
            role: $value['role'],
            isPrimary: $value['is_primary'],
            canonicalBehavior: $canonicalBehavior,
        );
    }

    /**
     * Determine whether a cached tenant snapshot represents the requested key.
     *
     * @param array<string, mixed> $value
     */
    private function isTenantSnapshot(array $value, string $key): bool
    {
        return array_key_exists('id', $value)
            && is_string($value['id'])
            && $value['id'] === $key;
    }

    /**
     * Report and discard an invalid positive cache record.
     */
    private function discardInvalidCacheRecord(
        string $key,
        string $recordType,
    ): void {
        $this->exceptions->report(new TenancyException(
            "Invalid tenancy {$recordType} cache record at [{$key}]; the entry was discarded and the database was used.",
        ));
        $this->cache->forget($key);
    }
}
