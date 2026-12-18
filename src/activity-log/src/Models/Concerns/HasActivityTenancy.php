<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Models\Concerns;

use Hypervel\ActivityLog\Integrations\Tenancy\TenancyIntegration;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Attributes\Boot;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Models\Scopes\TenantScope;
use Hypervel\Tenancy\TenancyManager;
use WeakReference;

use function in_array;

/**
 * @phpstan-require-extends Activity
 */
trait HasActivityTenancy
{
    /**
     * Settled per-class table ownership for the active application container.
     *
     * @var array<class-string, array{container: WeakReference<Container>, table: string, owned: bool}>
     */
    protected static array $settledTableOwnership = [];

    /**
     * Boot tenant scoping and lifecycle guards for tenant-owned activity models.
     */
    #[Boot]
    protected static function bootHasActivityTenancy(): void
    {
        unset(static::$settledTableOwnership[static::class]);

        if (! Container::getInstance()->bound(TenancyManager::class)) {
            return;
        }

        static::attachActivityTenancy();
    }

    /**
     * Ensure tenant scoping and lifecycle hooks are attached after late tenancy setup.
     *
     * Mutates Eloquent's static global scope and observer registries for the worker lifetime.
     *
     * @internal
     */
    #[BootOnly]
    public static function ensureActivityTenancyBooted(): void
    {
        unset(static::$settledTableOwnership[static::class]);

        if (! isset(static::$booted[static::class])) {
            return;
        }

        static::attachActivityTenancy();
    }

    /**
     * Attach guarded tenant scoping and lifecycle listeners sharing one ownership check.
     */
    protected static function attachActivityTenancy(): void
    {
        if (isset(class_uses_recursive(static::class)[TenantScoped::class])) {
            return;
        }

        if (static::hasGlobalScope(TenantScope::class)) {
            return;
        }

        $integration = Container::getInstance()
            ->make(ActivityLogConfiguration::class)
            ->tenancyIntegration();

        if ($integration === null) {
            return;
        }

        static::addGlobalScope(
            TenantScope::class,
            static function (Builder $builder) use ($integration): void {
                $model = $builder->getModel();

                if ($integration->ownsModel($model)) {
                    $integration->tenantScope()->apply($builder, $model);
                }
            },
        );

        foreach (['creating', 'updating', 'deleting', 'retrieved'] as $event) {
            static::registerModelEvent($event, static function (Model $model) use ($integration, $event): void {
                if ($integration->ownsModel($model)) {
                    $integration->observer()->{$event}($model);
                }
            });
        }
    }

    /**
     * Determine whether the model uses unique identifiers.
     */
    public function usesUniqueIds(): bool
    {
        return $this->usesUniqueIds || $this->usesTenantUuid();
    }

    /**
     * Get the columns that should receive a unique identifier.
     *
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return $this->usesTenantUuid()
            ? [$this->getKeyName()]
            : parent::uniqueIds();
    }

    /**
     * Generate a new unique key for the model.
     */
    public function newUniqueId(): ?string
    {
        return $this->usesTenantUuid()
            ? (string) Str::uuid7()
            : parent::newUniqueId();
    }

    /**
     * Get the auto-incrementing key type.
     */
    public function getKeyType(): string
    {
        return $this->usesTenantUuid() ? 'string' : parent::getKeyType();
    }

    /**
     * Get the value indicating whether the IDs are incrementing.
     */
    public function getIncrementing(): bool
    {
        return $this->usesTenantUuid() ? false : parent::getIncrementing();
    }

    /**
     * Retrieve the model for a bound value.
     *
     * @template TQuery of Builder<*>|Relation<*, *, *>
     *
     * @param Model|TQuery $query
     * @return ($query is Model ? Builder<static> : TQuery)
     *
     * @throws ModelNotFoundException
     */
    public function resolveRouteBindingQuery(Model|Builder|Relation $query, mixed $value, ?string $field = null): Builder|Relation
    {
        $column = $field === null || $field === '' ? $this->getRouteKeyName() : Str::afterLast($field, '.');

        if ($this->usesTenantUuid() && in_array($column, $this->uniqueIds(), true) && ! Str::isUuid($value)) {
            throw (new ModelNotFoundException)->setModel($this::class, $value);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }

    /**
     * Create a new Eloquent query builder for the model.
     *
     * @return Builder<*>
     */
    public function newEloquentBuilder(QueryBuilder $query): Builder
    {
        $tenancy = $this->activityTenancyIntegration();

        if ($tenancy !== null && $tenancy->ownsModel($this)) {
            $attributeBuilderClass = static::$resolvedBuilderClasses[static::class]
                ??= $this->resolveCustomBuilderClass();

            $declaredBuilder = $attributeBuilderClass !== false
                ? $attributeBuilderClass
                : (static::$builder !== Builder::class ? static::$builder : null);

            return $tenancy->newEloquentBuilder($query, $this, $declaredBuilder);
        }

        return parent::newEloquentBuilder($query);
    }

    /**
     * Determine whether this model instance should use the stock tenant UUID key.
     */
    protected function usesTenantUuid(): bool
    {
        if ($this->usesUniqueIds || ! parent::getIncrementing() || parent::getKeyType() !== 'int') {
            return false;
        }

        if (static::class !== Activity::class && static::hasExplicitPrimaryKeySettings()) {
            return false;
        }

        return $this->isTenantOwnedTable();
    }

    /**
     * Determine whether this model's current table is tenant-owned, caching settled post-boot lookups.
     */
    protected function isTenantOwnedTable(): bool
    {
        $container = Container::getInstance();
        $table = $this->getTable();
        $cached = static::$settledTableOwnership[static::class] ?? null;

        if ($cached !== null && $cached['container']->get() === $container && $cached['table'] === $table) {
            return $cached['owned'];
        }

        $owned = $this->activityTenancyIntegration()?->ownsModel($this) ?? false;

        if ($container instanceof Application && $container->isBooted()) {
            static::$settledTableOwnership[static::class] = [
                'container' => WeakReference::create($container),
                'table' => $table,
                'owned' => $owned,
            ];
        }

        return $owned;
    }

    /**
     * Resolve the active tenancy integration for this application when Tenancy is bound.
     */
    protected function activityTenancyIntegration(): ?TenancyIntegration
    {
        $container = Container::getInstance();

        if (! $container->bound(TenancyManager::class)) {
            return null;
        }

        return $container->make(ActivityLogConfiguration::class)->tenancyIntegration();
    }

    /**
     * Flush cached Activity Log tenancy ownership state.
     *
     * @internal
     */
    #[BootOrTestsOnly]
    public static function flushActivityTenancyState(): void
    {
        static::$settledTableOwnership = [];
    }
}
