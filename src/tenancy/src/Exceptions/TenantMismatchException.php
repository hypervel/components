<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use function count;
use function get_debug_type;
use function implode;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;

class TenantMismatchException extends TenancyException
{
    /**
     * Create an exception for a cross-tenant model create.
     */
    public static function onCreate(string $model, mixed $given, string $current): self
    {
        $given = self::describeTenantKey($given);

        return new self("Cannot create [{$model}] for tenant [{$given}] while tenant [{$current}] is current. Remove the preset tenant key or wrap the operation in Tenancy::forTenant() for the intended tenant.");
    }

    /**
     * Create an exception for a cross-tenant model update.
     */
    public static function onUpdate(string $model, mixed $given, string $current): self
    {
        $given = self::describeTenantKey($given);

        return new self("Cannot move [{$model}] to tenant [{$given}] while tenant [{$current}] is current. Tenant ownership is immutable; create the row under the intended tenant instead.");
    }

    /**
     * Create an exception for a cross-tenant model delete.
     */
    public static function onDelete(string $model, mixed $given, string $current): self
    {
        $given = self::describeTenantKey($given);

        return new self("Cannot delete [{$model}] belonging to tenant [{$given}] while tenant [{$current}] is current. Delete it inside Tenancy::forTenant() for its owner, or perform deliberate unscoped work inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for a cross-tenant nested set tree write.
     */
    public static function onTreeWrite(string $model, mixed $given, string $current): self
    {
        $given = self::describeTenantKey($given);

        return new self("Cannot change the [{$model}] tree of tenant [{$given}] while tenant [{$current}] is current. Change it inside Tenancy::forTenant() for its owner, or perform deliberate unscoped work inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for a pivot relation used under another tenant.
     */
    public static function forPivotRelation(string $model, string $captured, string $current): self
    {
        return new self("The [{$model}] pivot relation was opened for tenant [{$captured}], but tenant [{$current}] is current. Get the relation again inside the intended tenant context.");
    }

    /**
     * Create an exception for an ownership-column write.
     */
    public static function onOwnershipColumnWrite(
        string $model,
        string $column,
        string $current,
    ): self {
        return new self("Cannot write ownership column [{$column}] on [{$model}] while tenant [{$current}] is current. Tenant ownership never transfers through ordinary writes; remove [{$column}] from the touched, incremented, or updated columns, or use a deliberate raw DB::table() operation.");
    }

    /**
     * Create an exception for mismatched model hydration.
     */
    public static function onRetrieval(string $model): self
    {
        return new self("A [{$model}] row belonging to another tenant was hydrated. Keep TenantScope enabled, or perform deliberate unscoped work inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for inconsistent resolution data.
     */
    public static function forResolution(string $tenantKey, string $domainTenantKey): self
    {
        return new self("Resolution selected tenant [{$tenantKey}] with a domain owned by [{$domainTenantKey}]. Fix the resolver so both values come from the same domain record.");
    }

    /**
     * Create an exception for a cross-tenant session.
     */
    public static function forSession(): self
    {
        return new self('The authenticated session belongs to another tenant. Sign in again on the current tenant surface.');
    }

    /**
     * Create an exception for a conflicting Scout tenant filter.
     */
    public static function forScoutSearch(
        string $model,
        mixed $given,
        string $current,
    ): self {
        $given = self::describeTenantKey($given);

        return new self("Scout search for [{$model}] names tenant [{$given}] while tenant [{$current}] is current. Remove the reserved [__tenant_id] filter and let tenancy inject it, build a fresh search for each tenant because an executed Builder keeps its prepared tenant filter, or wrap the complete operation in Tenancy::forTenant().");
    }

    /**
     * Create an exception for conflicting gRPC metadata.
     *
     * @param non-empty-list<string> $supplied
     */
    public static function forGrpcClient(
        string $metadataName,
        string $ambient,
        array $supplied,
    ): self {
        $description = count($supplied) === 1
            ? "tenant [{$supplied[0]}]"
            : 'multiple tenant values [' . implode('], [', $supplied) . ']';

        return new self("Outbound gRPC metadata [{$metadataName}] names {$description} while [{$ambient}] is current. The metadata key is configured through [tenancy.resolvers.header.name]. Remove the metadata or wrap the complete operation in Tenancy::forTenant().");
    }

    /**
     * Create an exception for gRPC metadata without context.
     */
    public static function forGrpcClientWithoutContext(
        string $metadataName,
    ): self {
        return new self("Outbound gRPC metadata [{$metadataName}] cannot establish tenancy without an ambient tenant. The metadata key is configured through [tenancy.resolvers.header.name]. Remove the metadata or wrap the complete operation in Tenancy::forTenant().");
    }

    /**
     * Describe a tenant key without coercing arbitrary values.
     */
    private static function describeTenantKey(mixed $tenantKey): string
    {
        return match (true) {
            is_string($tenantKey), is_int($tenantKey), is_float($tenantKey) => (string) $tenantKey,
            // A direct string cast renders false as an empty, misleading value.
            is_bool($tenantKey) => $tenantKey ? 'true' : 'false',
            default => get_debug_type($tenantKey),
        };
    }
}
