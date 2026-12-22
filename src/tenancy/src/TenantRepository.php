<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;

use function array_key_exists;
use function array_unique;
use function is_string;
use function strtolower;

class TenantRepository
{
    protected const string REQUEST_DOMAINS_ATTRIBUTE = '__tenancy.domains';

    /**
     * Create the tenant repository.
     */
    public function __construct(
        protected TenancyCache $cache,
        protected Repository $config,
        protected DatabaseManager $database,
        protected TenantBindingFieldFormatter $bindingFields,
    ) {
    }

    /**
     * Find a tenant by its stable key.
     */
    public function findByKey(string $key): (TenantContract&Model)|null
    {
        return $this->readByKey($key, confirm: false);
    }

    /**
     * Find a tenant by its stable key, checking the writer if the cached result would block work.
     *
     * Another server may have created or activated the tenant since this
     * server cached it. An import can also leave a stale read-only shell.
     */
    public function findConfirmedByKey(string $key): (TenantContract&Model)|null
    {
        return $this->readByKey($key, confirm: true);
    }

    /**
     * Read a tenant snapshot and optionally confirm a cached refusal.
     */
    protected function readByKey(string $key, bool $confirm): (TenantContract&Model)|null
    {
        if (! Tenant::isCanonicalKey($key)) {
            return null;
        }

        $queried = false;
        $read = function () use ($key, &$queried): ?array {
            $queried = true;

            return $this->findFreshByKey($key)?->getRawOriginal();
        };

        $attributes = $this->cache->remember($this->tenantCacheKey($key), $this->tenantModel(...), $read);
        $tenant = $attributes === null ? null : $this->hydrate($attributes);

        if (! $confirm || $queried) {
            return $tenant;
        }

        if ($tenant !== null) {
            $status = $tenant->getTenantStatus();

            if ($status->processesBackgroundWork()
                && ! Tenant::isWriteFrozenState($status, $tenant->getRawOriginal('imported_manifest_hash'))) {
                return $tenant;
            }
        }

        return $this->findFreshByKey($key);
    }

    /**
     * Find a tenant by its stable key directly on the writer.
     */
    public function findFreshByKey(string $key): (TenantContract&Model)|null
    {
        if (! Tenant::isCanonicalKey($key)) {
            return null;
        }

        return $this->newTenantQuery()->useWritePdo()->whereKey($key)->first();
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
        // A queued command must not act on a slug's previous owner.
        return $this->findFreshByKey($value)
            ?? $this->findFreshByColumn('slug', strtolower($value));
    }

    /**
     * Find a tenant by an exact serialized physical binding field.
     */
    public function findByColumn(
        string $field,
        string $value,
    ): (TenantContract&Model)|null {
        $cacheKey = $this->bindingCacheKey($field, $value);
        $read = fn (): ?string => $this->findFreshByColumn($field, $value)?->getTenantKey();

        $key = $this->cache->remember($cacheKey, $this->tenantModel(...), $read);
        if ($key === null) {
            return null;
        }

        $tenant = $this->findByKey($key);
        if ($tenant !== null && $this->bindingFields->format($tenant, $field) === $value) {
            return $tenant;
        }

        $this->cache->forget([$cacheKey]);
        $key = $this->cache->remember($cacheKey, $this->tenantModel(...), $read);
        $tenant = $key === null ? null : $this->findByKey($key);

        return $tenant !== null && $this->bindingFields->format($tenant, $field) === $value ? $tenant : null;
    }

    /**
     * Find a tenant on the writer using the exact spelling of a binding field.
     */
    protected function findFreshByColumn(string $field, string $value): (TenantContract&Model)|null
    {
        $tenant = $this->newTenantQuery()->useWritePdo()->where($field, $value)->first();

        return $tenant !== null && $this->bindingFields->format($tenant, $field) === $value
            ? $tenant : null;
    }

    /**
     * Find a serving domain by its normalized hostname.
     *
     * Given the request being handled, each hostname is read once for that request outside an applicable transaction.
     */
    public function findByHostname(string $hostname, ?Request $request = null): ?DomainRecord
    {
        $memoize = $request !== null && ! $this->cache->hasApplicableTransaction($this->tenantModel(...));
        $found = [];

        if ($memoize) {
            $found = $request->attributes->get(self::REQUEST_DOMAINS_ATTRIBUTE) ?? [];

            if (array_key_exists($hostname, $found)) {
                return $found[$hostname];
            }
        }

        $cacheKey = $this->domainCacheKey($hostname);
        $read = function () use ($hostname): ?array {
            $row = $this->database->connection($this->tenantModel()->getConnectionName())
                ->table('tenant_domains')
                ->useWritePdo()
                ->where('domain', $hostname)
                ->where('is_verified', true)
                ->where('is_validated', true)
                ->whereNotNull('activated_at')
                ->whereNull('disabled_at')
                ->first(['domain', 'tenant_id', 'type', 'is_primary', 'canonical_behavior']);

            return $row === null ? null : [
                'hostname' => (string) $row->domain,
                'tenant_key' => (string) $row->tenant_id,
                'role' => (string) $row->type,
                'is_primary' => (bool) $row->is_primary,
                'canonical_behavior' => (string) $row->canonical_behavior,
            ];
        };
        $value = $this->cache->remember($cacheKey, $this->tenantModel(...), $read);

        $record = $value === null ? null : new DomainRecord(
            hostname: $value['hostname'],
            tenantKey: $value['tenant_key'],
            role: $value['role'],
            isPrimary: $value['is_primary'],
            canonicalBehavior: DomainCanonicalBehavior::from($value['canonical_behavior']),
        );

        if ($memoize) {
            $found[$hostname] = $record;
            $request->attributes->set(self::REQUEST_DOMAINS_ATTRIBUTE, $found);
        }

        return $record;
    }

    /**
     * Ensure no tenant domain occupies the landlord boundary.
     */
    public function ensureLandlordDomainIsAvailable(
        string $registrableDomain,
    ): void {
        $occupied = $this->database
            ->connection($this->tenantModel()->getConnectionName())
            ->table('tenant_domains')
            ->useWritePdo()
            ->where('registrable_domain', $registrableDomain)
            ->exists();

        if ($occupied) {
            throw MisconfigurationException::because(
                'the landlord surface registrable domain must not be used by any tenant_domains row. Move the landlord surface to a separate registrable domain or remove the conflicting tenant domains.',
            );
        }
    }

    /**
     * Return the primary serving hostname for a tenant role.
     */
    public function primaryHostname(string $tenantKey, string $type): ?string
    {
        return $this->cache->remember(
            $this->primaryHostnameCacheKey($tenantKey, $type),
            $this->tenantModel(...),
            fn (): ?string => $this->freshPrimaryHostname($tenantKey, $type),
        );
    }

    /**
     * Return the primary serving hostname directly from the writer.
     */
    public function freshPrimaryHostname(string $tenantKey, string $type): ?string
    {
        $hostname = $this->database
            ->connection($this->tenantModel()->getConnectionName())
            ->table('tenant_domains')
            ->useWritePdo()
            ->where('tenant_id', $tenantKey)
            ->where('type', $type)
            ->where('is_primary', true)
            ->where('is_verified', true)
            ->where('is_validated', true)
            ->whereNotNull('activated_at')
            ->whereNull('disabled_at')
            ->value('domain');

        return is_string($hostname) ? $hostname : null;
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
     * Return the snapshot and binding keys affected by saving or removing a tenant.
     *
     * @return list<string>
     */
    public function cacheKeysFor(Tenant $tenant, bool $changedBindingsOnly = false): array
    {
        $keys = [$this->tenantCacheKey($tenant->getTenantKey())];
        $original = null;
        /** @var list<string> $fields */
        $fields = $this->config->array('tenancy.resolvers.path.allowed_binding_fields');

        foreach (array_unique(['slug', ...$fields]) as $field) {
            if ($field === 'id' || $field === 'short_key' || ($changedBindingsOnly && ! $tenant->isDirty($field))) {
                continue;
            }

            if ($changedBindingsOnly && $tenant->getRawOriginal($field) !== null) {
                $original ??= $tenant->newInstance([], true)->setRawAttributes($tenant->getRawOriginal(), true);
                $keys[] = $this->bindingCacheKey($field, $this->bindingFields->format($original, $field));
            }

            if ($tenant->getAttribute($field) !== null) {
                $keys[] = $this->bindingCacheKey($field, $this->bindingFields->format($tenant, $field));
            }
        }

        return $keys;
    }

    /**
     * Forget exact resolution cache keys.
     *
     * @param list<string> $keys
     */
    public function forgetMany(array $keys): void
    {
        $this->cache->forget($keys);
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

        $model->exists = true;

        return $model
            ->setConnection(
                $model->getConnectionName()
                    ?? $this->database->getDefaultConnection(),
            )
            ->setRawAttributes($attributes, true);
    }
}
