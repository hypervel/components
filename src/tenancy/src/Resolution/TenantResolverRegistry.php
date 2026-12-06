<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Tenancy\Contracts\TenantResolver;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function array_keys;
use function implode;

class TenantResolverRegistry
{
    /**
     * The built-in request tenant resolvers.
     *
     * @var array<string, TenantResolver>
     */
    protected array $resolvers;

    /**
     * Create the tenant-resolver registry.
     */
    public function __construct(
        DomainResolver $domain,
        PathResolver $path,
        HeaderResolver $header,
        TokenResolver $token,
    ) {
        $this->resolvers = [
            'domain' => $domain,
            'path' => $path,
            'header' => $header,
            'token' => $token,
        ];
    }

    /**
     * Return a registered request tenant resolver.
     */
    public function get(string $name): TenantResolver
    {
        return $this->resolvers[$name]
            ?? throw MisconfigurationException::because(
                "tenant resolver [{$name}] is not registered. Use ["
                . implode(', ', array_keys($this->resolvers))
                . '].',
            );
    }

    /**
     * Determine whether a tenant resolver is registered.
     */
    public function has(string $name): bool
    {
        return isset($this->resolvers[$name]);
    }
}
