<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Integrations\Tenancy;

use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Jwt\Exceptions\TokenInvalidException;
use Hypervel\Jwt\Storage\CacheStorage;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Resolution\TokenTenantBinding;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

use function array_key_exists;
use function is_string;

class TenancyIntegration
{
    public const string TENANT_CLAIM = 'tid';

    /**
     * Create the JWT tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        private readonly CacheManager $cache,
        protected TenancyManager $tenancy,
        protected TenantRepository $repository,
        protected TokenTenantBinding $binding,
    ) {
    }

    /**
     * Register the JWT token source and booted blacklist-store validation.
     */
    public function boot(): void
    {
        $this->app->tag(
            [JwtTokenTenantSource::class],
            TokenTenantSource::TAG,
        );

        $this->app->booted(fn () => $this->validateBlacklistStore());
    }

    /**
     * Ensure the JWT blacklist cache store is not tenant-scoped.
     */
    protected function validateBlacklistStore(): void
    {
        if (
            ! $this->config->boolean('jwt.blacklist_enabled')
            || $this->config->string('jwt.providers.storage', CacheStorage::class) !== CacheStorage::class
        ) {
            return;
        }

        $storeName = $this->config->nullableString('jwt.blacklist_store');
        if ($storeName === '') {
            throw MisconfigurationException::because('jwt.blacklist_store cannot be empty. Use null for the default store.');
        }

        $storeName ??= $this->config->string('cache.default');
        if ($this->cache->getStoreNamesForDriver('tenant', $storeName) !== []) {
            throw MisconfigurationException::because(
                "jwt.blacklist_store [{$storeName}] cannot use the [tenant] driver. Blacklist checks run before tenant resolution on token-resolved routes; configure a shared non-tenant cache store.",
            );
        }
    }

    /**
     * Return the JWT claim names reserved by Tenancy.
     *
     * @return list<string>
     */
    public function reservedClaims(): array
    {
        return [self::TENANT_CLAIM];
    }

    /**
     * Resolve the tenant claim value for a newly issued user token.
     */
    public function claimForUser(Authenticatable $user): ?string
    {
        $tenantKey = $this->tenancy->tenantKey();

        if ($tenantKey !== null) {
            return $tenantKey;
        }

        if (isset(class_uses_recursive($user)[TenantScoped::class])) {
            throw TenantContextMissingException::forTokenIssuance($user::class);
        }

        return null;
    }

    /**
     * Preserve the tenant binding claim across a token refresh.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    public function carryTenantClaim(array $payload, array $claims): array
    {
        if (array_key_exists(self::TENANT_CLAIM, $payload)) {
            $claims[self::TENANT_CLAIM] = $payload[self::TENANT_CLAIM];
        }

        return $claims;
    }

    /**
     * Determine whether the user is allowed to receive a JWT in the current or given tenant context.
     */
    public function allowsUserForIssuance(Authenticatable $user, ?Tenant $tenant = null): bool
    {
        $tenant ??= $this->tenancy->tenant();

        if ($tenant === null) {
            return true;
        }

        return $user instanceof HasTenantAccess && $user->belongsToTenant($tenant);
    }

    /**
     * Ensure the user may receive a directly issued or refreshed JWT for the current or given tenant.
     *
     * @throws AuthorizationException
     */
    public function ensureUserCanIssue(Authenticatable $user, ?Tenant $tenant = null): void
    {
        if (! $this->allowsUserForIssuance($user, $tenant)) {
            throw new AuthorizationException('The authenticated user does not belong to the current tenant.');
        }
    }

    /**
     * Resolve the active tenant for a validated tenant-bound payload, or null for central tokens.
     *
     * @param array<string, mixed> $payload
     */
    public function tenantForPayload(array $payload): ?Tenant
    {
        if (! array_key_exists(self::TENANT_CLAIM, $payload)) {
            return null;
        }

        if (($tenant = $this->tenancy->tenant()) !== null) {
            return $tenant;
        }

        $tokenTenantKey = $payload[self::TENANT_CLAIM];
        $tenant = is_string($tokenTenantKey) ? $this->repository->findByKey($tokenTenantKey) : null;

        if ($tenant === null || ! $tenant->isActive()) {
            throw new TokenInvalidException('The token does not belong to an active tenant.');
        }

        return $tenant;
    }

    /**
     * Validate a decoded JWT payload against the current tenant or token-resolver role.
     *
     * @param array<string, mixed> $payload
     */
    public function validatePayload(array $payload, string $guardName): bool
    {
        if (! array_key_exists(self::TENANT_CLAIM, $payload)) {
            return $this->tenancy->tenantKey() === null;
        }

        $tokenTenantKey = $payload[self::TENANT_CLAIM];

        if (! is_string($tokenTenantKey) || $tokenTenantKey === '') {
            return false;
        }

        return $this->binding->validate($tokenTenantKey, $guardName);
    }

    /**
     * Return the current user-cache scope for the given JWT guard.
     */
    public function userCacheScope(string $guardName): string
    {
        return $this->binding->userCacheScope($guardName);
    }

    /**
     * Return the owner tenant scope to seed after token-role discovery succeeds.
     *
     * @param array<string, mixed> $payload
     */
    public function discoveryOwnerScope(array $payload, string $guardName): ?string
    {
        $owner = $payload[self::TENANT_CLAIM] ?? null;

        return $this->binding->discoveryOwnerScope(
            is_string($owner) ? $owner : null,
            $guardName,
        );
    }
}
