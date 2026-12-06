<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\NestedSet\Concerns;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\HasBuilder;
use Hypervel\Database\Query\Builder as BaseQueryBuilder;
use Hypervel\NestedSet\HasNode;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\NestedSet\TenantNestedSetBuilder;
use Hypervel\Tenancy\Observers\TenantScopedObserver;
use Hypervel\Tenancy\TenancyManager;

use function in_array;
use function is_a;

/**
 * Keep a tenant-owned nested set as one tree per tenant.
 *
 * Tree maintenance queries remove global scopes, including the tenant scope,
 * so the tenant key partitions the tree as a nested set scope attribute.
 */
trait TenantScopedNode
{
    use HasNode {
        callPendingAction as callNestedSetPendingAction;
        scoped as protected nestedSetScoped;
    }
    use TenantScoped;

    // PHPStan applies the last HasBuilder binding, so this follows HasNode's and TenantScoped's.
    /** @use HasBuilder<TenantNestedSetBuilder<static>> */
    use HasBuilder;

    /**
     * Create the model's tenant-aware nested set builder.
     *
     * @return TenantNestedSetBuilder<static>
     */
    public function newEloquentBuilder(BaseQueryBuilder $query): TenantNestedSetBuilder
    {
        $builderClass = static::$resolvedBuilderClasses[static::class]
            ??= $this->resolveTenantNestedSetBuilderClass();

        return new $builderClass(
            $query,
            Container::getInstance()->make(TenancyManager::class),
        );
    }

    /**
     * Resolve and validate the model's nested set builder class.
     *
     * @return class-string<TenantNestedSetBuilder>
     */
    protected function resolveTenantNestedSetBuilderClass(): string
    {
        $model = static::class;

        if (! in_array('tenant_id', $this->getScopeAttributes(), true)) {
            throw MisconfigurationException::because(
                "tenant-scoped nested set model [{$model}] must include [tenant_id] in getScopeAttributes(), because tree maintenance removes the tenant scope.",
            );
        }

        $builderClass = $this->resolveCustomBuilderClass();

        if ($builderClass === false) {
            $builderClass = static::$builder !== EloquentBuilder::class
                ? static::$builder
                : TenantNestedSetBuilder::class;
        }

        if (! is_a($builderClass, TenantNestedSetBuilder::class, true)) {
            throw MisconfigurationException::because(
                "Eloquent builder [{$builderClass}] declared by tenant-scoped nested set model [{$model}] does not retain tenant tree guards. Extend [" . TenantNestedSetBuilder::class . '] with the custom builder.',
            );
        }

        return $builderClass;
    }

    /**
     * Assign a new node's tenant, then call the pending tree action.
     *
     * The creating observer runs after saving, but a new node's tree position is
     * read and its gap made during saving, so ownership is assigned first. Moves
     * of existing nodes are checked by the builder's structural writes.
     */
    protected function callPendingAction(): void
    {
        if (! $this->exists) {
            Container::getInstance()
                ->make(TenantScopedObserver::class)
                ->creating($this);
        }

        $this->callNestedSetPendingAction();
    }

    /**
     * Get the attributes that partition nested set trees.
     */
    protected function getScopeAttributes(): array
    {
        return ['tenant_id'];
    }

    /**
     * Begin a query for one concrete nested set scope.
     *
     * Outside a bypass, an omitted tenant key selects the current tenant's tree.
     *
     * @return TenantNestedSetBuilder<static>
     */
    public static function scoped(array $attributes): TenantNestedSetBuilder
    {
        $tenancy = Container::getInstance()->make(TenancyManager::class);
        $tenantKey = $tenancy->tenantKey();

        if ($tenantKey !== null && ! $tenancy->isBypassed()) {
            $attributes += ['tenant_id' => $tenantKey];
        }

        /** @var TenantNestedSetBuilder<static> */
        return static::nestedSetScoped($attributes);
    }
}
