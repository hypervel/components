<?php

declare(strict_types=1);

namespace Hypervel\Permission;

use ArrayObject;
use Closure;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Cache\NullStore;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Access\Authorizable;
use Hypervel\Contracts\Auth\Access\Gate;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Permission\Contracts\Permission as PermissionContract;
use Hypervel\Permission\Contracts\PermissionsTeamResolver;
use Hypervel\Permission\Contracts\Role as RoleContract;
use Hypervel\Permission\Contracts\Wildcard;
use Hypervel\Permission\Exceptions\PermissionConnectionMismatch;
use Hypervel\Permission\Exceptions\PermissionPartitionAlreadyConfigured;
use Hypervel\Permission\Exceptions\PermissionPartitionModelNotSupported;
use Hypervel\Permission\Exceptions\PermissionPartitionNotResolved;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\Exceptions\TeamNotSelected;
use Hypervel\Permission\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\Scopes\PermissionPartitionScope;
use Hypervel\Permission\Support\PermissionCacheSettlement;
use Hypervel\Permission\Support\PermissionCatalog;
use Hypervel\Permission\Support\PermissionCatalogModels;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Permission\Support\PermissionRelationContext;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\Str;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;
use LogicException;
use Stringable;
use Throwable;
use WeakMap;
use WeakReference;

use function array_all;
use function array_any;
use function array_flip;
use function array_intersect;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function class_exists;
use function count;
use function Hypervel\Support\enum_value;
use function implode;
use function is_a;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use function method_exists;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strspn;

class PermissionRegistrar
{
    public const string DEFAULT_ROLE_PIVOT_KEY = 'role_id';

    public const string DEFAULT_PERMISSION_PIVOT_KEY = 'permission_id';

    public const string DEFAULT_TEAM_FOREIGN_KEY = 'team_id';

    public const int DEFAULT_CACHE_EXPIRATION_SECONDS = 86400;

    public const array DEFAULT_CACHE_COLUMN_NAMES_EXCEPT = ['created_at', 'updated_at', 'deleted_at'];

    public const string ROLE_CATALOG_CACHE_KEY = 'hypervel.permission.cache.roles';

    public const string MODEL_ROLES_CACHE_KEY_PREFIX = 'hypervel.permission.cache.model.roles';

    public const string MODEL_PERMISSIONS_CACHE_KEY_PREFIX = 'hypervel.permission.cache.model.permissions';

    public const string MODEL_CACHE_TOKEN_KEY = 'hypervel.permission.cache.model.token';

    public const string PERMISSION_CATALOG_CONTEXT_KEY = '__permission.catalog';

    public const string WILDCARD_PERMISSION_INDEX_CONTEXT_KEY = '__permission.wildcard_index';

    public const string MODEL_VIA_ROLE_PERMISSIONS_CONTEXT_KEY = '__permission.model_via_role_permissions';

    protected const string MODEL_ROLE_ASSIGNMENTS_CONTEXT_KEY = '__permission.model_role_assignments';

    protected const string MODEL_DIRECT_PERMISSIONS_CONTEXT_KEY = '__permission.model_direct_permissions';

    protected const string MODEL_CLASS_CATALOG_CONTEXT_KEY = '__permission.model_class_catalog';

    protected const string DIRTY_CACHE_TOKENS_CONTEXT_KEY = '__permission.dirty_cache_tokens';

    protected const string DIRTY_CACHE_VALUES_CONTEXT_KEY = '__permission.dirty_cache_values';

    private const string CACHE_REVISION_CONTEXT_KEY = '__permission.cache_revision';

    protected static ?string $partitionColumn = null;

    /** @var null|Closure(): (null|int|string) */
    protected static ?Closure $partitionResolver = null;

    protected static bool $initialized = false;

    protected static ?TenancyIntegration $tenancy = null;

    /** @var class-string<Model&PermissionContract> */
    protected string $permissionClass;

    /** @var class-string<Model&RoleContract> */
    protected string $roleClass;

    /** @var null|class-string<Model> */
    protected ?string $teamClass;

    public string $pivotRole;

    public string $pivotPermission;

    public int $cacheExpirationTime;

    public bool $teams;

    protected PermissionsTeamResolver $teamResolver;

    public string $teamsKey;

    public string $cacheKey;

    protected string $modelRolesCacheKeyPrefix;

    protected string $modelPermissionsCacheKeyPrefix;

    protected string $modelCacheTokenKey;

    protected CacheFactory $cacheManager;

    protected ?string $cacheStoreName = null;

    /**
     * @var array<class-string<Model>, array<string, class-string<Pivot>>>
     */
    protected array $assignmentPivotClasses = [];

    /**
     * The prototypes of the package's own role and permission models, kept for the worker.
     *
     * @var array<class-string<Model>, Model>
     */
    protected array $catalogPrototypes = [];

    /**
     * @var WeakMap<Model, array<string, array{collection: WeakReference<BaseCollection<array-key, mixed>>, context: PermissionRelationContext}>>
     */
    protected WeakMap $loadedRelationProvenance;

    /**
     * Create a new permission registrar.
     */
    public function __construct(
        protected ConfigRepository $config,
        protected Container $app,
        protected ModelCacheCoordinator $modelCacheCoordinator,
    ) {
        if (! static::$initialized
            && static::$partitionResolver === null
            && static::$tenancy === null
            && $this->app instanceof Application
            && $this->app->bound(TenancyManager::class)
            && $this->app->getProviders(PermissionServiceProvider::class) !== []) {
            $this->app->make(TenancyIntegration::class)->register();
        }

        static::$initialized = true;
        $this->loadedRelationProvenance = new WeakMap;
        $this->initializeCache();
    }

    /**
     * Configure the permission row partition resolver.
     *
     * Register before resolving the Permission registrar or Gate.
     *
     * The column and callback persist in static properties for the worker
     * lifetime and affect every subsequent permission operation.
     *
     * @param Closure(): (null|int|string) $resolver
     */
    #[BootOnly]
    public static function resolvePartitionUsing(string $column, Closure $resolver): void
    {
        if (static::$initialized || static::$partitionResolver !== null) {
            throw PermissionPartitionAlreadyConfigured::create();
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Permission partition column "%s" must be a simple SQL identifier.',
                $column,
            ));
        }

        static::$partitionColumn = $column;
        static::$partitionResolver = $resolver;
    }

    /**
     * Determine whether permission row partitioning is configured.
     */
    public static function partitioningEnabled(): bool
    {
        return static::$partitionResolver !== null;
    }

    /**
     * Get the configured permission partition column.
     */
    public static function partitionColumn(): ?string
    {
        return static::$partitionColumn;
    }

    /**
     * Set the internal tenancy integration adapter.
     *
     * The adapter persists in static worker-lifetime state and enables
     * tenant UUID defaults and frozen-tenant write guards.
     *
     * @internal
     */
    #[BootOnly]
    public static function useTenancyIntegration(?TenancyIntegration $tenancy): void
    {
        static::$tenancy = $tenancy;
    }

    /**
     * Determine whether the tenancy integration adapter is active.
     *
     * @internal
     */
    public static function usesTenantIntegration(): bool
    {
        return static::$tenancy !== null;
    }

    /**
     * Resolve the current permission partition.
     */
    public function resolvePartition(): ?PermissionPartition
    {
        $resolver = static::$partitionResolver;
        $column = static::$partitionColumn;

        if (! $resolver || ! $column) {
            return null;
        }

        $value = $resolver();

        if ($value === null || $value === '') {
            throw PermissionPartitionNotResolved::forColumn($column);
        }

        return new PermissionPartition($column, $value);
    }

    /**
     * Resolve a permission partition from a persisted record.
     */
    public function partitionFromRecord(Model $model): PermissionPartition
    {
        $column = static::$partitionColumn;

        if ($column === null) {
            throw new LogicException('Permission row partitioning is not configured.');
        }

        $original = $model->getRawOriginal();

        if (array_key_exists($column, $original)) {
            $value = $original[$column];
        } elseif ($model->wasRecentlyCreated) {
            // Eloquent fires "saved" before synchronizing a newly inserted model's original attributes.
            $attributes = $model->getAttributes();
            $value = array_key_exists($column, $attributes) ? $attributes[$column] : null;
        } else {
            $value = null;
        }

        if (! is_int($value) && ! is_string($value)) {
            throw PermissionPartitionViolation::forMissingRecordPartition($model, $column, $value);
        }

        return new PermissionPartition($column, $value);
    }

    /**
     * Ensure a model belongs to the captured permission partition.
     */
    public function ensureModelMatchesPartition(Model $model, PermissionPartition $partition): void
    {
        $attributes = $model->getAttributes();
        $actual = array_key_exists($partition->column, $attributes)
            ? $attributes[$partition->column]
            : null;

        if (! $partition->matches($actual)) {
            throw PermissionPartitionViolation::forModel($model, $partition, $actual);
        }
    }

    /**
     * Ensure a Role or Permission model uses the permission storage connection.
     */
    public function ensureModelUsesPermissionConnection(Model $model): void
    {
        $this->ensureModelUsesConnection($model, $this->permissionConnectionIdentity());
    }

    /**
     * Ensure a model uses the connection with the given permission connection identity.
     */
    private function ensureModelUsesConnection(Model $model, string $expectedConnection): void
    {
        if (($model->getConnection()->getNameWithReadWriteType() ?? '') !== $expectedConnection) {
            throw PermissionConnectionMismatch::forModel($model, $expectedConnection);
        }
    }

    /**
     * Initialize cache and config-backed registrar state.
     *
     * The values are stored on the singleton registrar and affect every later
     * permission lookup in this worker.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function initializeCache(): void
    {
        /** @var class-string<Model&PermissionContract> $permissionClass */
        $permissionClass = $this->config->string('permission.models.permission');
        /** @var class-string<Model&RoleContract> $roleClass */
        $roleClass = $this->config->string('permission.models.role');
        /** @var null|class-string<Model> $teamClass */
        $teamClass = $this->config->nullableString('permission.models.team', null);
        /** @var class-string<PermissionsTeamResolver> $teamResolverClass */
        $teamResolverClass = $this->config->string('permission.team_resolver');

        $this->permissionClass = $permissionClass;
        $this->roleClass = $roleClass;
        $this->teamClass = $teamClass;
        $this->teamResolver = $this->app->make($teamResolverClass);

        $this->cacheExpirationTime = $this->config->integer(
            'permission.cache.expiration_seconds',
            self::DEFAULT_CACHE_EXPIRATION_SECONDS,
        );
        $this->teams = $this->config->boolean('permission.teams');
        $this->teamsKey = $this->config->string(
            'permission.column_names.team_foreign_key',
            self::DEFAULT_TEAM_FOREIGN_KEY,
        );

        $this->cacheKey = $this->config->string('permission.cache.keys.roles', self::ROLE_CATALOG_CACHE_KEY);
        $this->modelRolesCacheKeyPrefix = $this->config->string(
            'permission.cache.keys.model_roles',
            self::MODEL_ROLES_CACHE_KEY_PREFIX,
        );
        $this->modelPermissionsCacheKeyPrefix = $this->config->string(
            'permission.cache.keys.model_permissions',
            self::MODEL_PERMISSIONS_CACHE_KEY_PREFIX,
        );
        $this->modelCacheTokenKey = $this->config->string(
            'permission.cache.keys.model_token',
            self::MODEL_CACHE_TOKEN_KEY,
        );

        $columnNames = $this->config->array('permission.column_names');
        $pivotRole = $columnNames['role_pivot_key'] ?? self::DEFAULT_ROLE_PIVOT_KEY;
        $pivotPermission = $columnNames['permission_pivot_key'] ?? self::DEFAULT_PERMISSION_PIVOT_KEY;
        $this->pivotRole = is_string($pivotRole) && $pivotRole !== ''
            ? $pivotRole
            : self::DEFAULT_ROLE_PIVOT_KEY;
        $this->pivotPermission = is_string($pivotPermission) && $pivotPermission !== ''
            ? $pivotPermission
            : self::DEFAULT_PERMISSION_PIVOT_KEY;

        // Resolve the manager here rather than in the constructor, so reinitializing after the
        // 'cache' binding is replaced doesn't keep using stores memoized by the previous manager.
        $this->cacheManager = $this->app->make('cache');

        $this->cacheStoreName = $this->config->nullableString('permission.cache.store', null);

        $this->assignmentPivotClasses = [];
        $this->catalogPrototypes = [];
        $this->clearAllPermissionRuntimeState();
        $this->validateModelClasses();
        $this->validateCacheColumnExclusions();
    }

    /**
     * Validate the configured model classes.
     */
    protected function validateModelClasses(): void
    {
        $this->validateRoleClass($this->roleClass);
        $this->validatePermissionClass($this->permissionClass);
    }

    /**
     * Validate that cache serialization retains required model columns.
     */
    protected function validateCacheColumnExclusions(): void
    {
        $except = $this->config->array(
            'permission.cache.column_names_except',
            self::DEFAULT_CACHE_COLUMN_NAMES_EXCEPT,
        );
        $partitionColumn = static::partitionColumn();
        $roleColumns = [(new $this->roleClass)->getKeyName(), 'name', 'guard_name'];
        $permissionColumns = [(new $this->permissionClass)->getKeyName(), 'name', 'guard_name'];

        if ($this->teams) {
            $roleColumns[] = $this->teamsKey;
        }

        if ($partitionColumn !== null) {
            $roleColumns[] = $partitionColumn;
            $permissionColumns[] = $partitionColumn;
        }

        $excludedRoleColumns = array_values(array_intersect($roleColumns, $except));
        $excludedPermissionColumns = array_values(array_intersect($permissionColumns, $except));

        if ($excludedRoleColumns === [] && $excludedPermissionColumns === []) {
            return;
        }

        $violations = [];

        if ($excludedRoleColumns !== []) {
            $violations[] = 'role columns [' . implode(', ', $excludedRoleColumns) . ']';
        }

        if ($excludedPermissionColumns !== []) {
            $violations[] = 'permission columns [' . implode(', ', $excludedPermissionColumns) . ']';
        }

        throw new InvalidArgumentException(
            'Permission cache column exclusions cannot contain required ' . implode(' or ', $violations) . '.'
        );
    }

    /**
     * Validate a configured role model class.
     *
     * @param class-string $roleClass
     */
    protected function validateRoleClass(string $roleClass): void
    {
        if (! is_a($roleClass, RoleContract::class, true)) {
            throw new InvalidArgumentException(sprintf(
                'Role class "%s" must implement "%s" interface.',
                $roleClass,
                RoleContract::class,
            ));
        }

        if (static::partitioningEnabled() && ! is_a($roleClass, Role::class, true)) {
            throw PermissionPartitionModelNotSupported::forModel($roleClass, Role::class);
        }
    }

    /**
     * Validate a configured permission model class.
     *
     * @param class-string $permissionClass
     */
    protected function validatePermissionClass(string $permissionClass): void
    {
        if (! is_a($permissionClass, PermissionContract::class, true)) {
            throw new InvalidArgumentException(sprintf(
                'Permission class "%s" must implement "%s" interface.',
                $permissionClass,
                PermissionContract::class,
            ));
        }

        if (static::partitioningEnabled() && ! is_a($permissionClass, Permission::class, true)) {
            throw PermissionPartitionModelNotSupported::forModel($permissionClass, Permission::class);
        }
    }

    /**
     * Get the configured cache repository.
     */
    protected function configuredCacheRepository(): Repository
    {
        return $this->cacheManager->store($this->cacheStoreName);
    }

    /**
     * Get the memoized cache repository for the current coroutine.
     */
    protected function cacheRepository(): Repository
    {
        return $this->cacheManager->memo($this->cacheStoreName);
    }

    /**
     * Remember a shared value unless its transaction-local view is dirty.
     *
     * @param Closure(): mixed $read
     * @param null|(Closure(): list<string>) $prefetchKeys keys the request reads next, fetched in the same round trip
     */
    private function rememberSharedOrDirtyValue(
        string $cacheKey,
        Closure $read,
        ?Closure $prefetchKeys = null,
    ): mixed {
        $read = fn (): mixed => $this->readFromPermissionWriter($read);

        if (! $this->cacheKeyIsDirty($cacheKey)) {
            $permissionClass = $this->permissionClass;

            return $this->modelCacheCoordinator->fill(
                $this->cacheRepository(),
                static fn (): Model => new $permissionClass,
                $cacheKey,
                $this->cacheExpirationTime,
                $read,
                prefetchKeys: $prefetchKeys,
            );
        }

        return $this->rememberDirtyCacheValue(
            $cacheKey,
            $this->permissionConnectionIdentity(),
            $read,
        );
    }

    /**
     * Run a cache fill's queries on the writer of the permission connection.
     *
     * A replica that has not applied a change yet would put the old grants back into the cache.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $read
     * @return TReturn
     */
    private function readFromPermissionWriter(Closure $read): mixed
    {
        $connection = $this->getPermissionConnection();
        $identity = $connection->getNameWithReadWriteType();
        ConnectionName::requireWritable($identity);
        $this->ensureModelUsesConnection(new $this->roleClass, $identity ?? '');

        return $connection->usingWritePdo($read);
    }

    /**
     * Remember a transaction-local source value for an exact cache key.
     *
     * @param Closure(): mixed $read
     */
    private function rememberDirtyCacheValue(
        string $cacheKey,
        string $sourceIdentity,
        Closure $read,
    ): mixed {
        $values = CoroutineContext::get(self::DIRTY_CACHE_VALUES_CONTEXT_KEY, [])[$cacheKey] ?? [];

        if (array_key_exists($sourceIdentity, $values)) {
            return $values[$sourceIdentity];
        }

        $revision = $this->cacheRevision();
        $value = $read();
        $this->publishRuntimeValue(self::DIRTY_CACHE_VALUES_CONTEXT_KEY, $cacheKey, $revision, $value, $sourceIdentity);

        return $value;
    }

    /**
     * Settle one exact cache invalidation on the mutation connection.
     *
     * @param Closure(): void $clearRuntime
     */
    private function settleCacheMutation(
        string $cacheKey,
        Closure $clearRuntime,
    ): void {
        $this->clearDirtyCacheValues($cacheKey);
        $clearRuntime();

        $this->afterCommitOnce(
            $cacheKey,
            function () use ($cacheKey, $clearRuntime): void {
                $this->clearDirtyCacheValues($cacheKey);
                $clearRuntime();
                $this->modelCacheCoordinator->invalidate(
                    $this->cacheRepository(),
                    $cacheKey,
                );
            },
            function (PermissionCacheSettlement $settlement) use ($cacheKey, $clearRuntime): void {
                $this->clearDirtyCacheValues($cacheKey);
                $clearRuntime();
            },
        );
    }

    /**
     * Run one settlement callback per key and mutation connection.
     *
     * @param Closure(PermissionCacheSettlement): void $commit
     * @param Closure(PermissionCacheSettlement): void $rollBack
     */
    private function afterCommitOnce(
        string $cacheKey,
        Closure $commit,
        Closure $rollBack,
    ): PermissionCacheSettlement {
        $connection = $this->getPermissionConnection();
        $connectionName = $connection->getNameWithReadWriteType() ?? '';
        $settlement = new PermissionCacheSettlement($connectionName);

        // Registration must happen before execution mode is known; RefreshDatabase makes raw depth unreliable.
        $connection->afterCommitOrNow(function () use (
            $cacheKey,
            $commit,
            $connectionName,
            $settlement,
        ): void {
            $settlement->callbackRanImmediately = true;

            if (! $settlement->deferred) {
                $commit($settlement);

                return;
            }

            if (! $settlement->ownsToken || ! $this->settlementTokenMatches($cacheKey, $connectionName, $settlement)) {
                return;
            }

            $this->removeSettlementToken($cacheKey, $connectionName);
            $commit($settlement);
        });

        if ($settlement->callbackRanImmediately) {
            return $settlement;
        }

        $settlement->deferred = true;
        $tokens = CoroutineContext::get(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, []);

        if (($owner = $tokens[$cacheKey][$connectionName] ?? null) !== null) {
            // Each nested record owns rollback cleanup without requiring a transaction-record identity map.
            $connection->afterRollBack(fn () => $rollBack($owner));

            return $owner;
        }

        // The context retains the object, so direct identity cannot be reused while this marker is live.
        $tokens[$cacheKey][$connectionName] = $settlement;
        CoroutineContext::set(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, $tokens);
        $settlement->ownsToken = true;

        // An abandoned transaction leaves this key safely dirty only until its coroutine ends.
        $connection->afterRollBack(function () use (
            $cacheKey,
            $connectionName,
            $settlement,
            $rollBack,
        ): void {
            if (! $this->settlementTokenMatches($cacheKey, $connectionName, $settlement)) {
                return;
            }

            $this->removeSettlementToken($cacheKey, $connectionName);
            $rollBack($settlement);
        });

        return $settlement;
    }

    /**
     * Determine whether an exact cache key has an unsettled mutation.
     */
    private function cacheKeyIsDirty(string $cacheKey): bool
    {
        $tokens = CoroutineContext::get(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, []);

        return ($tokens[$cacheKey] ?? []) !== [];
    }

    /**
     * Determine whether a mutation still owns its settlement token.
     */
    private function settlementTokenMatches(string $cacheKey, string $connection, object $owner): bool
    {
        $tokens = CoroutineContext::get(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, []);

        return ($tokens[$cacheKey][$connection] ?? null) === $owner;
    }

    /**
     * Get the settlement owned by a connection for an exact cache key.
     */
    private function settlementForConnection(
        string $cacheKey,
        string $connection,
    ): ?PermissionCacheSettlement {
        $tokens = CoroutineContext::get(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, []);

        return $tokens[$cacheKey][$connection] ?? null;
    }

    /**
     * Remove one mutation settlement token.
     */
    private function removeSettlementToken(string $cacheKey, string $connection): void
    {
        $tokens = CoroutineContext::get(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, []);
        unset($tokens[$cacheKey][$connection]);

        if (($tokens[$cacheKey] ?? []) === []) {
            unset($tokens[$cacheKey]);
        }

        CoroutineContext::set(self::DIRTY_CACHE_TOKENS_CONTEXT_KEY, $tokens);
    }

    /**
     * Clear transaction-local source values for an exact cache key.
     */
    private function clearDirtyCacheValues(string $cacheKey): void
    {
        $this->forgetRuntimeCacheItem(self::DIRTY_CACHE_VALUES_CONTEXT_KEY, $cacheKey);
    }

    /**
     * Set the current permissions team id.
     */
    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        $this->teamResolver->setPermissionsTeamId($id);
    }

    /**
     * Get the current permissions team id.
     */
    public function getPermissionsTeamId(): int|string|null
    {
        return $this->teamResolver->getPermissionsTeamId();
    }

    /**
     * Ensure a team-scoped mutation has a selected team.
     */
    public function ensureTeamIsSelectedForMutation(?PermissionRelationContext $context = null): void
    {
        if (! $this->teams || ($context !== null && ! $context->teamScoped)) {
            return;
        }

        $team = $context === null ? $this->getPermissionsTeamId() : $context->team;

        if ($team === null) {
            throw TeamNotSelected::create();
        }
    }

    /**
     * Ensure a permission mutation is allowed for the active partition and team.
     *
     * @internal
     */
    public function ensureMutationAllowed(?PermissionRelationContext $context = null, string $target = 'permissions'): void
    {
        $this->ensurePartitionWriteAllowed($context?->partition, $target);
        $this->ensureTeamIsSelectedForMutation($context);
    }

    /**
     * Ensure writes are allowed for the target permission partition.
     *
     * @internal
     */
    public function ensurePartitionWriteAllowed(?PermissionPartition $partition = null, string $target = 'permissions'): void
    {
        static::$tenancy?->ensureWriteAllowed($partition, $target);
    }

    /**
     * Run a callback in the target permission partition's write context.
     *
     * @internal
     *
     * @param Closure(): void $callback
     */
    public function withPartitionWriteContext(?PermissionPartition $partition, Closure $callback): void
    {
        if ($partition === null || static::$tenancy === null) {
            $callback();

            return;
        }

        static::$tenancy->runForPartition($partition, $callback);
    }

    /**
     * Register the permission check method on the gate.
     */
    public function registerPermissions(Gate $gate): bool
    {
        $gate->before(function (Authorizable $user, string $ability, array &$arguments = []) {
            $guard = null;

            if (is_string($arguments[0] ?? null) && ! class_exists($arguments[0])) {
                $guard = array_shift($arguments);
            }

            if (method_exists($user, 'checkPermissionTo')) {
                return $user->checkPermissionTo($ability, $guard) ?: null;
            }

            return null;
        });

        return true;
    }

    /**
     * Flush the permission cache.
     */
    public function forgetCachedPermissions(): void
    {
        $this->forgetCachedPermissionsFor($this->resolvePartition());
    }

    /**
     * Flush the permission cache for an explicit partition.
     */
    public function forgetCachedPermissionsFor(?PermissionPartition $partition): void
    {
        $partition = $this->resolvedPartitionArgument($partition);
        $this->invalidateCatalogAndAssignments(
            fn () => $this->invalidatePermissionCatalogAfterMutation($partition),
            fn () => $this->rotateModelAssignmentCacheTokenAfterMutation($partition),
        );
    }

    /**
     * Evict one partition's cached catalog and assignment token without writing a replacement token.
     *
     * @internal
     */
    public function evictPartitionCache(?PermissionPartition $partition): void
    {
        $partition = $this->resolvedPartitionArgument($partition);
        $this->clearPermissionRuntimeStateFor($partition);

        $catalogKey = $this->partitionedCacheKey($this->cacheKey, $partition);
        $tokenKey = $this->partitionedCacheKey($this->modelCacheTokenKey, $partition);

        $cache = $this->cacheRepository();
        $this->invalidateCatalogAndAssignments(
            fn () => $this->modelCacheCoordinator->invalidate($cache, $catalogKey),
            fn () => $cache->forget($tokenKey),
        );
    }

    private function invalidateCatalogAndAssignments(Closure $catalog, Closure $assignments): void
    {
        $failure = null;

        foreach ([$catalog, $assignments] as $invalidate) {
            try {
                $invalidate();
            } catch (Throwable $exception) {
                FailureReporter::captureOrThrowCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Evict cached catalog and assignment-token keys for a bounded batch of partitions.
     *
     * @internal
     *
     * @param iterable<PermissionPartition> $partitions
     */
    public function evictPartitionCaches(iterable $partitions): void
    {
        $this->clearAllPermissionRuntimeState();

        $memoized = $this->cacheRepository()->getStore();
        $memoStore = $memoized instanceof MemoizedStore ? $memoized : null;
        $keys = [];

        foreach ($partitions as $partition) {
            $partition = $this->resolvedPartitionArgument($partition);

            foreach ([
                $this->partitionedCacheKey($this->cacheKey, $partition),
                $this->partitionedCacheKey($this->modelCacheTokenKey, $partition),
            ] as $key) {
                $memoStore?->forgetMemoized($key);
                $keys[] = $key;
            }
        }

        if ($keys === []) {
            return;
        }

        $this->configuredCacheRepository()->forgetMany($keys);
    }

    /**
     * Evict the configured catalog and assignment-token keys using fresh configuration.
     *
     * @internal
     */
    public function evictConfiguredCaches(): void
    {
        $this->clearAllPermissionRuntimeState();

        $storeName = $this->config->nullableString('permission.cache.store', null);
        $keys = [
            $this->config->string('permission.cache.keys.roles', self::ROLE_CATALOG_CACHE_KEY),
            $this->config->string('permission.cache.keys.model_token', self::MODEL_CACHE_TOKEN_KEY),
        ];

        /** @var CacheFactory $cacheManager */
        $cacheManager = $this->app->make('cache');
        $memoized = $cacheManager->memo($storeName)->getStore();

        if ($memoized instanceof MemoizedStore) {
            foreach ($keys as $key) {
                $memoized->forgetMemoized($key);
            }
        }

        $cacheManager->store($storeName)->forgetMany($keys);
    }

    /**
     * Invalidate the permission catalog after a model mutation settles.
     */
    public function invalidatePermissionCatalogAfterMutation(
        ?PermissionPartition $partition,
    ): void {
        $this->settleCacheMutation(
            $this->partitionedCacheKey($this->cacheKey, $partition),
            fn () => $this->clearPermissionRuntimeStateFor($partition),
        );
    }

    /**
     * Rotate the model assignment cache namespace after a model mutation settles.
     */
    public function rotateModelAssignmentCacheTokenAfterMutation(
        ?PermissionPartition $partition,
    ): void {
        $partition = $this->resolvedPartitionArgument($partition);
        $cacheKey = $this->partitionedCacheKey($this->modelCacheTokenKey, $partition);

        $settlement = $this->afterCommitOnce(
            $cacheKey,
            function (PermissionCacheSettlement $settlement) use ($cacheKey): void {
                $this->advanceCacheRevision();
                if (! $this->getCacheStore() instanceof NullStore) {
                    $this->cacheRepository()->put($cacheKey, $this->newModelAssignmentCacheToken(), ttl: null);
                }
            },
            function (PermissionCacheSettlement $settlement) use ($cacheKey): void {
                $this->advanceCacheRevision();
                // A surviving outer mutation needs a fresh namespace after this savepoint's view is discarded.
                if ($this->settlementTokenMatches($cacheKey, $settlement->connectionName, $settlement)) {
                    $settlement->provisionalToken = $this->newModelAssignmentCacheToken();
                }
            },
        );

        if ($settlement->deferred) {
            $this->advanceCacheRevision();
            $settlement->provisionalToken = $this->newModelAssignmentCacheToken();
        }
    }

    /**
     * Invalidate a model's role cache after a mutation settles.
     */
    public function invalidateModelRoleCacheAfterMutation(
        Model $model,
        ?PermissionPartition $partition,
        int|string|null $team,
    ): void {
        $this->invalidateModelRoleCacheForIdentityAfterMutation(
            $model->getMorphClass(),
            (string) $model->getKey(),
            $partition,
            $team,
        );
    }

    /**
     * Invalidate an exact model identity's role cache after a mutation settles.
     */
    public function invalidateModelRoleCacheForIdentityAfterMutation(
        string $morphType,
        int|string $modelKey,
        ?PermissionPartition $partition,
        int|string|null $team,
    ): void {
        $runtimeKey = $this->modelRuntimeCacheKeyForIdentity(
            $morphType,
            $modelKey,
            $partition,
            $team,
        );

        $this->settleCacheMutation(
            $this->modelCacheKeyForIdentity(
                $this->modelRolesCacheKeyPrefix,
                $morphType,
                $modelKey,
                $partition,
                $team,
            ),
            function () use ($runtimeKey): void {
                $this->forgetRuntimeCacheItem(self::MODEL_ROLE_ASSIGNMENTS_CONTEXT_KEY, $runtimeKey);
                $this->forgetRuntimeCacheItem(self::MODEL_VIA_ROLE_PERMISSIONS_CONTEXT_KEY, $runtimeKey);
                $this->forgetRuntimeCacheItem(self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY, $runtimeKey);
            },
        );
    }

    /**
     * Invalidate a model's permission cache after a mutation settles.
     */
    public function invalidateModelPermissionCacheAfterMutation(
        Model $model,
        ?PermissionPartition $partition,
        int|string|null $team,
    ): void {
        $this->invalidateModelPermissionCacheForIdentityAfterMutation(
            $model->getMorphClass(),
            (string) $model->getKey(),
            $partition,
            $team,
        );
    }

    /**
     * Invalidate an exact model identity's permission cache after a mutation settles.
     */
    public function invalidateModelPermissionCacheForIdentityAfterMutation(
        string $morphType,
        int|string $modelKey,
        ?PermissionPartition $partition,
        int|string|null $team,
    ): void {
        $runtimeKey = $this->modelRuntimeCacheKeyForIdentity(
            $morphType,
            $modelKey,
            $partition,
            $team,
        );

        $this->settleCacheMutation(
            $this->modelCacheKeyForIdentity(
                $this->modelPermissionsCacheKeyPrefix,
                $morphType,
                $modelKey,
                $partition,
                $team,
            ),
            function () use ($runtimeKey): void {
                $this->forgetRuntimeCacheItem(self::MODEL_DIRECT_PERMISSIONS_CONTEXT_KEY, $runtimeKey);
                $this->forgetRuntimeCacheItem(self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY, $runtimeKey);
            },
        );
    }

    /**
     * Remember a model's permissions granted through roles.
     *
     * @param Closure(): BaseCollection<int, Model&PermissionContract> $callback
     * @return BaseCollection<int, Model&PermissionContract>
     */
    public function rememberModelViaRolePermissions(Model $model, Closure $callback): BaseCollection
    {
        return $this->rememberRuntimeCollection(self::MODEL_VIA_ROLE_PERMISSIONS_CONTEXT_KEY, $this->modelRuntimeCacheKey($model), $callback);
    }

    /**
     * Remember a model's hydrated direct permissions.
     *
     * @param Closure(): BaseCollection<int, Model&PermissionContract> $callback
     * @return BaseCollection<int, Model&PermissionContract>
     */
    public function rememberModelDirectPermissions(Model $model, Closure $callback): BaseCollection
    {
        return $this->rememberRuntimeCollection(self::MODEL_DIRECT_PERMISSIONS_CONTEXT_KEY, $this->modelRuntimeCacheKey($model), $callback);
    }

    /**
     * Remember a collection in the current coroutine.
     *
     * @template TCollection of BaseCollection
     * @param Closure(): TCollection $load
     * @return TCollection
     */
    private function rememberRuntimeCollection(string $contextKey, string $key, Closure $load): BaseCollection
    {
        $collection = CoroutineContext::get($contextKey, [])[$key] ?? null;
        if ($collection !== null) {
            return $collection;
        }

        $revision = $this->cacheRevision();
        $collection = $load();
        $this->publishRuntimeValue($contextKey, $key, $revision, $collection);

        return $collection;
    }

    /**
     * Remember a model's role assignment ids.
     *
     * @param Closure(): array<int, array<string, mixed>> $callback
     * @return array<int, array<string, mixed>>
     */
    public function rememberModelRoleAssignments(Model $model, Closure $callback): array
    {
        $key = $this->modelRuntimeCacheKey($model);
        $assignments = CoroutineContext::get(self::MODEL_ROLE_ASSIGNMENTS_CONTEXT_KEY, [])[$key] ?? null;

        if ($assignments !== null) {
            return $assignments;
        }

        $revision = $this->cacheRevision();
        $cacheKey = $this->modelCacheKey($this->modelRolesCacheKeyPrefix, $model);
        $assignments = $this->rememberSharedOrDirtyValue(
            $cacheKey,
            $callback,
            fn (): array => [$this->modelCacheKey($this->modelPermissionsCacheKeyPrefix, $model)],
        );
        $this->publishRuntimeValue(self::MODEL_ROLE_ASSIGNMENTS_CONTEXT_KEY, $key, $revision, $assignments);

        return $assignments;
    }

    /**
     * Remember a model's permission assignment ids.
     *
     * @param Closure(): array<int, array{is_denied: bool, ...<string, int|string>}> $callback
     * @return array<int, array{is_denied: bool, ...<string, int|string>}>
     */
    public function rememberModelPermissionAssignments(Model $model, Closure $callback): array
    {
        $cacheKey = $this->modelCacheKey($this->modelPermissionsCacheKeyPrefix, $model);

        /** @var array<int, array{is_denied: bool, ...<string, int|string>}> */
        return $this->rememberSharedOrDirtyValue(
            $cacheKey,
            $callback,
            fn (): array => [$this->modelCacheKey($this->modelRolesCacheKeyPrefix, $model)],
        );
    }

    /**
     * Build the cache key for model assignment caches.
     */
    protected function modelCacheKey(string $prefix, Model $model): string
    {
        return $this->modelCacheKeyForIdentity(
            $prefix,
            $model->getMorphClass(),
            (string) $model->getKey(),
            $this->resolvePartition(),
            $this->teams ? $this->getPermissionsTeamId() : null,
        );
    }

    /**
     * Build an assignment cache key for an explicit identity and context.
     */
    protected function modelCacheKeyForIdentity(
        string $prefix,
        string $morphType,
        int|string $modelKey,
        ?PermissionPartition $partition,
        int|string|null $team,
    ): string {
        return implode(':', [
            $this->partitionedCacheKey($prefix, $partition),
            PermissionPartition::encodeCacheSegment($this->modelAssignmentCacheToken($partition)),
            PermissionPartition::encodeCacheSegment($morphType),
            PermissionPartition::encodeCacheSegment($modelKey),
            PermissionPartition::encodeCacheSegment($this->teams ? $team : null),
        ]);
    }

    /**
     * Build the runtime cache key segment for coroutine-local model state.
     */
    protected function modelRuntimeCacheKey(Model $model): string
    {
        return $this->modelRuntimeCacheKeyForIdentity(
            $model->getMorphClass(),
            (string) $model->getKey(),
            $this->resolvePartition(),
            $this->teams ? $this->getPermissionsTeamId() : null,
        );
    }

    /**
     * Build a coroutine-local cache key for an explicit identity and context.
     */
    protected function modelRuntimeCacheKeyForIdentity(
        string $morphType,
        int|string $modelKey,
        ?PermissionPartition $partition,
        int|string|null $team,
    ): string {
        return implode(':', [
            $this->partitionRuntimePrefix($partition),
            PermissionPartition::encodeCacheSegment($this->modelAssignmentCacheToken($partition)),
            PermissionPartition::encodeCacheSegment($morphType),
            PermissionPartition::encodeCacheSegment($modelKey),
            PermissionPartition::encodeCacheSegment($this->teams ? $team : null),
        ]);
    }

    /**
     * Get the current model assignment cache token.
     */
    public function modelAssignmentCacheToken(?PermissionPartition $partition = null): string
    {
        $partition = $this->resolvedPartitionArgument($partition);
        $cacheKey = $this->partitionedCacheKey($this->modelCacheTokenKey, $partition);

        if ($this->cacheKeyIsDirty($cacheKey)) {
            $settlement = $this->settlementForConnection(
                $cacheKey,
                $this->permissionConnectionIdentity(),
            );

            if ($settlement !== null) {
                if ($settlement->provisionalToken === null) {
                    throw new LogicException('The provisional permission cache token must be a string.');
                }

                return $settlement->provisionalToken;
            }
        }

        return $this->cacheRepository()->remember($cacheKey, null, $this->newModelAssignmentCacheToken(...));
    }

    /**
     * Create a new model assignment cache namespace token.
     */
    protected function newModelAssignmentCacheToken(): string
    {
        return (string) Str::ulid();
    }

    /**
     * Forget the cached wildcard permission index.
     */
    public function forgetWildcardPermissionIndex(?Model $record = null): void
    {
        if ($record !== null && ! $record->exists) {
            return;
        }

        if ($record) {
            $this->forgetRuntimeCacheItem(
                self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY,
                $this->wildcardPermissionIndexKey($record),
            );

            return;
        }

        if (! static::partitioningEnabled()) {
            $this->advanceCacheRevision();
            CoroutineContext::forget(self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY);

            return;
        }

        $this->forgetRuntimeCacheItemsForPartition(
            self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY,
            $this->resolvePartition(),
        );
    }

    /**
     * Get the wildcard permission index for a model.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getWildcardPermissionIndex(Model $record): array
    {
        return $this->wildcardPermissionIndexes($record)['allowed'];
    }

    /**
     * Get the wildcard index of a model's denied permissions.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDeniedWildcardPermissionIndex(Model $record): array
    {
        return $this->wildcardPermissionIndexes($record)['denied'];
    }

    /**
     * Get a model's allowed and denied wildcard indexes.
     *
     * Both live in one entry, so every wildcard index invalidation clears them together.
     *
     * @return array{allowed: array<string, array<string, mixed>>, denied: array<string, array<string, mixed>>}
     */
    private function wildcardPermissionIndexes(Model $record): array
    {
        if (! $record->exists) {
            return $this->buildWildcardPermissionIndexes($record);
        }

        $key = $this->wildcardPermissionIndexKey($record);
        $indexes = CoroutineContext::get(self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY, [])[$key] ?? null;

        if ($indexes !== null) {
            return $indexes;
        }

        $revision = $this->cacheRevision();
        $indexes = $this->buildWildcardPermissionIndexes($record);
        $this->publishRuntimeValue(self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY, $key, $revision, $indexes);

        return $indexes;
    }

    /**
     * Build both wildcard indexes from the record's current assignments.
     *
     * @return array{allowed: array<string, array<string, mixed>>, denied: array<string, array<string, mixed>>}
     */
    private function buildWildcardPermissionIndexes(Model $record): array
    {
        /** @var Wildcard $wildcard */
        $wildcard = $this->app->make($record->getWildcardClass(), ['record' => $record]); // @phpstan-ignore method.notFound (the record uses HasPermissions)

        return [
            'allowed' => $wildcard->getIndex(),
            'denied' => $wildcard->getDeniedIndex(),
        ];
    }

    /**
     * Build the coroutine-local wildcard permission index key.
     */
    protected function wildcardPermissionIndexKey(Model $record): string
    {
        return $this->modelRuntimeCacheKey($record);
    }

    /**
     * Get the current coroutine's permission cache revision.
     */
    private function cacheRevision(): int
    {
        return CoroutineContext::get(self::CACHE_REVISION_CONTEXT_KEY, 0);
    }

    /**
     * Prevent reads already in progress from repopulating an invalidated cache.
     */
    private function advanceCacheRevision(): void
    {
        CoroutineContext::set(self::CACHE_REVISION_CONTEXT_KEY, $this->cacheRevision() + 1);
    }

    /**
     * Publish only the entry we loaded. Observers can change other entries during a read.
     */
    private function publishRuntimeValue(string $contextKey, string $key, int $revision, mixed $value, ?string $sourceIdentity = null): void
    {
        if ($revision !== $this->cacheRevision()) {
            return;
        }

        $context = CoroutineContext::getContainer();
        if ($sourceIdentity !== null) {
            $values = $context[$contextKey][$key] ?? [];
            $values[$sourceIdentity] = $value;
            $value = $values;
        }

        if ($context instanceof ArrayObject) {
            $context[$contextKey][$key] = $value;
        } else {
            $items = $context[$contextKey] ?? [];
            $items[$key] = $value;
            CoroutineContext::set($contextKey, $items);
        }
    }

    /**
     * Forget one item from a coroutine-local permission cache.
     */
    protected function forgetRuntimeCacheItem(string $contextKey, string $itemKey): void
    {
        $this->advanceCacheRevision();
        $context = CoroutineContext::getContainer();
        if (! isset($context[$contextKey])) {
            return;
        }

        if ($context instanceof ArrayObject) {
            unset($context[$contextKey][$itemKey]);

            return;
        }

        $items = $context[$contextKey];
        unset($items[$itemKey]);
        CoroutineContext::set($contextKey, $items);
    }

    /**
     * Forget coroutine-local permission cache items for a partition.
     */
    protected function forgetRuntimeCacheItemsForPartition(
        string $contextKey,
        ?PermissionPartition $partition,
    ): void {
        $this->advanceCacheRevision();
        $prefix = $this->partitionRuntimePrefix($partition) . ':';
        $items = CoroutineContext::get($contextKey, []);

        foreach (array_keys($items) as $itemKey) {
            if (is_string($itemKey) && str_starts_with($itemKey, $prefix)) {
                unset($items[$itemKey]);
            }
        }

        CoroutineContext::set($contextKey, $items);
    }

    /**
     * Clear already-loaded permissions collection.
     */
    public function clearPermissionsCollection(): void
    {
        $this->clearAllPermissionRuntimeState();
    }

    /**
     * Clear all permission runtime state in the current coroutine.
     */
    protected function clearAllPermissionRuntimeState(): void
    {
        $this->advanceCacheRevision();
        CoroutineContext::forget(self::PERMISSION_CATALOG_CONTEXT_KEY);
        CoroutineContext::forget(self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY);
        CoroutineContext::forget(self::MODEL_VIA_ROLE_PERMISSIONS_CONTEXT_KEY);
        CoroutineContext::forget(self::MODEL_ROLE_ASSIGNMENTS_CONTEXT_KEY);
        CoroutineContext::forget(self::MODEL_DIRECT_PERMISSIONS_CONTEXT_KEY);
        CoroutineContext::forget(self::MODEL_CLASS_CATALOG_CONTEXT_KEY);
    }

    /**
     * Clear permission runtime state for an explicit partition.
     */
    protected function clearPermissionRuntimeStateFor(?PermissionPartition $partition): void
    {
        if (! static::partitioningEnabled()) {
            $this->clearAllPermissionRuntimeState();

            return;
        }

        $this->forgetRuntimeCacheItem(self::PERMISSION_CATALOG_CONTEXT_KEY, $this->partitionedCacheKey($this->cacheKey, $partition));

        $this->forgetRuntimeCacheItemsForPartition(
            self::WILDCARD_PERMISSION_INDEX_CONTEXT_KEY,
            $partition,
        );
        $this->forgetRuntimeCacheItemsForPartition(
            self::MODEL_VIA_ROLE_PERMISSIONS_CONTEXT_KEY,
            $partition,
        );
        $this->forgetRuntimeCacheItemsForPartition(
            self::MODEL_ROLE_ASSIGNMENTS_CONTEXT_KEY,
            $partition,
        );
        $this->forgetRuntimeCacheItemsForPartition(
            self::MODEL_DIRECT_PERMISSIONS_CONTEXT_KEY,
            $partition,
        );
        $this->forgetRuntimeCacheItemsForPartition(
            self::MODEL_CLASS_CATALOG_CONTEXT_KEY,
            $partition,
        );
    }

    /**
     * Mark the context that produced a loaded permission relation.
     *
     * @param BaseCollection<array-key, mixed> $collection
     */
    public function markLoadedRelation(
        Model $model,
        string $relation,
        BaseCollection $collection,
        PermissionRelationContext $context,
    ): void {
        if (! static::partitioningEnabled() && ! $this->teams) {
            return;
        }

        $relations = $this->loadedRelationProvenance[$model] ?? [];
        $relations[$relation] = [
            'collection' => WeakReference::create($collection),
            'context' => $context,
        ];
        $this->loadedRelationProvenance[$model] = $relations;
    }

    /**
     * Determine whether a loaded permission relation matches current context.
     */
    public function loadedRelationIsCurrent(Model $model, string $relation): bool
    {
        if (! static::partitioningEnabled() && ! $this->teams) {
            return true;
        }

        if (! $model->relationLoaded($relation)) {
            return false;
        }

        $provenance = ($this->loadedRelationProvenance[$model] ?? [])[$relation] ?? null;

        if ($provenance === null
            || $provenance['collection']->get() !== $model->getRelation($relation)) {
            return false;
        }

        $capturedPartition = $provenance['context']->partition;
        $currentPartition = $this->resolvePartition();

        if (($capturedPartition === null) !== ($currentPartition === null)) {
            return false;
        }

        if ($capturedPartition
            && ($currentPartition === null
                || $capturedPartition->column !== $currentPartition->column
                || ! $capturedPartition->matches($currentPartition->value))) {
            return false;
        }

        return ! $provenance['context']->teamScoped
            || self::attributeMatches(
                $provenance['context']->team,
                $this->getPermissionsTeamId(),
            );
    }

    /**
     * Forget loaded permission relation provenance for a model.
     */
    public function forgetLoadedRelationProvenance(Model $model, ?string $relation = null): void
    {
        if (! isset($this->loadedRelationProvenance[$model])) {
            return;
        }

        if ($relation === null) {
            unset($this->loadedRelationProvenance[$model]);

            return;
        }

        $relations = $this->loadedRelationProvenance[$model];
        unset($relations[$relation]);

        if ($relations === []) {
            unset($this->loadedRelationProvenance[$model]);

            return;
        }

        $this->loadedRelationProvenance[$model] = $relations;
    }

    /**
     * Get the permission catalog, whose models are hydrated as lookups ask for them.
     */
    private function permissionCatalog(): PermissionCatalog
    {
        $contextKey = $this->getCacheKey();
        $catalog = CoroutineContext::get(self::PERMISSION_CATALOG_CONTEXT_KEY, [])[$contextKey] ?? null;

        if ($catalog !== null) {
            return $catalog;
        }

        $revision = $this->cacheRevision();
        /** @var array{permissions: array<int, array<string, mixed>>, roles: array<int, array<string, mixed>>, hasDeniedRolePermissions: bool} $payload */
        $payload = $this->rememberSharedOrDirtyValue(
            $contextKey,
            fn (): array => $this->getSerializedPermissionsForCache(),
            fn (): array => [$this->partitionedCacheKey($this->modelCacheTokenKey)],
        );

        $catalog = new PermissionCatalog(
            $payload,
            new PermissionRelationContext($this->resolvePartition(), false, null),
            // @phpstan-ignore method.nonObject (the database service provider sets the resolver)
            Model::getConnectionResolver()->getDefaultConnection(),
        );

        $this->publishRuntimeValue(self::PERMISSION_CATALOG_CONTEXT_KEY, $contextKey, $revision, $catalog);

        return $catalog;
    }

    /**
     * Get the permissions based on the passed params.
     *
     * @param array<string, mixed> $params
     * @param null|class-string<Model> $permissionClass
     * @return Collection<int, Model>
     */
    public function getPermissions(array $params = [], bool $onlyOne = false, ?string $permissionClass = null): Collection
    {
        $permissionClass ??= $this->permissionClass;

        if ($permissionClass !== $this->permissionClass) {
            $this->validatePermissionClass($permissionClass);
        }

        if (! is_a($this->permissionClass, $permissionClass, true)) {
            return $this->filterModels(
                $this->modelClassCatalog(
                    'permission',
                    $permissionClass,
                    fn (): Collection => $this->getPermissionsWithRoles($permissionClass),
                ),
                $params,
                $onlyOne,
            );
        }

        $params = $this->normalizeConfiguredModelKeyFilter(
            $params,
            $permissionClass,
            $this->permissionClass,
        );

        $indexed = $this->indexedModels($params, $onlyOne, 'permission');

        if ($indexed !== null) {
            return $indexed;
        }

        return $this->filterModels($this->allCatalogModels($this->permissionCatalog(), false), $params, $onlyOne);
    }

    /**
     * Get the permissions assigned to any of the given roles, in catalog order.
     *
     * @internal
     *
     * @param array<int, int|string|Stringable> $roleKeys
     * @param null|class-string<Model> $permissionClass
     * @return Collection<int, Model>
     */
    public function getPermissionsForRoles(array $roleKeys, ?string $permissionClass = null): Collection
    {
        if ($permissionClass !== null && $permissionClass !== $this->permissionClass) {
            return $this->getPermissions([], false, $permissionClass);
        }

        $catalog = $this->permissionCatalog();
        $index = $this->catalogIndex($catalog, false);

        if ($catalog->rolePermissions === null) {
            $catalog->rolePermissions = [];

            foreach ($index->items as $position => $item) {
                foreach ((array) $item['roles'] as $roleKey) {
                    $catalog->rolePermissions[(string) $roleKey][] = $position;
                }
            }
        }

        $positions = [];

        foreach ($roleKeys as $roleKey) {
            foreach ($catalog->rolePermissions[(string) $roleKey] ?? [] as $position) {
                $positions[$position] = true;
            }
        }

        ksort($positions);
        $permissions = [];

        foreach ($positions as $position => $_) {
            $permissions[] = $index->models[$position] ?? $this->hydrateCatalogModel($catalog, false, $position);
        }

        return new Collection($permissions);
    }

    /**
     * Get the roles based on the passed params.
     *
     * @param array<string, mixed> $params
     * @param null|class-string<Model> $roleClass
     * @return Collection<int, Model>
     */
    public function getRoles(array $params = [], bool $onlyOne = false, ?string $roleClass = null): Collection
    {
        $roleClass ??= $this->roleClass;

        if ($roleClass !== $this->roleClass) {
            $this->validateRoleClass($roleClass);
        }

        if (! is_a($this->roleClass, $roleClass, true)) {
            return $this->filterModels(
                $this->teamScopedRoles($this->modelClassCatalog(
                    'role',
                    $roleClass,
                    fn (): Collection => $roleClass::select()->get(),
                )),
                $params,
                $onlyOne,
            );
        }

        $params = $this->normalizeConfiguredModelKeyFilter(
            $params,
            $roleClass,
            $this->roleClass,
        );

        $indexed = $this->indexedModels($params, $onlyOne, 'role');

        if ($indexed !== null) {
            return $indexed;
        }

        return $this->filterModels(
            $this->teamScopedRoles($this->allCatalogModels($this->permissionCatalog(), true)),
            $params,
            $onlyOne,
        );
    }

    /**
     * Get a class-specific catalog for the current coroutine and partition.
     *
     * @param Closure(): Collection<int, Model> $load
     * @return Collection<int, Model>
     */
    private function modelClassCatalog(string $type, string $modelClass, Closure $load): Collection
    {
        $key = implode(':', [
            $this->partitionRuntimePrefix($this->resolvePartition()),
            $type,
            PermissionPartition::encodeCacheSegment($modelClass),
        ]);

        return $this->rememberRuntimeCollection(self::MODEL_CLASS_CATALOG_CONTEXT_KEY, $key, $load);
    }

    /**
     * Normalize a requested base model's primary-key filter to the configured model.
     *
     * @param array<string, mixed> $params
     * @param class-string<Model> $requestedClass
     * @param class-string<Model> $configuredClass
     * @return array<string, mixed>
     */
    private function normalizeConfiguredModelKeyFilter(
        array $params,
        string $requestedClass,
        string $configuredClass,
    ): array {
        $requestedKey = Guard::getModelKeyName($requestedClass);
        $configuredKey = Guard::getModelKeyName($configuredClass);

        if ($requestedKey === $configuredKey || ! array_key_exists($requestedKey, $params)) {
            return $params;
        }

        $params[$configuredKey] = $params[$requestedKey];
        unset($params[$requestedKey]);

        return $params;
    }

    /**
     * Filter roles to the current team boundary.
     *
     * @param Collection<int, Model> $roles
     * @return Collection<int, Model>
     */
    private function teamScopedRoles(Collection $roles): Collection
    {
        if (! $this->teams) {
            return $roles;
        }

        return $roles->filter(fn (Model $role): bool => $this->roleMatchesCurrentTeam($role));
    }

    /**
     * Get indexed models for supported exact lookup shapes.
     *
     * The indexes reflect cached models as they were loaded. Callers save changed models before further
     * lookups, which refreshes the catalog, so lookups stay O(1) without rescanning returned models.
     *
     * @param array<string, mixed> $params
     * @return null|Collection<int, Model>
     */
    protected function indexedModels(array $params, bool $onlyOne, string $modelType): ?Collection
    {
        if ($params === []) {
            return null;
        }

        $isRole = $modelType === 'role';
        $catalog = $this->permissionCatalog();
        $index = $this->catalogIndex($catalog, $isRole);
        $keyName = Guard::getModelKeyName($isRole ? $this->roleClass : $this->permissionClass);
        $hasGuard = array_key_exists('guard_name', $params);
        $count = count($params);

        if (array_key_exists($keyName, $params)
            && ($count === 1 || ($count === 2 && $hasGuard && $keyName !== 'guard_name'))) {
            $ids = Arr::wrap($params[$keyName]);

            if (! $index->keyLookups || ! self::indexableLookupValues($ids)) {
                return null;
            }

            $matches = [];

            foreach ($ids as $id) {
                $position = $index->byKey[$id] ?? null;

                if ($position === null) {
                    continue;
                }

                $model = $index->models[$position] ?? $this->hydrateCatalogModel($catalog, $isRole, $position);

                if ($hasGuard && ! self::attributeMatches($model->getAttribute('guard_name'), $params['guard_name'])) {
                    continue;
                }

                if ($isRole && ! $this->roleMatchesCurrentTeam($model)) {
                    continue;
                }

                $matches[$position] = $model;
            }

            return $this->collectionFromIndexedModels($matches, $onlyOne);
        }

        if ($count === 2 && $hasGuard && array_key_exists('name', $params)) {
            $names = Arr::wrap($params['name']);
            $guards = Arr::wrap($params['guard_name']);

            if ($index->names === null || ! self::indexableLookupValues($names) || ! self::indexableLookupValues($guards)) {
                return null;
            }

            $matches = [];

            foreach ($guards as $guardName) {
                $positions = $index->names[$guardName] ?? null;
                if ($positions === null) {
                    continue;
                }

                foreach ($names as $name) {
                    $entry = $positions[$name] ?? null;
                    if (is_int($entry)) {
                        $model = $index->models[$entry] ?? $this->hydrateCatalogModel($catalog, $isRole, $entry);
                        if (! $isRole || $this->roleMatchesCurrentTeam($model)) {
                            $matches[$entry] = $model;
                        }

                        continue;
                    }

                    foreach ($entry ?? [] as $position) {
                        $model = $index->models[$position] ?? $this->hydrateCatalogModel($catalog, $isRole, $position);

                        if (! $isRole || $this->roleMatchesCurrentTeam($model)) {
                            $matches[$position] = $model;
                        }
                    }
                }
            }

            return $this->collectionFromIndexedModels($matches, $onlyOne);
        }

        return null;
    }

    /**
     * Determine if a cached role matches the current team scope.
     */
    private function roleMatchesCurrentTeam(Model $role): bool
    {
        if (! $this->teams) {
            return true;
        }

        $teamId = $this->getPermissionsTeamId();
        $roleTeamId = $role->getAttribute($this->teamsKey);

        return $roleTeamId === null || self::attributeMatches($roleTeamId, $teamId);
    }

    /**
     * Build a collection from indexed models in catalog order.
     *
     * @param array<int, Model> $models
     * @return Collection<int, Model>
     */
    private function collectionFromIndexedModels(array $models, bool $onlyOne): Collection
    {
        if (count($models) > 1) {
            ksort($models);
        }

        return new Collection($onlyOne ? array_slice($models, 0, 1) : array_values($models));
    }

    /**
     * Filter a model collection by attributes.
     *
     * @param Collection<int, Model> $models
     * @param array<string, mixed> $params
     * @return Collection<int, Model>
     */
    protected function filterModels(Collection $models, array $params, bool $onlyOne): Collection
    {
        $matches = static function (Model $model) use ($params): bool {
            return array_all($params, fn ($value, $attribute) => self::attributeMatches(
                $model->getAttribute($attribute),
                $value,
            ));
        };

        if (! $onlyOne) {
            return $models->filter($matches);
        }

        $model = $models->first($matches);

        return new Collection($model === null ? [] : [$model]);
    }

    /**
     * Determine if an attribute matches a requested value.
     */
    protected static function attributeMatches(mixed $actual, mixed $expected): bool
    {
        if (is_array($expected)) {
            return array_any($expected, fn ($value): bool => self::attributeMatches($actual, $value));
        }

        // Attributes and lookup values may be enums, such as names read through an enum accessor, which match by their values.
        $actual = enum_value($actual);
        $expected = enum_value($expected);

        if ($actual === $expected) {
            return true;
        }

        return (is_int($actual) || is_string($actual) || $actual instanceof Stringable)
            && (is_int($expected) || is_string($expected) || $expected instanceof Stringable)
            && (string) $actual === (string) $expected;
    }

    /**
     * Get the permission model class.
     *
     * @return class-string<Model&PermissionContract>
     */
    public function getPermissionClass(): string
    {
        return $this->permissionClass;
    }

    /**
     * Get the connection that owns permission storage.
     */
    public function getPermissionConnection(): Connection
    {
        return (new $this->permissionClass)->getConnection();
    }

    /**
     * Get the identity of the permission storage connection.
     *
     * A base name and its write alias own separate transactions, so the role is part of the identity.
     */
    private function permissionConnectionIdentity(): string
    {
        return $this->getPermissionConnection()->getNameWithReadWriteType() ?? '';
    }

    /**
     * Run a permission-storage mutation in step with its subject transaction.
     *
     * @param Closure(): void $mutation
     */
    public function runPermissionStorageMutationAfterSubjectCommit(
        Connection $subjectConnection,
        Closure $mutation,
    ): void {
        if (! $subjectConnection->hasApplicableTransaction()) {
            $mutation();

            return;
        }

        $permission = new $this->permissionClass;

        if ($permission->hasApplicableTransaction() && $permission->getConnection() === $subjectConnection) {
            $mutation();

            return;
        }

        // The subject can commit after the caller's usingConnection() scope has ended.
        $database = $this->app->make(DatabaseManager::class);
        $default = $database->getDefaultConnection();
        assert($default !== null);
        $name = $permission->getConnectionName();
        ConnectionName::requireWritable($name === null || $name === '' ? $default : $name);

        $subjectConnection->afterCommit(static fn () => $database->usingConnection($default, $mutation));
    }

    /**
     * Get the current global permission cache key.
     */
    public function getCacheKey(): string
    {
        return $this->partitionedCacheKey($this->cacheKey);
    }

    /**
     * Add the permission partition to a cache key.
     */
    protected function partitionedCacheKey(
        string $key,
        ?PermissionPartition $partition = null,
    ): string {
        $partition = $this->resolvedPartitionArgument($partition);

        return $partition
            ? $key . ':partition:' . $partition->cacheSegment()
            : $key;
    }

    /**
     * Resolve an optional explicit partition argument.
     */
    protected function resolvedPartitionArgument(?PermissionPartition $partition): ?PermissionPartition
    {
        return static::partitioningEnabled()
            ? ($partition ?? $this->resolvePartition())
            : null;
    }

    /**
     * Build the runtime key prefix for a partition.
     */
    protected function partitionRuntimePrefix(?PermissionPartition $partition): string
    {
        return $this->partitionedCacheKey('permission-runtime', $partition);
    }

    /**
     * Set the permission model class.
     *
     * The model class is stored on the singleton registrar and affects every
     * later permission lookup in this worker.
     *
     * @param class-string<Model&PermissionContract> $permissionClass
     */
    #[BootOrTestsOnly]
    public function setPermissionClass(string $permissionClass): static
    {
        $this->validatePermissionClass($permissionClass);
        $this->permissionClass = $permissionClass;
        $this->config->set('permission.models.permission', $permissionClass);
        $this->app->bind(PermissionContract::class, $permissionClass);
        $this->assignmentPivotClasses = [];
        $this->resetCacheAfterBootConfigurationChange();

        return $this;
    }

    /**
     * Get the role model class.
     *
     * @return class-string<Model&RoleContract>
     */
    public function getRoleClass(): string
    {
        return $this->roleClass;
    }

    /**
     * Set the role model class.
     *
     * The model class is stored on the singleton registrar and affects every
     * later role lookup in this worker.
     *
     * @param class-string<Model&RoleContract> $roleClass
     */
    #[BootOrTestsOnly]
    public function setRoleClass(string $roleClass): static
    {
        $this->validateRoleClass($roleClass);
        $this->roleClass = $roleClass;
        $this->config->set('permission.models.role', $roleClass);
        $this->app->bind(RoleContract::class, $roleClass);
        $this->assignmentPivotClasses = [];
        $this->resetCacheAfterBootConfigurationChange();

        return $this;
    }

    /**
     * Get the team model class.
     *
     * @return null|class-string<Model>
     */
    public function getTeamClass(): ?string
    {
        return $this->teamClass;
    }

    /**
     * Get the pivot class selected by a model's public assignment relation.
     *
     * @return class-string<Pivot>
     */
    public function getAssignmentPivotClass(Model $model, string $relation): string
    {
        $modelClass = $model::class;

        if (isset($this->assignmentPivotClasses[$modelClass][$relation])) {
            return $this->assignmentPivotClasses[$modelClass][$relation];
        }

        /** @var BelongsToMany<*, *, *, *> $assignmentRelation */
        $assignmentRelation = $model->{$relation}();

        return $this->assignmentPivotClasses[$modelClass][$relation] = $assignmentRelation->getPivotClass();
    }

    /**
     * Set the team model class.
     *
     * The model class is stored on the singleton registrar and affects every
     * later team permission lookup in this worker.
     *
     * @param null|class-string<Model> $teamClass
     */
    #[BootOrTestsOnly]
    public function setTeamClass(?string $teamClass): static
    {
        $this->teamClass = $teamClass;
        $this->config->set('permission.models.team', $teamClass);
        $this->resetCacheAfterBootConfigurationChange();

        return $this;
    }

    /**
     * Reset cached permission state after changing boot-time model configuration.
     */
    protected function resetCacheAfterBootConfigurationChange(): void
    {
        $resolver = static::$partitionResolver;
        $column = static::$partitionColumn;

        if ($resolver === null || $column === null) {
            $this->forgetCachedPermissions();

            return;
        }

        $value = $resolver();

        if ($value === null || $value === '') {
            $this->clearAllPermissionRuntimeState();

            return;
        }

        $this->forgetCachedPermissionsFor(new PermissionPartition($column, $value));
    }

    /**
     * Get the unmemoized repository for observing committed shared cache state.
     */
    public function getCacheRepository(): Repository
    {
        return $this->configuredCacheRepository();
    }

    /**
     * Get the cache store.
     */
    public function getCacheStore(): Store
    {
        return $this->configuredCacheRepository()->getStore();
    }

    /**
     * Get permissions with their roles.
     *
     * @return Collection<int, Model>
     */
    protected function getPermissionsWithRoles(?string $permissionClass = null): Collection
    {
        $permissionClass ??= $this->permissionClass;

        return $permissionClass::select()->with('roles')->get();
    }

    /**
     * Get roles for cache.
     *
     * @return Collection<int, Model&RoleContract>
     */
    protected function getRolesForCache(): Collection
    {
        return $this->roleClass::select()->get();
    }

    /**
     * Determine whether role-permission links can be streamed directly for the cache payload.
     */
    private function canStreamRolePermissionLinksForCache(): bool
    {
        // Custom hydration, scopes and observers can change the attributes or pivot data being cached.
        if ($this::class !== self::class
            || $this->permissionClass !== Permission::class
            || $this->roleClass !== Role::class) {
            return false;
        }

        foreach ([new Permission, new Role] as $model) {
            foreach ($model->getGlobalScopes() as $identifier => $scope) {
                if ($identifier !== PermissionPartitionScope::class || ! ($scope instanceof PermissionPartitionScope)) {
                    return false;
                }
            }

            if ($model::getEventDispatcher()?->hasListeners('eloquent.retrieved: ' . $model::class)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Serialize permissions for cache.
     *
     * @return array{permissions: array<int, array<string, mixed>>, roles: array<int, array<string, mixed>>, hasDeniedRolePermissions: bool}
     */
    private function getSerializedPermissionsForCache(): array
    {
        $except = $this->config->array(
            'permission.cache.column_names_except',
            self::DEFAULT_CACHE_COLUMN_NAMES_EXCEPT,
        );
        $hasDeniedRolePermissions = false;

        if ($this->canStreamRolePermissionLinksForCache()) {
            $permissions = $this->serializeStockPermissionsForCache($except, $hasDeniedRolePermissions);
        } else {
            $permissions = $this->getPermissionsWithRoles()
                ->map(function (Model $permission) use ($except, &$hasDeniedRolePermissions): array {
                    $roleKeys = [];
                    $deniedRoleKeys = [];

                    foreach ($permission->getRelation('roles') as $role) {
                        $roleKeys[] = $role->getKey();

                        if ($role->getRelation('pivot')->is_denied) {
                            $deniedRoleKeys[] = $role->getKey();
                        }
                    }

                    $hasDeniedRolePermissions = $hasDeniedRolePermissions || $deniedRoleKeys !== [];

                    // Role keys instead of pivot rows keep the payload small; hydration rebuilds the pivots.
                    return [
                        'attributes' => Arr::except($permission->getAttributes(), $except),
                        'roles' => $roleKeys,
                        'denied_roles' => $deniedRoleKeys,
                    ];
                })
                ->values()
                ->all();
        }

        return [
            'permissions' => $permissions,
            'roles' => $this->getRolesForCache()
                ->map(fn (Model $role): array => [
                    'attributes' => Arr::except($role->getAttributes(), $except),
                ])
                ->values()
                ->all(),
            'hasDeniedRolePermissions' => $hasDeniedRolePermissions,
        ];
    }

    /**
     * Serialize stock permissions and their role links without hydrating a Role and Pivot per link.
     *
     * @param array<int, string> $except
     * @return array<int, array<string, mixed>>
     */
    private function serializeStockPermissionsForCache(array $except, bool &$hasDeniedRolePermissions): array
    {
        $permissions = Permission::select()->get();

        if ($permissions->isEmpty()) {
            return [];
        }

        /** @var Permission $firstPermission */
        $firstPermission = $permissions->first();
        $relation = Relation::noConstraints(static fn (): BelongsToMany => $firstPermission->roles());
        $relation->addEagerConstraints($permissions->all());

        $roleInstance = $relation->getRelated();
        $roleKeyCast = $roleInstance->getCasts()[$roleInstance->getKeyName()] ?? null;
        $castsRoleKeyToInt = $roleKeyCast === 'int' || $roleKeyCast === 'integer';
        $query = $relation->getQuery()->select([
            $roleInstance->getQualifiedKeyName() . ' as role_key',
            $relation->getQualifiedForeignPivotKeyName() . ' as permission_key',
            $relation->qualifyPivotColumn('is_denied') . ' as is_denied',
        ])->toBase();

        $roleKeysByPermission = [];
        $deniedRoleKeysByPermission = [];

        foreach ($query->cursor() as $row) {
            $attributes = (array) $row;
            $permissionKey = (string) $attributes['permission_key'];
            $roleKey = $castsRoleKeyToInt ? (int) $attributes['role_key'] : $attributes['role_key'];
            $roleKeysByPermission[$permissionKey][] = $roleKey;

            if ($attributes['is_denied']) {
                $deniedRoleKeysByPermission[$permissionKey][] = $roleKey;
                $hasDeniedRolePermissions = true;
            }
        }

        $parentKey = $relation->getParentKeyName();
        $serialized = [];

        foreach ($permissions as $permission) {
            $permissionKey = (string) $permission->getAttribute($parentKey);
            $serialized[] = [
                'attributes' => Arr::except($permission->getAttributes(), $except),
                'roles' => $roleKeysByPermission[$permissionKey] ?? [],
                'denied_roles' => $deniedRoleKeysByPermission[$permissionKey] ?? [],
            ];
        }

        return $serialized;
    }

    /**
     * Determine if any role in the catalog is denied a permission.
     */
    public function hasDeniedRolePermissions(): bool
    {
        return $this->permissionCatalog()->hasDeniedRolePermissions;
    }

    /**
     * Get every role or permission of a catalog in cached order.
     *
     * @return Collection<int, Model>
     */
    private function allCatalogModels(PermissionCatalog $catalog, bool $roles): Collection
    {
        $index = $this->catalogIndex($catalog, $roles);

        if (! $index->complete) {
            foreach ($index->items as $position => $item) {
                if (! isset($index->models[$position])) {
                    $this->hydrateCatalogModel($catalog, $roles, $position);
                }
            }

            // Earlier lookups may have hydrated positions out of order.
            if (! array_is_list($index->models)) {
                ksort($index->models);
            }

            $index->complete = true;
        }

        return new Collection($index->models);
    }

    /**
     * Hydrate the role or permission at a position of an indexed catalog.
     */
    private function hydrateCatalogModel(PermissionCatalog $catalog, bool $roles, int $position): Model
    {
        $index = $roles ? $catalog->roles : $catalog->permissions;
        $item = $index->items[$position];
        $model = (clone $index->prototype)->setRawAttributes((array) $item['attributes'], true);

        if (! $roles) {
            $permissionRoles = $this->getHydratedPermissionRoleCollection(
                $catalog,
                $model,
                (array) $item['roles'],
                (array) $item['denied_roles'],
            );

            $model->setRelation('roles', $permissionRoles);
            $this->markLoadedRelation($model, 'roles', $permissionRoles, $catalog->context);
        }

        return $index->models[$position] = $model;
    }

    /**
     * Create the prototype that hydrated catalog models are cloned from.
     *
     * @param class-string<Model> $class
     */
    private function newCatalogModelPrototype(string $class, ?string $defaultConnection): Model
    {
        // Discard the constructor's default guard before keeping a prototype across requests.
        // Custom models may keep other request state, so build those per catalog.
        $model = $class === Permission::class || $class === Role::class
            // @phpstan-ignore hypervel.workerSharedState (the kept models hold no request state and are only ever cloned)
            ? clone ($this->catalogPrototypes[$class] ??= (new $class)->newInstance([], true)->setRawAttributes([], true))
            : (new $class)->newInstance([], true);
        $connection = $model->getConnectionName();

        if ($connection === null || $connection === '') {
            $connection = $defaultConnection;
        }

        // @phpstan-ignore argument.type (a default connection is configured)
        $connectionName = ConnectionName::parse($connection);

        // Name the connection like Eloquent hydration (Connection::getWritableName()) so catalog models
        // match database-loaded models in is() and contains(). Resolving the connection to read its name
        // would take a pooled connection on warm checks that otherwise use none.
        return $model->setConnection(
            $connectionName->isRead() ? $connectionName->base : $connectionName->requested,
        );
    }

    /**
     * Get the roles or permissions of a catalog, indexed by primary key and by guard and name.
     *
     * Lookups use the key and name indexes only when reading those attributes returns their
     * stored values, so indexed and filtered lookups agree. The indexes are built from the cached
     * attributes, so no model is hydrated and no name or guard accessor runs until a lookup asks.
     */
    private function catalogIndex(PermissionCatalog $catalog, bool $roles): PermissionCatalogModels
    {
        $index = $roles ? $catalog->roles : $catalog->permissions;

        if (isset($index->prototype)) {
            return $index;
        }

        $prototype = $this->newCatalogModelPrototype(
            $roles ? $this->getRoleClass() : $this->getPermissionClass(),
            $catalog->defaultConnection,
        );
        $keyName = $prototype->getKeyName();
        $readsStoredKey = self::readsStoredValue($prototype, $keyName, $prototype->getKeyType());
        $keyCast = $prototype->getCasts()[$keyName] ?? null;
        $castsKeyToInt = $keyCast === 'int' || $keyCast === 'integer';
        $castsKeyToString = $keyCast === 'string';
        $keyLookups = $readsStoredKey;
        $names = self::readsStoredValue($prototype, 'name') && self::readsStoredValue($prototype, 'guard_name')
            ? []
            : null;
        $byKey = [];

        foreach ($index->items as $position => $item) {
            $attributes = (array) $item['attributes'];

            if ($keyLookups || $roles) {
                if ($readsStoredKey) {
                    $rawKey = $attributes[$keyName] ?? null;
                    $validStoredKey = match (true) {
                        $castsKeyToInt => is_int($rawKey) || (is_string($rawKey) && (string) (int) $rawKey === $rawKey),
                        $castsKeyToString => is_string($rawKey),
                        default => is_int($rawKey) || is_string($rawKey),
                    };

                    if ($validStoredKey) {
                        $key = $rawKey;
                    } else {
                        $keyLookups = false;
                        $key = $roles ? (clone $prototype)->setRawAttributes($attributes, true)->getKey() : null;
                    }
                } else {
                    $key = (clone $prototype)->setRawAttributes($attributes, true)->getKey();
                }

                if (is_int($key) || is_string($key) || $key instanceof Stringable) {
                    $keyString = (string) $key;

                    if (isset($byKey[$keyString])) {
                        $keyLookups = false;
                    } else {
                        $byKey[$keyString] = $position;
                    }
                }
            }

            if ($names === null) {
                continue;
            }

            $guard = $attributes['guard_name'] ?? null;
            $name = $attributes['name'] ?? null;

            if (! is_string($guard) || ! is_string($name)) {
                $names = null;

                continue;
            }

            // Only repeated names, such as roles shared across teams, need a list.
            if (! isset($names[$guard][$name])) {
                $names[$guard][$name] = $position;
            } elseif (is_int($names[$guard][$name])) {
                $names[$guard][$name] = [$names[$guard][$name], $position];
            } else {
                $names[$guard][$name][] = $position;
            }
        }

        $index->byKey = $byKey;
        $index->names = $names;
        $index->keyLookups = $keyLookups;
        $index->prototype = $prototype;

        return $index;
    }

    /**
     * Determine if reading the attribute returns its stored value, allowing only the given cast.
     */
    private static function readsStoredValue(Model $model, string $attribute, ?string $allowedCast = null): bool
    {
        return ! $model->hasGetMutator($attribute)
            && ! $model->hasAttributeGetMutator($attribute)
            && (! $model->hasCast($attribute) || $model->getCasts()[$attribute] === $allowedCast);
    }

    /**
     * Determine if every value compares the same through the string-keyed indexes as through filtering.
     *
     * @param array<array-key, mixed> $values
     */
    private static function indexableLookupValues(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_int($value) && ! is_string($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the hydrated role collection for a cached permission.
     *
     * @param array<int, int|string|Stringable> $roleKeys
     * @param array<int, int|string|Stringable> $deniedRoleKeys
     * @return Collection<int, Model>
     */
    private function getHydratedPermissionRoleCollection(
        PermissionCatalog $catalog,
        Model $permission,
        array $roleKeys,
        array $deniedRoleKeys,
    ): Collection {
        if ($roleKeys === []) {
            return new Collection;
        }

        $roleIndex = $this->catalogIndex($catalog, true);
        $partition = $catalog->context->partition;

        if ($catalog->pivotPrototype === null) {
            // Each role-permission pivot is cloned from this one, which costs far less than building a pivot model per pivot.
            $catalog->pivotPrototype = Pivot::fromRawAttributes(
                $catalog->permissions->prototype,
                [],
                $this->config->string('permission.table_names.role_has_permissions'),
                true,
            )->setPivotKeys($this->pivotPermission, $this->pivotRole);

            if ($partition) {
                $catalog->pivotPrototype->setPivotConstraints([[
                    ['where', [
                        $partition->column,
                        '=',
                        $partition->value,
                    ]],
                ]]);
            }
        }

        $denied = $deniedRoleKeys === [] ? [] : array_flip(array_map(strval(...), $deniedRoleKeys));
        $basePivotAttributes = [
            $this->pivotPermission => $permission->getKey(),
            $this->pivotRole => null,
            'is_denied' => false,
        ];

        if ($partition) {
            $basePivotAttributes[$partition->column] = $partition->value;
        }

        $roles = [];

        foreach ($roleKeys as $roleKey) {
            $roleKeyString = (string) $roleKey;
            $position = $roleIndex->byKey[$roleKeyString] ?? null;

            if ($position === null) {
                continue;
            }

            $pivotAttributes = $basePivotAttributes;
            $pivotAttributes[$this->pivotRole] = $roleKey;
            $pivotAttributes['is_denied'] = isset($denied[$roleKeyString]);

            // Cloned from a role no lookup returns, so a change a caller made to a looked-up role stays out.
            $role = clone ($catalog->pivotRoles[$position] ??= (clone $roleIndex->prototype)
                ->setRawAttributes((array) $roleIndex->items[$position]['attributes'], true));
            // The pivot keeps the prototype's parent, which only supplies timestamp column names, and no related
            // model, which nothing reads. Pointing them at this permission and role would make each request's
            // catalog cyclic, so only the garbage collector could free it.
            $role->setRelation('pivot', (clone $catalog->pivotPrototype)->setRawAttributes($pivotAttributes, true));
            $roles[] = $role;
        }

        return new Collection($roles);
    }

    /**
     * Determine if a value is a UUID or ULID.
     */
    public static function isUid(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return match (strlen($value)) {
            36 => preg_match('/^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}$/iD', $value) > 0,
            26 => $value[0] <= '7' && strspn($value, '0123456789ABCDEFGHJKMNPQRSTVWXYZabcdefghjkmnpqrstvwxyz') === 26,
            default => false,
        };
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$partitionColumn = null;
        static::$partitionResolver = null;
        static::$initialized = false;
        static::$tenancy = null;
    }
}
