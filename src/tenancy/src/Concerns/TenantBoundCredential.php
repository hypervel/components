<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\HasBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Builders\TenantCredentialBuilder;
use Hypervel\Tenancy\Models\Scopes\TenantCredentialScope;
use Hypervel\Tenancy\Observers\TenantCredentialObserver;
use Hypervel\Tenancy\TenancyManager;

use function is_a;

/**
 * @phpstan-require-extends Model
 */
trait TenantBoundCredential
{
    /** @use HasBuilder<TenantCredentialBuilder<static>> */
    use HasBuilder;

    /**
     * Boot tenant ownership for the model.
     */
    public static function bootTenantBoundCredential(): void
    {
        static::addGlobalScope(
            Container::getInstance()->make(TenantCredentialScope::class),
        );

        // observe() constructs the model, which the boot guard rejects while this
        // trait boot is still running; whenBooted() defers it to after publication.
        static::whenBooted(
            fn () => static::observe(TenantCredentialObserver::class),
        );
    }

    /**
     * Bind a new credential that requires an established tenant.
     */
    protected static function bindCredentialToCurrentTenant(Model $credential): void
    {
        $tenancy = Container::getInstance()->make(TenancyManager::class);
        $tenantKey = $tenancy->tenantOrFail()->getTenantKey();
        $tenancy->ensureTenantWriteAllowed($credential::class);
        $given = $credential->getAttribute('tenant_id');

        if ($given === null) {
            $credential->setAttribute('tenant_id', $tenantKey);

            return;
        }

        if ($given !== $tenantKey) {
            throw TenantMismatchException::onCreate(
                $credential::class,
                $given,
                $tenantKey,
            );
        }
    }

    /**
     * Determine whether this model belongs to a tenant.
     */
    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $tenantKey = $tenant instanceof TenantContract
            ? $tenant->getTenantKey()
            : $tenant;

        return $this->getAttribute('tenant_id') === $tenantKey;
    }

    /**
     * Create the model's tenant-aware Eloquent builder.
     *
     * @return TenantCredentialBuilder<static>
     */
    public function newEloquentBuilder(
        QueryBuilder $query,
    ): TenantCredentialBuilder {
        $attributeBuilderClass = static::$resolvedBuilderClasses[static::class]
            ??= $this->resolveCustomBuilderClass();

        $builderClass = $attributeBuilderClass !== false
            ? $attributeBuilderClass
            : (static::$builder !== EloquentBuilder::class
                ? static::$builder
                : TenantCredentialBuilder::class);

        if (! is_a($builderClass, TenantCredentialBuilder::class, true)) {
            $model = static::class;

            throw MisconfigurationException::because(
                "Eloquent builder [{$builderClass}] declared by credential model [{$model}] does not retain tenant write guards. Extend [" . TenantCredentialBuilder::class . '] with the custom builder.',
            );
        }

        return new $builderClass(
            $query,
            Container::getInstance()->make(TenancyManager::class),
        );
    }
}
