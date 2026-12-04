<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\HasBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Builders\TenantEloquentBuilder;
use Hypervel\Tenancy\Models\Scopes\TenantScope;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Observers\TenantScopedObserver;
use Hypervel\Tenancy\TenancyManager;

trait TenantScoped
{
    /** @use HasBuilder<TenantEloquentBuilder<static>> */
    use HasBuilder;

    /**
     * Boot tenant ownership for the model.
     */
    public static function bootTenantScoped(): void
    {
        static::addGlobalScope(
            Container::getInstance()->make(TenantScope::class),
        );

        // observe() constructs the model, which the boot guard rejects while this
        // trait boot is still running; whenBooted() defers it to after publication.
        static::whenBooted(
            fn () => static::observe(TenantScopedObserver::class),
        );
    }

    /**
     * Return the owning tenant.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        /** @var class-string<Tenant> $class */
        $class = Container::getInstance()
            ->make(Repository::class)
            ->string('tenancy.tenant_model');

        return $this->belongsTo($class, 'tenant_id');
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
     * Define a tenant-owned many-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @param null|class-string<Model>|string $table
     * @return BelongsToMany<TRelatedModel, $this, \Hypervel\Database\Eloquent\Relations\Pivot>
     */
    public function tenantBelongsToMany(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): BelongsToMany {
        $tenantKey = Container::getInstance()
            ->make(TenancyManager::class)
            ->tenantKey()
            ?? throw TenantContextMissingException::forPivotRelation(
                static::class,
            );

        return $this->belongsToMany(
            $related,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $relation,
        )->withPivotValue('tenant_id', $tenantKey);
    }

    /**
     * Create the model's tenant-aware Eloquent builder.
     *
     * @return TenantEloquentBuilder<static>
     */
    public function newEloquentBuilder(
        QueryBuilder $query,
    ): TenantEloquentBuilder {
        $attributeBuilderClass = static::$resolvedBuilderClasses[static::class]
            ??= $this->resolveCustomBuilderClass();

        $builderClass = $attributeBuilderClass !== false
            ? $attributeBuilderClass
            : (static::$builder !== EloquentBuilder::class
                ? static::$builder
                : TenantEloquentBuilder::class);

        if (! is_a($builderClass, TenantEloquentBuilder::class, true)) {
            $model = static::class;

            throw MisconfigurationException::because(
                "Eloquent builder [{$builderClass}] declared by tenant-scoped model [{$model}] does not retain tenant write guards. Extend [" . TenantEloquentBuilder::class . '] with the custom builder.',
            );
        }

        return new $builderClass(
            $query,
            Container::getInstance()->make(TenancyManager::class),
        );
    }
}
