<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Integrations\Tenancy\Client;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Grpc\Client\BaseClient;
use Hypervel\Grpc\Metadata;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\TenancyManager;
use SensitiveParameter;

use function count;

abstract class TenantAwareClient extends BaseClient
{
    protected readonly string $tenantMetadataName;

    protected TenancyManager $tenancy;

    /**
     * Create a tenant-aware gRPC client.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(string $target, #[SensitiveParameter] array $options = [])
    {
        // Generated clients inherit this exact constructor, so dependency
        // injection cannot add tenancy services to its signature.
        $container = Container::getInstance();
        /** @var Repository $config */
        $config = $container->make('config');
        $this->tenantMetadataName = $config->string(
            'tenancy.resolvers.header.name',
        );

        parent::__construct($target, $options);

        if ($this->defaultMetadata()->has($this->tenantMetadataName)) {
            throw MisconfigurationException::because(
                "gRPC client default metadata must not contain tenant key [{$this->tenantMetadataName}] configured through [tenancy.resolvers.header.name]. Remove the constructor default and establish the tenant through request context or Tenancy::forTenant().",
            );
        }

        $this->tenancy = $container->make(TenancyManager::class);
    }

    /**
     * Prepare tenant-aware metadata for a new RPC.
     */
    protected function prepareMetadata(#[SensitiveParameter] array|Metadata $metadata): Metadata
    {
        $metadata = parent::prepareMetadata($metadata);
        $values = $metadata->values($this->tenantMetadataName);
        $tenantKey = $this->tenancy->tenantKey();

        if ($tenantKey === null) {
            if ($values !== []) {
                throw TenantMismatchException::forGrpcClientWithoutContext(
                    $this->tenantMetadataName,
                );
            }

            if ($this->requiresTenant()) {
                throw TenantContextMissingException::forGrpcClient();
            }

            return $metadata;
        }

        if ($values === []) {
            return $metadata->with(
                $this->tenantMetadataName,
                $tenantKey,
            );
        }

        if (count($values) !== 1 || $values[0] !== $tenantKey) {
            throw TenantMismatchException::forGrpcClient(
                $this->tenantMetadataName,
                $tenantKey,
                $values,
            );
        }

        return $metadata;
    }

    /**
     * Determine whether this client requires tenant context.
     */
    protected function requiresTenant(): bool
    {
        return false;
    }
}
