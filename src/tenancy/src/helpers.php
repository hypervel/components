<?php

declare(strict_types=1);

use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Tenancy\Broadcasting\TenantChannelPrefixer;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Database\TenantQueryFactory;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Urls\TenantUrlGenerator;

if (! function_exists('tenancy')) {
    /**
     * Return the tenancy manager.
     */
    function tenancy(): TenancyManager
    {
        return app(TenancyManager::class);
    }
}

if (! function_exists('tenant')) {
    /**
     * Return the current tenant.
     */
    function tenant(): (Tenant&Model)|null
    {
        return tenancy()->tenant();
    }
}

if (! function_exists('tenant_scoped_key')) {
    /**
     * Qualify a named resource with a tenant key.
     */
    function tenant_scoped_key(string $key, Tenant|string|null $tenant = null): string
    {
        return tenancy()->tenantScopedKey($key, $tenant);
    }
}

if (! function_exists('tenant_query')) {
    /**
     * Begin a fail-closed tenant-scoped raw query.
     */
    function tenant_query(string $table): Builder
    {
        return app(TenantQueryFactory::class)->table($table);
    }
}

if (! function_exists('tenant_channel')) {
    /**
     * Register a tenant-scoped broadcast channel.
     *
     * @param array<string, mixed> $options
     */
    function tenant_channel(string $channel, callable|string $callback, array $options = []): Broadcaster
    {
        return Broadcast::channel(
            app(TenantChannelPrefixer::class)->pattern($channel),
            $callback,
            $options,
        );
    }
}

if (! function_exists('global_channel')) {
    /**
     * Register a global broadcast channel.
     *
     * @param array<string, mixed> $options
     */
    function global_channel(string $channel, callable|string $callback, array $options = []): Broadcaster
    {
        return Broadcast::channel($channel, $callback, $options);
    }
}

if (! function_exists('tenant_url')) {
    /**
     * Generate a URL on a named tenant surface.
     */
    function tenant_url(Tenant|string $tenant, string $role, string $path = '/'): string
    {
        return app(TenantUrlGenerator::class)->url($tenant, $role, $path);
    }
}

if (! function_exists('tenant_route')) {
    /**
     * Generate a named route on a tenant surface.
     */
    function tenant_route(
        Tenant|string $tenant,
        string $role,
        BackedEnum|string $route,
        mixed $parameters = [],
        bool $absolute = true,
    ): string {
        return app(TenantUrlGenerator::class)->route(
            $tenant,
            $role,
            $route,
            $parameters,
            $absolute,
        );
    }
}
