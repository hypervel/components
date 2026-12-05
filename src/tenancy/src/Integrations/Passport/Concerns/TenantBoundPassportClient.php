<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Passport\Client;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\PassportServers;
use Hypervel\Tenancy\TenancyManager;

/**
 * @phpstan-require-extends Client
 * @phpstan-require-implements HasTenantAccess
 */
trait TenantBoundPassportClient
{
    use TenantBoundCredential;

    /**
     * Keep on-demand registrations independent when each tenant is its own issuer.
     */
    public function registrationIdFor(string $namespace, string $identifier): string
    {
        $container = Container::getInstance();
        if ($container->make(Repository::class)->enum('tenancy.passport.servers', PassportServers::class) === PassportServers::Tenant) {
            $tenant = $container->make(TenancyManager::class)->tenantOrFail();
            $identifier = $tenant->getTenantKey() . ':' . $identifier;
        }

        return parent::registrationIdFor($namespace, $identifier);
    }

    /**
     * Boot tenant binding for the OAuth client.
     */
    public static function bootTenantBoundPassportClient(): void
    {
        static::creating(static::bindCredentialToCurrentTenant(...));
    }
}
