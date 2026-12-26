<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use ArrayAccess;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\NumberSyntax;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\QueueableCollection;
use Hypervel\Contracts\Queue\QueueableEntity;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\CanBeEscapedWhenCastToString;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Coroutine\Mutex;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface as Resolver;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Attributes\Boot;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Attributes\RouteKey;
use Hypervel\Database\Eloquent\Attributes\Scope as LocalScope;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Concerns\HasUniqueStringIds;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Concerns\AsPivot;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\LazyLoadingViolationException;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use Hypervel\Support\Stringable as SupportStringable;
use Hypervel\Support\Traits\ForwardsCalls;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use ReflectionReference;
use RuntimeException;
use Stringable;
use Throwable;
use UnitEnum;

use function array_any;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_first;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace;
use function array_unique;
use function array_values;
use function call_user_func;
use function count;
use function ctype_lower;
use function filter_var;
use function func_get_args;
use function get_class_vars;
use function get_object_vars;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function json_encode;
use function method_exists;
use function preg_replace;
use function property_exists;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use function ucfirst;

/**
 * @implements Arrayable<array<array-key, mixed>>
 * @implements ArrayAccess<string, mixed>
 */
abstract class Model implements Arrayable, ArrayAccess, CanBeEscapedWhenCastToString, HasBroadcastChannel, Jsonable, JsonSerializable, QueueableEntity, Stringable, Transient, UrlRoutable
{
    use Concerns\HasAttributes;
    use Concerns\HasEvents;
    use Concerns\HasGlobalScopes;
    use Concerns\HasRelationships;
    use Concerns\HasTimestamps;
    use Concerns\HasUniqueIds;
    use Concerns\HidesAttributes;
    use Concerns\GuardsAttributes;
    use Concerns\PreventsCircularRecursion;
    use Concerns\TransformsToResource;
    use ForwardsCalls;

    /** @use HasCollection<Collection<array-key, static & self>> */
    use HasCollection;

    /**
     * Context key for storing models that should ignore touch.
     */
    protected const string IGNORE_ON_TOUCH_CONTEXT_KEY = '__database.model.ignore_on_touch';

    /**
     * Context key for suppressing automatic eager loading of relationships.
     */
    protected const string AUTOMATIC_EAGER_LOADING_SUPPRESSED_CONTEXT_KEY = '__database.model.automatic_eager_loading_suppressed';

    /**
     * Context key for storing whether broadcasting is enabled.
     */
    protected const string BROADCASTING_CONTEXT_KEY = '__database.model.broadcasting';

    /**
     * Context key for storing whether events are disabled.
     */
    protected const string EVENTS_DISABLED_CONTEXT_KEY = '__database.model.events_disabled';

    /**
     * Context key for the attribute being checked for existence.
     */
    protected const string EXISTENCE_CHECK_CONTEXT_KEY = '__database.model.existence_check';

    /**
     * Context key for passing a write's changes through the synchronization hook.
     */
    protected const string SYNC_CHANGES_CONTEXT_KEY = '__database.model.sync_changes';

    /**
     * Context key for storing whether mass assignment is unguarded.
     */
    public const string UNGUARDED_CONTEXT_KEY = '__database.model.unguarded';

    /**
     * Context key for the coroutine running a mass assignment guard check, whose attribute lookups are not cached.
     */
    protected const string GUARDING_ATTRIBUTE_CONTEXT_KEY = '__database.model.guarding_attribute';

    /**
     * The methods a class must inherit unchanged for toArray() to guard recursion without calling them.
     */
    protected const array RECURSION_GUARD_METHODS = [
        'withoutRecursion', 'getRecursionCache', 'getRecursiveCallStack', 'setRecursiveCallValue', 'clearRecursiveCallValue',
    ];

    /**
     * The methods a class must inherit unchanged for what its construction changes to be recorded once.
     *
     * These are the methods the constructor's steps and the framework's own initializers call for every
     * model given no attributes. casts() is left out on purpose: its definitions may be reused across instances.
     */
    protected const array CONSTRUCTION_METHODS = [
        '__construct', 'bootIfNotBooted', 'initializeTraits', 'initializeModelAttributes',
        'mergeDefaultAttributes', 'defaults', 'syncOriginal', 'getAttributes',
        'mergeAttributesFromCachedCasts', 'mergeAttributesFromClassCasts', 'mergeAttributesFromAttributeCasts',
        'fill', 'totallyGuarded', 'getFillable', 'getGuarded', 'isUnguarded', 'fillableFromArray',
        'ensureCastsAreStringValues', 'flushCastCaches',
    ];

    /**
     * The model properties that replace Laravel's configuration attributes.
     */
    protected const array UNSUPPORTED_ATTRIBUTES = [
        'Hypervel\Database\Eloquent\Attributes\Table' => '$table, $primaryKey, $keyType, $incrementing, $timestamps and $dateFormat properties',
        'Hypervel\Database\Eloquent\Attributes\Connection' => '$connection property',
        'Hypervel\Database\Eloquent\Attributes\DateFormat' => '$dateFormat property',
        'Hypervel\Database\Eloquent\Attributes\WithoutIncrementing' => '$incrementing property as false',
        'Hypervel\Database\Eloquent\Attributes\WithoutTimestamps' => '$timestamps property as false',
        'Hypervel\Database\Eloquent\Attributes\Fillable' => '$fillable property',
        'Hypervel\Database\Eloquent\Attributes\Guarded' => '$guarded property',
        'Hypervel\Database\Eloquent\Attributes\Unguarded' => '$guarded property as []',
        'Hypervel\Database\Eloquent\Attributes\Hidden' => '$hidden property',
        'Hypervel\Database\Eloquent\Attributes\Visible' => '$visible property',
        'Hypervel\Database\Eloquent\Attributes\Appends' => '$appends property',
        'Hypervel\Database\Eloquent\Attributes\Touches' => '$touches property',
        'Hypervel\Database\Eloquent\Attributes\Refreshes' => '$refreshes property',
    ];

    /**
     * The connection name for the model.
     */
    protected UnitEnum|string|null $connection = null;

    /**
     * The table associated with the model.
     */
    protected ?string $table = null;

    /**
     * The primary key for the model.
     */
    protected ?string $primaryKey = 'id';

    /**
     * The "type" of the primary key ID.
     */
    protected string $keyType = 'int';

    /**
     * Indicates if the IDs are auto-incrementing.
     */
    public bool $incrementing = true;

    /**
     * The relations to eager load on every query.
     *
     * @var array<int, string>
     */
    protected array $with = [];

    /**
     * The relationship counts that should be eager loaded on every query.
     *
     * @var array<int, string>
     */
    protected array $withCount = [];

    /**
     * The attributes that should be refreshed after the model is written.
     *
     * @var list<string>
     */
    protected array $refreshes = [];

    /**
     * Indicates whether lazy loading will be prevented on this model.
     */
    public bool $preventsLazyLoading = false;

    /**
     * The number of models to return for pagination.
     */
    protected int $perPage = 15;

    /**
     * Indicates if the model exists.
     */
    public bool $exists = false;

    /**
     * Indicates if the model was inserted during the object's lifecycle.
     */
    public bool $wasRecentlyCreated = false;

    /**
     * Indicates that the object's string representation should be escaped when __toString is invoked.
     */
    protected bool $escapeWhenCastingToString = false;

    /**
     * Indicates whether the model has been initialized. Initializers must preserve
     * runtime changes when the model is restored from serialization.
     */
    protected bool $modelInitialized = false;

    /**
     * The connection resolver instance.
     */
    protected static ?Resolver $resolver = null;

    /**
     * The event dispatcher instance.
     */
    protected static ?Dispatcher $dispatcher = null;

    /**
     * The coroutine currently booting each model.
     *
     * @var array<class-string<self>, int>
     */
    protected static array $booting = [];

    /**
     * The array of booted models.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $booted = [];

    /**
     * The failure each model's boot ended with.
     *
     * A failed boot may have registered only some of the model's scopes and observers,
     * so the model cannot be used until the worker restarts or boot state is cleared.
     *
     * @var array<class-string<self>, Throwable>
     */
    protected static array $bootFailures = [];

    /**
     * The callbacks that should be executed after the model has booted.
     *
     * @var array<class-string<self>, array<int, Closure>>
     */
    protected static array $bootedCallbacks = [];

    /**
     * The array of trait initializers that will be called on each new instance.
     *
     * @var array<class-string<self>, list<string>>
     */
    protected static array $traitInitializers = [];

    /**
     * The resolved boot and initialize methods for each model.
     *
     * A class's methods cannot change at runtime, so these survive clearing the booted models and
     * flushing static state. A test suite would otherwise scan every model's methods in every test.
     *
     * @var array<class-string<self>, array{boot: list<ReflectionMethod>, initialize: list<string>}>
     */
    protected static array $traitMethods = [];

    /**
     * The array of global scopes on the model.
     *
     * @var array<class-string<self>, array<int|string, Closure|Scope<*>>>
     */
    protected static array $globalScopes = [];

    /**
     * Indicates whether lazy loading should be restricted on all models.
     */
    protected static bool $modelsShouldPreventLazyLoading = false;

    /**
     * Indicates whether relations should be automatically loaded on all models when they are accessed.
     */
    protected static bool $modelsShouldAutomaticallyEagerLoadRelationships = false;

    /**
     * The callback that is responsible for handling lazy loading violations.
     *
     * @var null|(callable(self, string, LazyLoadingViolationException): mixed)
     */
    protected static mixed $lazyLoadingViolationCallback = null;

    /**
     * Indicates if an exception should be thrown instead of silently discarding non-fillable attributes.
     */
    protected static bool $modelsShouldPreventSilentlyDiscardingAttributes = false;

    /**
     * The callback that is responsible for handling discarded attribute violations.
     *
     * @var null|(callable(self, array<int, string>, MassAssignmentException): mixed)
     */
    protected static mixed $discardedAttributeViolationCallback = null;

    // UseEloquentBuilder and CollectedBy replace Laravel's static $builder and $collectionClass.

    /**
     * Cache of resolved custom builder classes per model.
     *
     * @var array<class-string<self>, class-string<Builder<*>>|false>
     */
    protected static array $resolvedBuilderClasses = [];

    /**
     * Cache of whether each model class resolves its connection without overriding the resolution methods.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $resolvesDefaultConnections = [];

    /**
     * Cache of resolved class attributes.
     *
     * A class's attributes cannot change at runtime, so these survive clearing the booted models.
     *
     * @var array<class-string, array<class-string, false|object>>
     */
    protected static array $classAttributes = [];

    /**
     * The property values a new instance of each class holds that differ from its declared defaults, or
     * false when every instance has to run the constructor's own steps.
     *
     * @var array<class-string, array<string, mixed>|false>
     */
    protected static array $initialStates = [];

    /**
     * Whether each class can create stored models by copying a new instance.
     *
     * @var array<class-string, bool>
     */
    protected static array $clonesNewInstances = [];

    /** @var array<class-string, bool> */
    private static array $supportsArrayBatches = [];

    /**
     * Whether only runtime casts need checking before copying a prototype built from recorded state.
     *
     * @var array<class-string, bool>
     */
    private static array $verifiedPrototypes = [];

    /**
     * Whether each class sets a stored row and its connection with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultRowHydration = [];

    /**
     * Whether each class fires model events with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultEventFiring = [];

    /**
     * Whether each class merges casts into a new instance and fills it with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultInstanceSetup = [];

    /**
     * Whether each class reads the changes an update stores with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultUpdateChanges = [];

    /**
     * Whether each class touches its owners with the framework's own method.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultOwnerTouching = [];

    /**
     * The table name each class's own name gives.
     *
     * @var array<class-string, string>
     */
    protected static array $derivedTables = [];

    /** @var array<class-string, string> */
    private static array $snakeModelNames = [];

    /**
     * Whether each class guards recursion with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultRecursionGuards = [];

    /**
     * Whether each class guards recursion and converts its relations with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultRelationSerialization = [];

    /**
     * Whether each class inherits the methods a collection of its models does without when it converts them together.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultCollectionSerialization = [];

    /**
     * Whether each class declares its own key type or incrementing setting.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $explicitPrimaryKeySettings = [];

    /**
     * Cache of whether methods are attributed local scopes.
     *
     * @var array<string, bool>
     */
    protected static array $scopeMethodAttributes = [];

    /**
     * Cache of whether methods are callable legacy local scopes.
     *
     * @var array<string, bool>
     */
    protected static array $legacyScopeMethods = [];

    /**
     * Cache of soft deletable models.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $isSoftDeletable;

    /**
     * Cache of prunable models.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $isPrunable;

    /**
     * Cache of mass prunable models.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $isMassPrunable;

    /**
     * The name of the "created at" column.
     */
    public const ?string CREATED_AT = 'created_at';

    /**
     * The name of the "updated at" column.
     */
    public const ?string UPDATED_AT = 'updated_at';

    /**
     * Create a new Eloquent model instance.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        $class = static::class;
        $state = static::$initialStates[$class] ?? null;

        // Unlike Laravel, a class whose construction gives every instance the same result records what
        // the steps below change after booting and assigns that snapshot to later instances.
        if (is_array($state)) {
            $this->applyInitialState($state);

            if ($attributes !== []) {
                $this->fill($attributes);
            }

            return;
        }

        // The instance that boots its class is handed to the boot events, which can change it, so the
        // record is taken from a later one. Settle eligibility before the snapshot because
        // get_object_vars() would run property hooks.
        $before = null;

        if ($state === null && isset(static::$booted[$class]) && ! isset(static::$booting[$class])) {
            if (static::canRecordInitialState()) {
                $before = get_object_vars($this);
            } else {
                static::$initialStates[$class] = false;
            }
        }

        $this->bootIfNotBooted();

        $this->initializeTraits();

        $this->initializeModelAttributes();

        $this->modelInitialized = true;

        $this->mergeDefaultAttributes();

        $this->syncOriginal();

        // Taken before the given attributes are filled in, so they are not part of the record.
        if ($before !== null) {
            static::$initialStates[$class] = $this->initialStateSince($before);
        }

        $this->fill($attributes);
    }

    /**
     * Assign the property values recorded for the class.
     *
     * Kept out of the constructor's body: static analysis reads that body for the properties it writes,
     * and a write to a name it cannot read counts as a write to every property.
     *
     * @param array<string, mixed> $state
     */
    private function applyInitialState(array $state): void
    {
        foreach ($state as $property => $value) {
            $this->{$property} = $value;
        }
    }

    /**
     * Get the property values construction changed, or false when the class cannot have them recorded.
     *
     * @param array<string, mixed> $before
     * @return array<string, mixed>|false
     */
    private function initialStateSince(array $before): array|false
    {
        $state = get_object_vars($this);

        foreach ($state as $property => $value) {
            if (array_key_exists($property, $before) && $before[$property] === $value) {
                unset($state[$property]);
            }
        }

        return static::holdsOnlyValues($state) ? $state : false;
    }

    /**
     * Check if the model needs to be booted and if so, do it.
     *
     * @throws LogicException
     * @throws RuntimeException
     */
    protected function bootIfNotBooted(): void
    {
        $class = static::class;

        if (isset(static::$booted[$class]) && ! isset(static::$booting[$class])) {
            return;
        }

        $coroutineId = Coroutine::id();

        if ((static::$booting[$class] ?? null) === $coroutineId) {
            if (isset(static::$booted[$class])) {
                return;
            }

            throw new LogicException(
                'The [' . __METHOD__ . '] method may not be called on model [' . $class . '] while it is being booted.'
            );
        }

        static::ensureBootHasNotFailed();

        $mutexKey = 'database.model.booting.' . $class;
        $locked = false;

        if ($coroutineId >= 0) {
            if (! Mutex::lock($mutexKey)) {
                throw new RuntimeException("Unable to acquire the model boot lock for [{$class}].");
            }

            $locked = true;
        }

        try {
            // A sibling may have completed publication while this coroutine waited.
            if (isset(static::$booted[$class])) {
                return;
            }

            // A sibling's boot may have failed while this coroutine waited.
            static::ensureBootHasNotFailed();

            static::$booting[$class] = $coroutineId;

            try {
                $this->fireModelEvent('booting', false);

                static::booting();
                static::boot();

                static::$booted[$class] = true;

                static::booted();

                static::$bootedCallbacks[$class] ??= [];

                foreach (static::$bootedCallbacks[$class] as $callback) {
                    $callback();
                }

                $this->fireModelEvent('booted', false);
            } catch (Throwable $exception) {
                // What the boot registered cannot be undone, so it can be neither kept nor run again.
                unset(static::$booted[$class]);

                // The owner's cancellation belongs to the owner. Later callers see an ordinary failure.
                static::$bootFailures[$class] = Coroutine::causedByCancellation($exception)
                    ? new ForeignCancellationException('The coroutine booting the model was canceled.', previous: $exception)
                    : $exception;

                throw $exception;
            }
        } finally {
            if ((static::$booting[$class] ?? null) === $coroutineId) {
                unset(static::$booting[$class]);
            }

            if ($locked) {
                Mutex::unlock($mutexKey);
            }
        }
    }

    /**
     * Ensure an earlier boot of the model did not fail.
     *
     * @throws RuntimeException
     */
    protected static function ensureBootHasNotFailed(): void
    {
        if (isset(static::$bootFailures[static::class])) {
            throw new RuntimeException(
                'Model [' . static::class . '] failed to boot.',
                previous: static::$bootFailures[static::class],
            );
        }
    }

    /**
     * Perform any actions required before the model boots.
     */
    protected static function booting(): void
    {
    }

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        static::bootTraits();
    }

    /**
     * Boot all of the bootable traits on the model.
     */
    protected static function bootTraits(): void
    {
        $class = static::class;

        $methods = static::$traitMethods[$class] ??= static::resolveTraitMethods();

        static::$traitInitializers[$class] = $methods['initialize'];

        foreach ($methods['boot'] as $method) {
            $method->invoke(null);
        }
    }

    /**
     * Resolve the boot and initialize methods of the model's traits.
     *
     * @return array{boot: list<ReflectionMethod>, initialize: list<string>}
     */
    protected static function resolveTraitMethods(): array
    {
        $class = static::class;
        $reflection = new ReflectionClass($class);
        $uses = class_uses_recursive($class);
        static::ensureSupportedModelConfiguration($reflection, $uses);

        $conventionalBootMethods = array_flip(array_map(static fn ($trait) => 'boot' . class_basename($trait), $uses));
        $conventionalInitMethods = array_flip(array_map(static fn ($trait) => 'initialize' . class_basename($trait), $uses));

        $boot = [];
        $initialize = [];

        foreach ($reflection->getMethods() as $method) {
            $name = $method->getName();

            if (($method->isStatic() && isset($conventionalBootMethods[$name]))
                || $method->getAttributes(Boot::class) !== []) {
                $boot[] = $method;
            }

            if (isset($conventionalInitMethods[$name])
                || $method->getAttributes(Initialize::class) !== []) {
                if ($method->isPrivate()) {
                    throw new LogicException("Model initializer [{$class}::{$name}] must be protected or public.");
                }

                $initialize[] = $name;
            }
        }

        return ['boot' => $boot, 'initialize' => $initialize];
    }

    /**
     * Reject settings PHP would otherwise silently ignore, including those inherited from traits.
     *
     * @param ReflectionClass<static> $model
     * @param array<string, trait-string> $traits
     */
    protected static function ensureSupportedModelConfiguration(ReflectionClass $model, array $traits): void
    {
        $declarations = [$model];

        for ($parent = $model->getParentClass(); $parent && $parent->name !== self::class; $parent = $parent->getParentClass()) {
            $declarations[] = $parent;
        }

        foreach ($traits as $trait) {
            $declarations[] = new ReflectionClass($trait);
        }

        foreach ($declarations as $declaration) {
            foreach ($declaration->getAttributes() as $attribute) {
                $name = $attribute->getName();

                if (isset(self::UNSUPPORTED_ATTRIBUTES[$name])) {
                    throw new LogicException(sprintf(
                        "The #[%s] attribute on [%s] is not supported in Hypervel. Declare the model's %s instead.",
                        class_basename($name),
                        $declaration->name,
                        self::UNSUPPORTED_ATTRIBUTES[$name],
                    ));
                }
            }
        }

        $replacements = [
            'builder' => '#[UseEloquentBuilder] or override newEloquentBuilder()',
            'collectionClass' => '#[CollectedBy] or override newCollection()',
        ];

        foreach ($replacements as $name => $replacement) {
            if ($model->hasProperty($name) && ($property = $model->getProperty($name))->isStatic()) {
                throw new LogicException("The \${$name} property on [{$property->class}] is not supported in Hypervel. Use {$replacement} instead.");
            }
        }
    }

    /**
     * Initialize any initializable traits on the model.
     */
    protected function initializeTraits(): void
    {
        foreach (static::$traitInitializers[static::class] as $method) {
            $this->{$method}();
        }
    }

    /**
     * Initialize model attributes after the trait initializers and before defaults and fill.
     */
    public function initializeModelAttributes(): void
    {
    }

    /**
     * Perform any actions required after the model boots.
     */
    protected static function booted(): void
    {
    }

    /**
     * Register a closure to be executed after the model has booted.
     */
    protected static function whenBooted(Closure $callback): void
    {
        static::$bootedCallbacks[static::class] ??= [];

        static::$bootedCallbacks[static::class][] = $callback;
    }

    /**
     * Clear the list of booted models so they will be re-booted.
     *
     * Clears worker-wide boot state, boot callbacks, and global scopes;
     * concurrent coroutines mid-query may observe inconsistent model state.
     */
    #[BootOrTestsOnly]
    public static function clearBootedModels(): void
    {
        static::$booting = [];
        static::$booted = [];
        static::$bootFailures = [];
        static::$bootedCallbacks = [];
        static::$initialStates = [];
        static::$clonesNewInstances = [];
        self::$supportsArrayBatches = [];
        self::$verifiedPrototypes = [];
        static::$serializationPlans = [];
        static::$explicitPrimaryKeySettings = [];
        self::flushScopeCaches();

        static::$globalScopes = [];
    }

    /**
     * Disables relationship model touching for the current class during given callback scope.
     */
    public static function withoutTouching(callable $callback): void
    {
        static::withoutTouchingOn([static::class], $callback);
    }

    /**
     * Disables relationship model touching for the given model classes during given callback scope.
     *
     * @param array<int, class-string<self>> $models
     */
    public static function withoutTouchingOn(array $models, callable $callback): void
    {
        /** @var list<class-string<self>> $previous */
        $previous = CoroutineContext::get(self::IGNORE_ON_TOUCH_CONTEXT_KEY, []);
        CoroutineContext::set(self::IGNORE_ON_TOUCH_CONTEXT_KEY, array_merge($previous, $models));

        try {
            $callback();
        } finally {
            CoroutineContext::set(self::IGNORE_ON_TOUCH_CONTEXT_KEY, $previous);
        }
    }

    /**
     * Determine if the given model is ignoring touches.
     *
     * @param null|class-string<self> $class
     */
    public static function isIgnoringTouch(?string $class = null): bool
    {
        $class = $class ?: static::class;

        if ($class::UPDATED_AT === null || $class::UPDATED_AT === '') {
            return true;
        }

        if (! get_class_vars($class)['timestamps']) {
            return true;
        }

        /** @var array<int, class-string<self>> $ignoreOnTouch */
        $ignoreOnTouch = CoroutineContext::get(self::IGNORE_ON_TOUCH_CONTEXT_KEY, []);

        // Keep this loop to avoid an extra callback per class.
        foreach ($ignoreOnTouch as $ignoredClass) {
            if ($class === $ignoredClass || is_subclass_of($class, $ignoredClass)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indicate that models should prevent lazy loading and silently discarding attributes.
     *
     * Toggles worker-wide strict-mode flags that apply to every model
     * operation across all coroutines.
     */
    #[BootOnly]
    public static function shouldBeStrict(bool $shouldBeStrict = true): void
    {
        static::preventLazyLoading($shouldBeStrict);
        static::preventSilentlyDiscardingAttributes($shouldBeStrict);
    }

    /**
     * Prevent model relationships from being lazy loaded.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every relationship access across all coroutines.
     */
    #[BootOnly]
    public static function preventLazyLoading(bool $value = true): void
    {
        static::$modelsShouldPreventLazyLoading = $value;
    }

    /**
     * Determine if model relationships should be automatically eager loaded when accessed.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every relationship access across all coroutines.
     */
    #[BootOnly]
    public static function automaticallyEagerLoadRelationships(bool $value = true): void
    {
        static::$modelsShouldAutomaticallyEagerLoadRelationships = $value;
    }

    /**
     * Execute a callback without automatically eager loading relationships for the models it retrieves or makes.
     *
     * Uses Context, so concurrent coroutines keep the boot setting.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withoutAutomaticallyEagerLoadingRelationships(callable $callback): mixed
    {
        $wasSuppressed = CoroutineContext::get(self::AUTOMATIC_EAGER_LOADING_SUPPRESSED_CONTEXT_KEY, false);

        CoroutineContext::set(self::AUTOMATIC_EAGER_LOADING_SUPPRESSED_CONTEXT_KEY, true);

        try {
            return $callback();
        } finally {
            CoroutineContext::set(self::AUTOMATIC_EAGER_LOADING_SUPPRESSED_CONTEXT_KEY, $wasSuppressed);
        }
    }

    /**
     * Register a callback that is responsible for handling lazy loading violations.
     *
     * The callback persists in a static property for the worker lifetime and
     * runs on every lazy-loading violation across all coroutines.
     *
     * @param null|(callable(self, string, LazyLoadingViolationException): mixed) $callback
     */
    #[BootOnly]
    public static function handleLazyLoadingViolationUsing(?callable $callback): void
    {
        static::$lazyLoadingViolationCallback = $callback;
    }

    /**
     * Prevent non-fillable attributes from being silently discarded.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every mass assignment across all coroutines.
     */
    #[BootOnly]
    public static function preventSilentlyDiscardingAttributes(bool $value = true): void
    {
        static::$modelsShouldPreventSilentlyDiscardingAttributes = $value;
    }

    /**
     * Register a callback that is responsible for handling discarded attribute violations.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every discarded-attribute violation across all
     * coroutines.
     *
     * @param null|(callable(self, array<int, string>, MassAssignmentException): mixed) $callback
     */
    #[BootOnly]
    public static function handleDiscardedAttributeViolationUsing(?callable $callback): void
    {
        static::$discardedAttributeViolationCallback = $callback;
    }

    /**
     * Prevent accessing missing attributes on retrieved models.
     *
     * @throws RuntimeException Always - reading a missing attribute on a retrieved model always throws in Hypervel
     */
    #[Unsupported('Reading a missing attribute on a retrieved model always throws.')]
    public static function preventAccessingMissingAttributes(bool $value = true): never
    {
        throw new RuntimeException(
            'Model::preventAccessingMissingAttributes() is not supported in Hypervel. '
            . 'Reading a missing attribute on a retrieved model always throws, so remove this call.'
        );
    }

    /**
     * Register a callback for missing attribute violations.
     *
     * @throws RuntimeException Always - report missing attributes from the exception handler
     */
    #[Unsupported('Report MissingAttributeException from the exception handler instead.')]
    public static function handleMissingAttributeViolationUsing(?callable $callback): never
    {
        throw new RuntimeException(
            'Model::handleMissingAttributeViolationUsing() is not supported in Hypervel. '
            . 'Reading a missing attribute on a retrieved model always throws a MissingAttributeException. '
            . 'Report it from the exception handler instead.'
        );
    }

    /**
     * Execute a callback without broadcasting any model events for all model types.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withoutBroadcasting(callable $callback): mixed
    {
        $wasBroadcasting = CoroutineContext::get(self::BROADCASTING_CONTEXT_KEY, true);

        CoroutineContext::set(self::BROADCASTING_CONTEXT_KEY, false);

        try {
            return $callback();
        } finally {
            CoroutineContext::set(self::BROADCASTING_CONTEXT_KEY, $wasBroadcasting);
        }
    }

    /**
     * Determine if broadcasting is currently enabled.
     */
    public static function isBroadcasting(): bool
    {
        return (bool) CoroutineContext::get(self::BROADCASTING_CONTEXT_KEY, true);
    }

    /**
     * Fill the model with an array of attributes.
     *
     * @param array<array-key, mixed> $attributes
     * @return $this
     *
     * @throws MassAssignmentException
     */
    public function fill(array $attributes): static
    {
        $totallyGuarded = $this->totallyGuarded();

        $fillable = $this->fillableFromArray($attributes);

        foreach ($fillable as $key => $value) {
            $key = (string) $key;

            // The developers may choose to place some attributes in the "fillable" array
            // which means only those attributes may be set through mass assignment to
            // the model, and all others will just get ignored for security reasons.
            if ($this->isFillable($key)) {
                $this->setAttribute($key, $value);
            } elseif ($totallyGuarded || static::preventsSilentlyDiscardingAttributes()) {
                $exception = new MassAssignmentException(sprintf(
                    'Add [%s] to fillable property to allow mass assignment on [%s].',
                    $key,
                    $this::class
                ));

                if (isset(static::$discardedAttributeViolationCallback)) {
                    call_user_func(static::$discardedAttributeViolationCallback, $this, [$key], $exception);
                } else {
                    throw $exception;
                }
            }
        }

        if (count($attributes) !== count($fillable)
            && static::preventsSilentlyDiscardingAttributes()) {
            $keys = array_map(strval(...), array_diff(array_keys($attributes), array_keys($fillable)));

            $exception = new MassAssignmentException(sprintf(
                'Add fillable property [%s] to allow mass assignment on [%s].',
                implode(', ', $keys),
                $this::class
            ));

            if (isset(static::$discardedAttributeViolationCallback)) {
                call_user_func(static::$discardedAttributeViolationCallback, $this, $keys, $exception);
            } else {
                throw $exception;
            }
        }

        return $this;
    }

    /**
     * Fill the model with an array of attributes. Force mass assignment.
     *
     * @param array<array-key, mixed> $attributes
     * @return $this
     */
    public function forceFill(array $attributes): static
    {
        return static::unguarded(fn () => $this->fill($attributes));
    }

    /**
     * Qualify the given column name by the model's table.
     */
    public function qualifyColumn(string $column): string
    {
        if (str_contains($column, '.')) {
            return $column;
        }

        return $this->getTable() . '.' . $column;
    }

    /**
     * Qualify the given columns with the model's table.
     *
     * @param array<int, string> $columns
     * @return array<int, string>
     */
    public function qualifyColumns(array $columns): array
    {
        return (new BaseCollection($columns))
            ->map(fn ($column) => $this->qualifyColumn($column))
            ->all();
    }

    /**
     * Create a new instance of the given model.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function newInstance(array $attributes = [], bool $exists = false): static
    {
        // This method just provides a convenient way for us to generate fresh model
        // instances of this current model. It is particularly useful during the
        // hydration of new objects via the Eloquent query builder instances.
        $model = new static;

        $model->exists = $exists;

        $model->setConnection(
            $this->getConnectionName()
        );

        $model->setTable($this->getTable());

        // Unlike Laravel, casts the new model already has are not merged into it and an empty array is not
        // filled, for a class that inherits the methods those calls run: neither would change the model.
        $defaultSetup = static::$defaultInstanceSetup[static::class] ??= static::inheritsModelMethods([
            'mergeCasts', 'ensureCastsAreStringValues', 'flushCastCaches', 'fill', 'totallyGuarded',
            'getFillable', 'getGuarded', 'isUnguarded', 'fillableFromArray',
        ]);

        if (! $defaultSetup || $this->casts !== $model->casts) {
            $model->mergeCasts($this->casts);
        }

        if (! $defaultSetup || $attributes !== []) {
            $model->fill($attributes);
        }

        return $model;
    }

    /**
     * Prepare one model for the batch when no row needs its own instance.
     *
     * @internal
     *
     * @param array<int, array<array-key, mixed>> $rows
     */
    public function newArrayBatch(array $rows, ?string $connection): ?ArrayBatch
    {
        $class = static::class;

        // Discovering accessors can read the current row. Let the first real model compile the plan.
        $plan = static::$serializationPlans[$class] ?? false;

        if (! $plan || ! $plan->inheritsAttributesToArray || ! $plan->comparesCastProperties || $plan->mutated !== []
            || $plan->timestamps === null || ! $plan->sharesDateFormats || ! $plan->inheritsConnectionName) {
            return null;
        }

        if (! (self::$supportsArrayBatches[$class] ??= static::canCloneNewInstances()
            && static::canRecordInitialState() && static::inheritsModelMethods([
                ...self::RECURSION_GUARD_METHODS, 'newCollection', 'resolveCollectionFromAttribute', 'setRawAttributes',
                'setConnection', 'setTable', 'getTable', 'mergeCasts', 'ignoresModelEvent', 'toArray', 'relationsToArray',
                'getArrayableRelations', 'setRelation', '__get', 'getAttribute', 'readsAttributeDirectly', 'serializeStoredDate',
            ])) || (static::$resolvedCollectionClasses[$class] ?? null) !== Collection::class
            || Model::isAutomaticallyEagerLoadingRelationships()) {
            return null;
        }

        $prototype = $this->newInstance([], true);

        if (! $prototype->ignoresModelEvent('retrieved') || $prototype->appends !== [] || $prototype->relations !== []) {
            return null;
        }

        $prototype->setConnection($connection ?? $this->getConnectionName());

        if ($plan->casts !== ($casts = $prototype->getCasts())) {
            $plan = $plan->forCasts($casts);
        }

        return $plan->remainingCasts === [] ? new ArrayBatch($prototype, $plan, $rows) : null;
    }

    /**
     * Determine whether a stored key can be read without a model's property or attribute hooks.
     *
     * @internal
     */
    public function canReadArrayKey(string $key): bool
    {
        return ! property_exists($this, $key)
            && (static::$directAttributes[static::class][$key] ?? $this->readsAttributeDirectly($key));
    }

    /**
     * Create a new model instance that is existing.
     *
     * @param array<array-key, mixed>|object $attributes
     */
    public function newFromBuilder(array|object $attributes = [], UnitEnum|string|null $connection = null): static
    {
        $model = $this->newInstance([], true);

        $model->setRawAttributes((array) $attributes, true);

        $model->setConnection($connection ?? $this->getConnectionName());

        $model->fireModelEvent('retrieved', false);

        return $model;
    }

    /**
     * Begin querying the model on a given connection.
     *
     * @return Builder<static>
     */
    public static function on(UnitEnum|string|null $connection = null): Builder
    {
        // First we will just create a fresh instance of this model, and then we can set the
        // connection on the model so that it is used for the queries we execute, as well
        // as being set on every relation we retrieve without a custom connection name.
        return (new static)->setConnection($connection)->newQuery();
    }

    /**
     * Begin querying the model on the write connection.
     *
     * @return Builder<static>
     */
    public static function onWriteConnection(): Builder
    {
        return static::query()->useWritePdo();
    }

    /**
     * Get all of the models from the database.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return Collection<int, static>
     */
    public static function all(array|string $columns = ['*']): Collection
    {
        return static::query()->get(
            is_array($columns) ? $columns : func_get_args()
        );
    }

    /**
     * Begin querying a model with eager loading.
     *
     * @param array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string $relations
     * @return Builder<static>
     */
    public static function with(array|string $relations): Builder
    {
        return static::query()->with(Builder::eagerLoadArguments(func_get_args()));
    }

    /**
     * Eager load relations on the model.
     *
     * @param array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string $relations
     * @return $this
     */
    public function load(array|string $relations): static
    {
        $query = $this->newQueryWithoutRelationships()->with(Builder::eagerLoadArguments(func_get_args()));

        $query->eagerLoadRelations([$this]);

        return $this;
    }

    /**
     * Eager load relationships on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorph(string $relation, array $relations): static
    {
        if (! $this->{$relation}) {
            return $this;
        }

        $model = $this->{$relation};

        $model->load($relations[$model::class] ?? $relations[$model->getMorphClass()] ?? []);

        return $this;
    }

    /**
     * Eager load relations on the model if they are not already eager loaded.
     *
     * @param array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadMissing(array|string $relations): static
    {
        $this->newCollection([$this])->loadMissing(Builder::eagerLoadArguments(func_get_args()));

        return $this;
    }

    /**
     * Eager load relation's column aggregations on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadAggregate(array|string $relations, Expression|string $column, ?string $function = null): static
    {
        $this->newCollection([$this])->loadAggregate($relations, $column, $function);

        return $this;
    }

    /**
     * Eager load relation counts on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadCount(array|string $relations): static
    {
        return $this->loadAggregate(Builder::eagerLoadArguments(func_get_args()), '*', 'count');
    }

    /**
     * Eager load relation max column values on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadMax(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'max');
    }

    /**
     * Eager load relation min column values on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadMin(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'min');
    }

    /**
     * Eager load relation's column summations on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadSum(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'sum');
    }

    /**
     * Eager load relation average column values on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadAvg(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'avg');
    }

    /**
     * Eager load related model existence values on the model.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relations
     * @return $this
     */
    public function loadExists(array|string $relations): static
    {
        return $this->loadAggregate($relations, '*', 'exists');
    }

    /**
     * Eager load relationship column aggregation on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorphAggregate(string $relation, array $relations, Expression|string $column, ?string $function = null): static
    {
        if (! $this->{$relation}) {
            return $this;
        }

        $model = $this->{$relation};

        $model->loadAggregate($relations[$model::class] ?? $relations[$model->getMorphClass()] ?? [], $column, $function);

        return $this;
    }

    /**
     * Eager load relationship counts on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorphCount(string $relation, array $relations): static
    {
        return $this->loadMorphAggregate($relation, $relations, '*', 'count');
    }

    /**
     * Eager load relationship max column values on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorphMax(string $relation, array $relations, Expression|string $column): static
    {
        return $this->loadMorphAggregate($relation, $relations, $column, 'max');
    }

    /**
     * Eager load relationship min column values on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorphMin(string $relation, array $relations, Expression|string $column): static
    {
        return $this->loadMorphAggregate($relation, $relations, $column, 'min');
    }

    /**
     * Eager load relationship column summations on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorphSum(string $relation, array $relations, Expression|string $column): static
    {
        return $this->loadMorphAggregate($relation, $relations, $column, 'sum');
    }

    /**
     * Eager load relationship average column values on the polymorphic relation of a model.
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @return $this
     */
    public function loadMorphAvg(string $relation, array $relations, Expression|string $column): static
    {
        return $this->loadMorphAggregate($relation, $relations, $column, 'avg');
    }

    /**
     * Increment a column's value by a given amount.
     *
     * @param array<array-key, mixed> $extra
     */
    protected function increment(string $column, mixed $amount = 1, array $extra = []): int|false
    {
        return $this->incrementOrDecrement($column, $amount, $extra, 'increment');
    }

    /**
     * Decrement a column's value by a given amount.
     *
     * @param array<array-key, mixed> $extra
     */
    protected function decrement(string $column, mixed $amount = 1, array $extra = []): int|false
    {
        return $this->incrementOrDecrement($column, $amount, $extra, 'decrement');
    }

    /**
     * Run the increment or decrement method on the model.
     *
     * @param array<array-key, mixed> $extra
     */
    protected function incrementOrDecrement(string $column, mixed $amount, array $extra, string $method): int|false
    {
        if (! $this->exists) {
            return $this->newQueryWithoutRelationships()->{$method}($column, $amount, $extra);
        }

        if (! array_key_exists($column, $this->attributes)) {
            throw new MissingAttributeException($this, $column);
        }

        // SQL leaves a null counter null, even when an accessor or cast presents it as zero.
        if ($this->attributes[$column] !== null) {
            $this->{$column} = $this->isClassDeviable($column)
                ? $this->deviateClassCastableAttribute($method, $column, $amount)
                : $this->{$column} + ($method === 'increment' ? $amount : $amount * -1);
        }

        $this->forceFill($extra);

        $extra = array_replace($extra, array_intersect_key($this->getAttributes(), $extra));

        // The statement stores these values even if an updating listener changes them, so compare them now.
        $extraChanges = $this->getDirtyFromAttributes($extra);

        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->isClassDeviable($column)) {
            $amount = (clone $this)->setAttribute($column, $amount)->getAttributeFromArray($column);
        }

        return tap($this->setKeysForSaveQuery($this->newQueryWithoutScopes())->{$method}(
            $column,
            $amount,
            $this->prepareBinaryAttributesForDatabase($extra)
        ), function () use ($column, $extra, $extraChanges): void {
            if ($this->refreshes !== []) {
                // Refreshing drops the cast cache, so keep in-place edits made by updating listeners.
                $this->mergeAttributesFromCachedCasts();

                // The statement applies the extra values after the increment, so they win.
                $this->refreshSavedAttributes($extra + [$column => $this->attributes[$column]]);
            }

            $this->syncIncrementedChanges($extra, $extraChanges);

            $this->fireModelEvent('updated', false);

            $this->syncIncrementedOriginals([$column], $extra);
        });
    }

    /**
     * Update the model in the database.
     *
     * @param array<array-key, mixed> $attributes
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        if (! $this->exists) {
            return false;
        }

        return $this->fill($attributes)->save($options);
    }

    /**
     * Update the model in the database within a transaction.
     *
     * @param array<array-key, mixed> $attributes
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     *
     * @throws Throwable
     */
    public function updateOrFail(array $attributes = [], array $options = []): bool
    {
        if (! $this->exists) {
            return false;
        }

        return $this->fill($attributes)->saveOrFail($options);
    }

    /**
     * Update the model in the database without raising any events.
     *
     * @param array<array-key, mixed> $attributes
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    public function updateQuietly(array $attributes = [], array $options = []): bool
    {
        if (! $this->exists) {
            return false;
        }

        return $this->fill($attributes)->saveQuietly($options);
    }

    /**
     * Increment a column's value by a given amount without raising any events.
     *
     * @param array<array-key, mixed> $extra
     */
    protected function incrementQuietly(string $column, float|int $amount = 1, array $extra = []): int
    {
        // @phpstan-ignore return.type (disabled model events cannot cancel the update)
        return static::withoutEvents(
            fn () => $this->incrementOrDecrement($column, $amount, $extra, 'increment')
        );
    }

    /**
     * Decrement a column's value by a given amount without raising any events.
     *
     * @param array<array-key, mixed> $extra
     */
    protected function decrementQuietly(string $column, float|int $amount = 1, array $extra = []): int
    {
        // @phpstan-ignore return.type (disabled model events cannot cancel the update)
        return static::withoutEvents(
            fn () => $this->incrementOrDecrement($column, $amount, $extra, 'decrement')
        );
    }

    /**
     * Increment each given column's value by the given amounts.
     *
     * @param array<string, float|int> $columns
     * @param array<array-key, mixed> $extra
     */
    protected function incrementEach(array $columns, array $extra = []): int|false
    {
        return $this->incrementOrDecrementEach($columns, $extra, 'incrementEach');
    }

    /**
     * Decrement each given column's value by the given amounts.
     *
     * @param array<string, float|int> $columns
     * @param array<array-key, mixed> $extra
     */
    protected function decrementEach(array $columns, array $extra = []): int|false
    {
        return $this->incrementOrDecrementEach($columns, $extra, 'decrementEach');
    }

    /**
     * Increment each given column's value by the given amounts without raising any events.
     *
     * @param array<string, float|int> $columns
     * @param array<array-key, mixed> $extra
     */
    protected function incrementEachQuietly(array $columns, array $extra = []): int
    {
        // @phpstan-ignore return.type (disabled model events cannot cancel the update)
        return static::withoutEvents(
            fn () => $this->incrementOrDecrementEach($columns, $extra, 'incrementEach')
        );
    }

    /**
     * Decrement each given column's value by the given amounts without raising any events.
     *
     * @param array<string, float|int> $columns
     * @param array<array-key, mixed> $extra
     */
    protected function decrementEachQuietly(array $columns, array $extra = []): int
    {
        // @phpstan-ignore return.type (disabled model events cannot cancel the update)
        return static::withoutEvents(
            fn () => $this->incrementOrDecrementEach($columns, $extra, 'decrementEach')
        );
    }

    /**
     * Run the incrementEach or decrementEach method on the model.
     *
     * @param array<string, float|int> $columns
     * @param array<array-key, mixed> $extra
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): int|false
    {
        if (! $this->exists) {
            return $this->newQueryWithoutRelationships()->{$method}($columns, $extra);
        }

        foreach ($columns as $column => $amount) {
            if (! array_key_exists($column, $this->attributes)) {
                throw new MissingAttributeException($this, $column);
            }
        }

        $isIncrement = $method === 'incrementEach';
        $singleMethod = $isIncrement ? 'increment' : 'decrement';

        foreach ($columns as $column => $amount) {
            if ($this->attributes[$column] !== null) {
                $this->{$column} = $this->isClassDeviable($column)
                    ? $this->deviateClassCastableAttribute($singleMethod, $column, $amount)
                    : $this->{$column} + ($isIncrement ? $amount : $amount * -1);
            }
        }

        $this->forceFill($extra);

        $extra = array_replace($extra, array_intersect_key($this->getAttributes(), $extra));

        // The statement stores these values even if an updating listener changes them, so compare them now.
        $extraChanges = $this->getDirtyFromAttributes($extra);

        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        $dbColumns = $columns;

        foreach ($dbColumns as $column => $amount) {
            if ($this->isClassDeviable($column)) {
                $dbColumns[$column] = (clone $this)
                    ->setAttribute($column, $amount)
                    ->getAttributeFromArray($column);
            }
        }

        return tap(
            $this->setKeysForSaveQuery($this->newQueryWithoutScopes())
                ->{$method}($dbColumns, $this->prepareBinaryAttributesForDatabase($extra)),
            function () use ($columns, $extra, $extraChanges): void {
                if ($this->refreshes !== []) {
                    // Refreshing drops the cast cache, so keep in-place edits made by updating listeners.
                    $this->mergeAttributesFromCachedCasts();

                    // The statement applies the extra values after the increments, so they win.
                    $this->refreshSavedAttributes($extra + array_intersect_key($this->attributes, $columns));
                }

                $this->syncIncrementedChanges($extra, $extraChanges);

                $this->fireModelEvent('updated', false);

                $this->syncIncrementedOriginals(array_keys($columns), $extra);
            }
        );
    }

    /**
     * Sync changes using the extra values an increment stored.
     *
     * @param array<array-key, mixed> $extra
     * @param array<array-key, mixed> $extraChanges
     */
    private function syncIncrementedChanges(array $extra, array $extraChanges): void
    {
        $stored = array_diff_key($extra, array_flip($this->refreshes));

        // Reuse the written values without running cached setters again; database-refreshed values win.
        $this->syncChangesFrom(
            $this->getDirtyFromAttributes(array_diff_key($this->attributes, $stored))
            + array_intersect_key($extraChanges, $stored)
        );
    }

    /**
     * Sync the original attributes with the values an increment stored.
     *
     * @param list<string> $columns
     * @param array<array-key, mixed> $extra
     */
    private function syncIncrementedOriginals(array $columns, array $extra): void
    {
        // Refreshed values came from the database, so a later save must not write them back.
        $this->syncOriginalAttributes([...$columns, ...$this->refreshes]);

        // The row holds the supplied extra values, so they are no longer pending. A value an
        // updating listener changed afterwards stays dirty, and database-refreshed values win.
        foreach ($extra as $key => $value) {
            if (! in_array((string) $key, $this->refreshes, true)) {
                $this->original[$key] = $value;
            }
        }
    }

    /**
     * Save the model and all of its relationships.
     */
    public function push(): bool
    {
        return $this->withoutRecursion(function () {
            if (! $this->save()) {
                return false;
            }

            // To sync all of the relationships to the database, we will simply spin through
            // the relationships and save each model via this "push" method, which allows
            // us to recurse into all of these nested relations for the model instance.
            foreach ($this->relations as $models) {
                $models = $models instanceof Collection
                    ? $models->all()
                    : [$models];

                foreach (array_filter($models) as $model) {
                    if (! $model->push()) {
                        return false;
                    }
                }
            }

            return true;
        }, true);
    }

    /**
     * Save the model and all of its relationships without raising any events to the parent model.
     */
    public function pushQuietly(): bool
    {
        return static::withoutEvents(fn () => $this->push());
    }

    /**
     * Save the model to the database without raising any events.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    public function saveQuietly(array $options = []): bool
    {
        return static::withoutEvents(fn () => $this->save($options));
    }

    /**
     * Save the model to the database.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    public function save(array $options = []): bool
    {
        $this->mergeAttributesFromCachedCasts();

        $query = $this->newModelQuery();

        // If the "saving" event returns false we'll bail out of the save and return
        // false, indicating that the save failed. This provides a chance for any
        // listeners to cancel save operations if validations fail or whatever.
        if ($this->fireModelEvent('saving') === false) {
            return false;
        }

        // If the model already exists in the database we can just update our record
        // that is already in this database using the current IDs in this "where"
        // clause to only update this model. Otherwise, we'll just insert them.
        if ($this->exists) {
            $saved = $this->isDirty()
                ? $this->performUpdate($query) : true;
        }

        // If the model is brand new, we'll insert it into our database and set the
        // ID attribute on the model to the value of the newly inserted row's ID
        // which is typically an auto-increment value managed by the database.
        else {
            $saved = $this->performInsert($query);

            if (in_array($this->getConnectionName(), [null, ''], true)) {
                $this->setConnection($query->getConnection()->getWritableName());
            }
        }

        // If the model is successfully saved, we need to do a few more things once
        // that is done. We will call the "saved" method here to run any actions
        // we need to happen after a model gets successfully saved right here.
        if ($saved) {
            $this->finishSave($options);
        }

        return $saved;
    }

    /**
     * Save the model to the database, ignoring specific unique constraint conflicts.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     * @param null|non-empty-array<int, non-empty-string>|non-empty-string $uniqueBy
     *
     * @throws LogicException
     */
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        if ($this->exists) {
            throw new LogicException('Cannot use saveOrIgnore on an existing model.');
        }

        $this->mergeAttributesFromCachedCasts();

        $query = $this->newModelQuery();

        if ($this->fireModelEvent('saving') === false) {
            return false;
        }

        $saved = $this->performInsertOrIgnore($query, $uniqueBy);

        if (in_array($this->getConnectionName(), [null, ''], true)) {
            $this->setConnection($query->getConnection()->getWritableName());
        }

        if ($saved) {
            $this->finishSave($options);
        }

        return $saved;
    }

    /**
     * Save the model to the database within a transaction.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     *
     * @throws Throwable
     */
    public function saveOrFail(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn () => $this->save($options));
    }

    /**
     * Perform any actions that are necessary after the model is saved.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    protected function finishSave(array $options): void
    {
        $this->fireModelEvent('saved', false);

        // The framework's touchOwners() does nothing without touched relations, so the changes are not looked for.
        if (($options['touch'] ?? true)
            && ($this->getTouchedRelations() !== [] || ! (static::$defaultOwnerTouching[static::class] ??= static::inheritsModelMethods(['touchOwners'])))
            && $this->isDirty()) {
            $this->touchOwners();
        }

        $this->syncOriginal();
    }

    /**
     * Perform a model update operation.
     *
     * @param Builder<static> $query
     */
    protected function performUpdate(Builder $query): bool
    {
        // If the updating event returns false, we will cancel the update operation so
        // developers can hook Validation systems into their models and cancel this
        // operation if the model does not pass validation. Otherwise, we update.
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        // First we need to create a fresh query instance and touch the creation and
        // update timestamp on the model which are maintained by us for developer
        // convenience. Then we will just continue saving the model instances.
        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        // Once we have run the update operation, we will fire the "updated" event for
        // this model instance. This will allow developers to hook into these after
        // models are updated, giving them a chance to do any special processing.
        $dirty = $this->getDirtyForUpdate();

        if (count($dirty) > 0) {
            $this->setKeysForSaveQuery($query)->update(
                $this->prepareBinaryAttributesForDatabase($dirty)
            );

            $this->refreshSavedAttributes($dirty);

            // Cached setters were merged while building the statement values. Read
            // the raw array here so nondeterministic setters are not run again.
            // The framework's getDirtyForUpdate() returned getDirty(), the set Laravel records
            // here, and with nothing refreshed the attributes have not changed since.
            $this->syncChangesFrom(
                $this->refreshes === [] && (static::$defaultUpdateChanges[static::class] ??= static::inheritsModelMethods(['getDirtyForUpdate', 'refreshSavedAttributes']))
                    ? $dirty
                    : $this->getDirtyFromAttributes($this->attributes)
            );

            $this->fireModelEvent('updated', false);
        }

        return true;
    }

    /**
     * Set the keys for a select query.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery(Builder $query): Builder
    {
        $key = $this->getKeyForSelectQuery();

        if ($key === null) {
            throw new MissingAttributeException($this, $this->getKeyName());
        }

        $query->where($this->getKeyName(), '=', $this->prepareKeyForDatabase($key));

        return $query;
    }

    /**
     * Get the primary key value for a select query.
     */
    protected function getKeyForSelectQuery(): mixed
    {
        return $this->getRawKeyForQuery();
    }

    /**
     * Set the keys for a save update query.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery(Builder $query): Builder
    {
        $key = $this->getKeyForSaveQuery();

        if ($key === null) {
            throw new MissingAttributeException($this, $this->getKeyName());
        }

        $query->where($this->getKeyName(), '=', $this->prepareKeyForDatabase($key));

        return $query;
    }

    /**
     * Get the primary key value for a save query.
     */
    protected function getKeyForSaveQuery(): mixed
    {
        return $this->getRawKeyForQuery();
    }

    /**
     * Get the raw primary key value for a model query.
     */
    private function getRawKeyForQuery(): mixed
    {
        // Keyless models can be inserted, but these queries need a row identity.
        $keyName = $this->getKeyName();

        return $this->original[$keyName]
            ?? ($this->hasRawBinaryKey($keyName) ? $this->attributes[$keyName] : $this->getKey());
    }

    /**
     * Determine whether the model holds the encoded bytes of its primary key.
     */
    private function hasRawBinaryKey(string $keyName): bool
    {
        return $this->isBinaryCast($this->getCasts()[$keyName] ?? null) && array_key_exists($keyName, $this->attributes);
    }

    /**
     * Prepare the primary key for database binding.
     */
    private function prepareKeyForDatabase(mixed $key): mixed
    {
        $keyName = $this->getKeyName();

        if ($this->getKeyType() === 'string') {
            $key = self::normalizeKeyValue($key, 'string');
        }

        return $this->prepareBinaryAttributesForDatabase([$keyName => $key])[$keyName];
    }

    /**
     * Perform a model insert operation.
     *
     * @param Builder<static> $query
     */
    protected function performInsert(Builder $query): bool
    {
        if ($this->usesUniqueIds()) {
            $this->setUniqueIds();
        }

        if ($this->fireModelEvent('creating') === false) {
            return false;
        }

        // First we'll need to create a fresh query instance and touch the creation and
        // update timestamps on this model, which are maintained by us for developer
        // convenience. After, we will just continue saving these model instances.
        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        // If the model has an incrementing key, we can use the "insertGetId" method on
        // the query builder, which will give us back the final inserted ID for this
        // table from the database. Not all tables have to be incrementing though.
        $attributes = $this->getDatabaseAttributesForInsert();

        $refreshed = false;

        if ($this->getIncrementing()) {
            $refreshed = $this->insertAndSetId($query, $attributes);
        }

        // If the table isn't incrementing we'll simply insert these attributes as they
        // are. These attribute arrays must contain an "id" column previously placed
        // there by the developer as the manually determined key for these models.
        else {
            if (empty($attributes)) {
                return true;
            }

            // Keep array-valued attributes inside the model's single row.
            $query->insert([$attributes]);
        }

        // We will go ahead and set the exists property to true, so that it is set when
        // the created event is fired, just in case the developer tries to update it
        // during the event. This will allow them to do so and run an update here.
        $this->exists = true;

        $this->wasRecentlyCreated = true;

        if (! $refreshed) {
            $this->refreshSavedAttributes($this->attributes);
        }

        $this->fireModelEvent('created', false);

        return true;
    }

    /**
     * Perform a model insert operation, ignoring specific unique constraint conflicts.
     *
     * @param Builder<static> $query
     * @param null|non-empty-array<int, non-empty-string>|non-empty-string $uniqueBy
     *
     * @throws LogicException
     */
    protected function performInsertOrIgnore(Builder $query, array|string|null $uniqueBy): bool
    {
        if ($this->usesUniqueIds()) {
            $this->setUniqueIds();
        }

        if ($this->fireModelEvent('creating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $attributes = $this->getDatabaseAttributesForInsert();

        if ($attributes === []) {
            throw new LogicException('Cannot use saveOrIgnore on a model without attributes.');
        }

        // Keep array-valued attributes inside the model's single row.
        $result = $query->toBase()->insertOrIgnoreReturning(
            [$attributes],
            ['*'],
            $uniqueBy
        );

        if ($result->isEmpty()) {
            return false;
        }

        if ($this->getIncrementing()) {
            $this->setAttribute(
                $keyName = $this->getKeyName(),
                $result->first()->{$keyName}
            );
        }

        $this->exists = true;
        $this->wasRecentlyCreated = true;

        $this->refreshSavedAttributes($this->attributes);

        $this->fireModelEvent('created', false);

        return true;
    }

    /**
     * Insert the given attributes and set the ID on the model.
     *
     * Returns true when the refreshed attributes were also set from the insert.
     *
     * @param Builder<static> $query
     * @param array<array-key, mixed> $attributes
     */
    protected function insertAndSetId(Builder $query, array $attributes): bool
    {
        $keyName = $this->getKeyName();

        // Only insertGetId() inserts a row of column defaults when there are no attributes.
        if ($this->refreshes === [] || $attributes === [] || ! $query->getQuery()->getGrammar()->supportsInsertReturning()) {
            $this->setAttribute($keyName, $query->insertGetId($attributes, $keyName));

            return false;
        }

        // Keep array-valued attributes inside the model's single row. Unlike Laravel, call the
        // Eloquent builder so custom builders that guard inserts, such as tenant builders, apply.
        $row = (array) $query->insertReturning([$attributes], [$keyName, ...$this->refreshes])->first();

        $this->setAttribute($keyName, $query->getQuery()->getProcessor()->normalizeInsertId($row[$keyName]));

        unset($row[$keyName]);

        $this->setRawAttributes(array_replace($this->attributes, $row));

        return true;
    }

    /**
     * Refresh the configured attributes after the model is saved.
     *
     * @param array<array-key, mixed> $attributes the raw attribute values the write stored
     */
    protected function refreshSavedAttributes(array $attributes): void
    {
        if ($this->refreshes === []) {
            return;
        }

        // Key selection reads the original values, which keep the previous identity until
        // the save finishes. Select through a copy that holds the identity this write stored.
        $model = clone $this;
        $model->original = array_replace($this->original, $attributes);

        // Read the raw row so the refresh does not eager load relations or fire retrieved events.
        $row = $model->setKeysForSelectQuery($model->newModelQuery())
            ->useWritePdo()
            ->toBase()
            ->first($this->refreshes)
            ?? throw (new ModelNotFoundException)->setModel(static::class);

        // Cached casts are already merged, so replacing the raw values drops any cache
        // built from stale values without running cast setters again.
        $this->setRawAttributes(array_replace($this->attributes, (array) $row));
    }

    /**
     * Destroy the models for the given IDs.
     *
     * @param array<int, mixed>|BaseCollection<array-key, mixed>|Collection<array-key, *>|int|string $ids
     */
    public static function destroy(Collection|BaseCollection|array|int|string $ids): int
    {
        if ($ids instanceof EloquentCollection) {
            $ids = array_map(static fn (Model $model) => $model->getKeyForDatabase(), $ids->all());
        }

        if ($ids instanceof BaseCollection) {
            $ids = $ids->all();
        }

        $ids = is_array($ids) ? $ids : func_get_args();

        if ($ids === []) {
            return 0;
        }

        // We will actually pull the models from the database table and call delete on
        // each of them individually so that their events get fired properly with a
        // correct set of attributes in case the developers wants to check these.
        $key = ($instance = new static)->getKeyName();

        $count = 0;

        foreach ($instance->whereIn($key, $instance->prepareKeysForQuery($key, $ids))->get() as $model) {
            if ($model->delete()) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Delete the model from the database.
     *
     * Returns bool|null for standard models, int (affected rows) for pivot models.
     *
     * @throws LogicException
     */
    public function delete(): int|bool|null
    {
        $this->mergeAttributesFromCachedCasts();

        if ($this->primaryKey === null) {
            throw new LogicException('No primary key defined on model.');
        }

        // If the model doesn't exist, there is nothing to delete so we'll just return
        // immediately and not do anything else. Otherwise, we will continue with a
        // deletion process on the model, firing the proper events, and so forth.
        if (! $this->exists) {
            return null;
        }

        if ($this->fireModelEvent('deleting') === false) {
            return false;
        }

        // Here, we'll touch the owning models, verifying these timestamps get updated
        // for the models. This will allow any caching to get broken on the parents
        // by the timestamp. Then we will go ahead and delete the model instance.
        $this->touchOwners();

        $this->performDeleteOnModel();

        // Once the model has been deleted, we will fire off the deleted event so that
        // the developers may hook into post-delete operations. We will then return
        // a boolean true as the delete is presumably successful on the database.
        $this->fireModelEvent('deleted', false);

        return true;
    }

    /**
     * Delete the model from the database without raising any events.
     */
    public function deleteQuietly(): int|bool|null
    {
        return static::withoutEvents(fn () => $this->delete());
    }

    /**
     * Delete the model from the database within a transaction.
     *
     * @throws Throwable
     */
    public function deleteOrFail(): int|bool|null
    {
        if (! $this->exists) {
            return false;
        }

        return $this->getConnection()->transaction(fn () => $this->delete());
    }

    /**
     * Force a hard delete on a soft deleted model.
     *
     * This method protects developers from running forceDelete when the trait is missing.
     */
    public function forceDelete(): int|bool|null
    {
        return $this->delete();
    }

    /**
     * Force a hard destroy on a soft deleted model.
     *
     * This method protects developers from running forceDestroy when the trait is missing.
     *
     * @param array<int, mixed>|BaseCollection<array-key, mixed>|Collection<array-key, *>|int|string $ids
     */
    public static function forceDestroy(Collection|BaseCollection|array|int|string $ids): int
    {
        return static::destroy($ids);
    }

    /**
     * Perform the actual delete query on this model instance.
     */
    protected function performDeleteOnModel(): void
    {
        $this->setKeysForSaveQuery($this->newModelQuery())->delete();

        $this->exists = false;
    }

    /**
     * Begin querying the model.
     *
     * @return Builder<static>
     */
    public static function query(): Builder
    {
        return (new static)->newQuery();
    }

    /**
     * Get a new query builder for the model's table.
     *
     * @return Builder<static>
     */
    public function newQuery(): Builder
    {
        return $this->registerGlobalScopes($this->newQueryWithoutScopes());
    }

    /**
     * Get a new query builder that doesn't have any global scopes or eager loading.
     *
     * @return Builder<static>
     */
    public function newModelQuery(): Builder
    {
        // @phpstan-ignore return.type (template covariance: $this vs static in setModel)
        return $this->newEloquentBuilder(
            $this->newBaseQueryBuilder()
        )->setModel($this);
    }

    /**
     * Get a new query builder with no relationships loaded.
     *
     * @return Builder<static>
     */
    public function newQueryWithoutRelationships(): Builder
    {
        return $this->registerGlobalScopes($this->newModelQuery());
    }

    /**
     * Register the global scopes for this builder instance.
     *
     * @param Builder<static> $builder
     * @return Builder<static>
     */
    public function registerGlobalScopes(Builder $builder): Builder
    {
        foreach ($this->getGlobalScopes() as $identifier => $scope) {
            $builder->withGlobalScope($identifier, $scope);
        }

        return $builder;
    }

    /**
     * Get a new query builder that doesn't have any global scopes.
     *
     * @return Builder<static>
     */
    public function newQueryWithoutScopes(): Builder
    {
        return $this->newModelQuery()
            ->with($this->with)
            ->withCount($this->withCount);
    }

    /**
     * Get a new query instance without a given scope.
     *
     * @param Scope<*>|int|string $scope
     * @return Builder<static>
     */
    public function newQueryWithoutScope(Scope|int|string $scope): Builder
    {
        return $this->newQuery()->withoutGlobalScope($scope);
    }

    /**
     * Get a new query to restore one or more models by their queueable IDs.
     *
     * @param array<array-key, mixed>|int|string $ids
     * @return Builder<static>
     */
    public function newQueryForRestoration(array|int|string $ids): Builder
    {
        return $this->newQueryWithoutScopes()->whereKey($ids);
    }

    /**
     * Create a new Eloquent query builder for the model.
     *
     * @return Builder<*>
     */
    public function newEloquentBuilder(QueryBuilder $query): Builder
    {
        $builderClass = static::$resolvedBuilderClasses[static::class]
            ??= $this->resolveCustomBuilderClass();

        if ($builderClass && is_subclass_of($builderClass, Builder::class)) {
            return new $builderClass($query);
        }

        return new Builder($query);
    }

    /**
     * Resolve the custom Eloquent builder class from the model attributes.
     *
     * @return class-string<Builder<*>>|false
     */
    protected function resolveCustomBuilderClass(): string|false
    {
        return static::resolveClassAttribute(UseEloquentBuilder::class, 'builderClass') ?? false;
    }

    /**
     * Get a new query builder instance for the connection.
     */
    protected function newBaseQueryBuilder(): QueryBuilder
    {
        return $this->getConnection()->query();
    }

    /**
     * Create a new pivot model instance.
     *
     * @param array<array-key, mixed> $attributes
     * @param null|class-string<Pivot> $using
     */
    public function newPivot(self $parent, array $attributes, string $table, bool $exists, ?string $using = null): self
    {
        return $using ? $using::fromRawAttributes($parent, $attributes, $table, $exists)
            : Pivot::createPivot($parent, $attributes, $table, $exists, null, raw: $exists);
    }

    /**
     * Determine if the model has a given scope.
     */
    public function hasNamedScope(string $scope): bool
    {
        return static::isLegacyScopeMethod($scope)
            || static::isScopeMethodWithAttribute($scope);
    }

    /**
     * Apply the given named scope if possible.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function callNamedScope(string $scope, array $parameters = []): mixed
    {
        if (static::isScopeMethodWithAttribute($scope)) {
            return $this->{$scope}(...$parameters);
        }

        return $this->{'scope' . ucfirst($scope)}(...$parameters);
    }

    /**
     * Determine if the given method has a scope attribute.
     */
    protected static function isScopeMethodWithAttribute(string $method): bool
    {
        // Most forwarded calls are query methods. Only build cache keys for methods on the model.
        if (! method_exists(static::class, $method)) {
            return false;
        }

        $key = static::class . "\0" . strtolower($method);

        if (isset(static::$scopeMethodAttributes[$key])) {
            return static::$scopeMethodAttributes[$key];
        }

        $reflection = new ReflectionMethod(static::class, $method);

        return static::$scopeMethodAttributes[$key] = ! $reflection->isPrivate()
            && $reflection->getAttributes(LocalScope::class) !== [];
    }

    /**
     * Determine if the given method is a callable legacy local scope.
     */
    protected static function isLegacyScopeMethod(string $scope): bool
    {
        $method = 'scope' . $scope;

        if (! method_exists(static::class, $method)) {
            return false;
        }

        $key = static::class . "\0" . strtolower($scope);

        if (isset(static::$legacyScopeMethods[$key])) {
            return static::$legacyScopeMethods[$key];
        }

        $reflection = new ReflectionMethod(static::class, $method);
        $declaredName = $reflection->getName();

        return static::$legacyScopeMethods[$key] = strlen($declaredName) > 5
            && ! $reflection->isPrivate()
            && ! ctype_lower($declaredName[5]);
    }

    /**
     * Convert the model instance to an array.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        // Unlike Laravel, a model with no loaded relations converts its attributes without the recursion guard, for
        // speed: the guard is a large part of converting a plain model, and nothing leads back to such a model.
        // When converting the attributes loads no relation either, there is nothing else to convert.
        // Known difference: when an accessor loads a relation and a later one converts a model that holds this one,
        // that nested copy has the loaded relation too, where the guard would cut it to its attributes.
        // Known cost: a class that overrides one of the methods below fails this check on every model, then guards.
        if ($this->relations === []
            && (static::$defaultRelationSerialization[static::class] ??= static::inheritsModelMethods([
                ...self::RECURSION_GUARD_METHODS, 'relationsToArray', 'getArrayableRelations', 'getArrayableItems',
            ]))) {
            $attributes = $this->attributesToArray();

            // Numeric column names are renumbered here too, as merging in the relations does.
            return $this->relations === [] ? array_merge($attributes, []) : $this->toArrayWithoutRecursion($attributes);
        }

        return $this->toArrayWithoutRecursion();
    }

    /**
     * Convert the model instance to an array under the recursion guard.
     *
     * @param null|array<array-key, mixed> $attributes the model's attributes, when the caller has converted them
     * @return array<array-key, mixed>
     */
    private function toArrayWithoutRecursion(
        ?array $attributes = null,
        ?SerializationPass $pass = null,
        ?SerializationPlan $plan = null,
    ): array {
        // Callers that supply attributes or a collection pass have already checked the guard methods.
        if ($attributes === null && $pass === null
            && ! (static::$defaultRecursionGuards[static::class] ??= static::inheritsModelMethods(self::RECURSION_GUARD_METHODS))) {
            return $this->withoutRecursion(
                fn () => array_merge($this->attributesToArray(), $this->relationsToArray()),
                fn () => $this->attributesToArray(),
            );
        }

        // The serializer has one fixed call site, so its guard entry is written
        // straight to the coroutine's recursion cache instead of through a backtrace.
        $cache = static::getRecursionCache();
        $stack = $cache[$this] ?? [];

        if (array_key_exists(__METHOD__, $stack)) {
            // This model is already being serialized, so the nested call gets its attributes alone.
            return $stack[__METHOD__] ?? static::setRecursiveCallValue($this, __METHOD__, $this->attributesToArray());
        }

        // Attributes handed in are kept for a nested call. Otherwise the entry stays null until one needs them.
        $stack[__METHOD__] = $attributes;
        $cache[$this] = $stack;

        try {
            return array_merge(
                $attributes ?? ($plan === null ? $this->attributesToArray() : $this->plannedAttributesToArray($plan, $pass)),
                $pass === null ? $this->relationsToArray() : $this->relationsToArrayWithin($pass),
            );
        } finally {
            // Another guard on this model may have stored its value meanwhile, so only this entry is removed.
            $stack = $cache[$this] ?? [];
            unset($stack[__METHOD__]);

            if ($stack === []) {
                unset($cache[$this]);
            } else {
                $cache[$this] = $stack;
            }
        }
    }

    /**
     * Convert the models of one collection together, or return null when each has to convert itself.
     *
     * @internal
     *
     * @param array<array-key, mixed> $models
     * @return null|array<array-key, array<array-key, mixed>>
     */
    public static function serializeModels(array $models, SerializationPass $pass): ?array
    {
        $first = array_first($models);

        if (! $first instanceof self) {
            return null;
        }

        $class = $first::class;

        // Unlike Laravel, a collection converts its models in the loops below, for speed: a model then needs no
        // toArray() call, no recursion guard and no lookup of its own for what the collection knows. A class
        // that customizes a method this does without keeps converting each model on its own.
        if (! (static::$defaultCollectionSerialization[$class] ??= $first::inheritsModelMethods([
            ...self::RECURSION_GUARD_METHODS, 'toArray', 'jsonSerialize', 'relationsToArray', 'getArrayableRelations',
            'getArrayableItems', 'getHidden', 'getVisible',
        ]))) {
            return null;
        }

        // Only related models without relations of their own are converted ahead of their parents. One look
        // at the first model sends every other shape, such as the parents of child collections, back.
        foreach ($first->relations as $related) {
            if ($related !== null && ! ($related instanceof self && $related->relations === [])) {
                return null;
            }
        }

        foreach ($models as $model) {
            if (! $model instanceof self || $model::class !== $class) {
                return null;
            }
        }

        // Related models are converted first, one relation at a time and by these same loops. Converted inside
        // their parents, two classes take turns through the same code, which PHP runs slower than one at a time.
        // Known difference: a related model is converted before its parent and not inside it. An accessor on
        // it that converts that parent gets the parent with its relations, where the guard would cut them.
        // And a parent's accessor that changes the related model, or hides the relation, comes too late.
        foreach ($first->relations as $name => $unused) {
            $relatedModels = [];

            foreach ($models as $model) {
                $related = $model->relations[$name] ?? null;

                if ($related === null) {
                    continue;
                }

                // A relation the model leaves out of its array is not converted. Most models hide nothing,
                // which is checked here to save them the call.
                if (($model->hidden !== [] || $model->visible !== []) && $model->hidesRelation($name)) {
                    continue;
                }

                // The walk stops at the first model that holds anything else or shares its related model:
                // walking every parent of a few shared models costs more than it saves. The models gathered
                // stay alive below, so their object ids tell them apart.
                if (! $related instanceof self || $related->relations !== [] || isset($pass->related[$related])
                    || isset($relatedModels[$id = spl_object_id($related)])) {
                    break;
                }

                $relatedModels[$id] = $related;
            }

            if ($relatedModels === []) {
                continue;
            }

            $pass->convertsRelatedModels = true;

            try {
                $arrays = static::serializeModels($relatedModels, $pass);

                foreach ($relatedModels as $id => $related) {
                    $pass->related[$related] = $arrays === null ? $related->toArray() : $arrays[$id];
                }
            } finally {
                $pass->convertsRelatedModels = false;
            }

            unset($relatedModels, $arrays);
        }

        $plan = static::$serializationPlans[$class] ?? $first->compileSerializationPlan();
        $plan = $plan !== false && $plan->inheritsAttributesToArray ? $plan : null;
        $converted = [];

        foreach ($models as $key => $model) {
            // A model whose loaded relations are all converted already, or left out of its array, has nothing
            // left that leads back to it, so it needs no guard. Other models keep the guard and share the pass.
            // Known difference: an accessor that converts, through something other than a loaded relation, a model
            // that holds this one gets this one with its relations, where the guard would cut them.
            foreach ($model->relations as $name => $related) {
                if ($related !== null
                    && ! ($related instanceof self && $related->relations === [] && isset($pass->related[$related]))
                    && (($model->hidden === [] && $model->visible === []) || ! $model->hidesRelation($name))) {
                    $converted[$key] = $model->toArrayWithoutRecursion(null, $pass, $plan);

                    continue 2;
                }
            }

            $relations = $model->relations;
            $attributes = $plan === null ? $model->attributesToArray() : $model->plannedAttributesToArray($plan, $pass);

            // A model that gained or lost a relation while its attributes were converted is guarded, as in toArray().
            $converted[$key] = $model->relations === $relations
                ? array_merge($attributes, $relations === [] ? [] : $model->relationsToArrayWithin($pass))
                : $model->toArrayWithoutRecursion($attributes, $pass);
        }

        return $converted;
    }

    /**
     * Determine whether the model leaves the given relation out of its array, by the rule of getArrayableItems().
     */
    private function hidesRelation(int|string $name): bool
    {
        // Like array_flip() in getArrayableItems(), match 0 with '0' but not '00'.
        if (in_array((string) $name, $this->hidden, true) || (is_int($name) && in_array($name, $this->hidden, true))) {
            return true;
        }

        return $this->visible !== []
            && ! in_array((string) $name, $this->visible, true)
            && (! is_int($name) || ! in_array($name, $this->visible, true));
    }

    /**
     * Convert the model instance to JSON.
     *
     * @throws JsonEncodingException
     */
    public function toJson(int $options = 0): string
    {
        try {
            $json = json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw JsonEncodingException::forModel($this, $e->getMessage());
        }

        return $json;
    }

    /**
     * Convert the model instance to pretty print formatted JSON.
     *
     * @throws JsonEncodingException
     */
    public function toPrettyJson(int $options = 0): string
    {
        return $this->toJson(JSON_PRETTY_PRINT | $options);
    }

    /**
     * Convert the object into something JSON serializable.
     */
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /**
     * Reload a fresh model instance from the database.
     *
     * @param array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string $with
     */
    public function fresh(array|string $with = []): ?static
    {
        if (! $this->exists) {
            return null;
        }

        return $this->setKeysForSelectQuery($this->newQueryWithoutScopes())
            ->useWritePdo()
            ->with(Builder::eagerLoadArguments(func_get_args()))
            ->first();
    }

    /**
     * Reload the current model instance with fresh attributes from the database.
     *
     * @return $this
     */
    public function refresh(): static
    {
        if (! $this->exists) {
            return $this;
        }

        return $this->refreshUsingQuery($this->newQueryWithoutScopes());
    }

    /**
     * Reload the current model instance with fresh attributes from the database while locking it for updating.
     *
     * @return $this
     */
    public function refreshForUpdate(): static
    {
        if (! $this->exists) {
            return $this;
        }

        return $this->refreshUsingQuery(
            $this->newQueryWithoutScopes()->lockForUpdate()
        );
    }

    /**
     * Reload the current model instance using the given query.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function refreshUsingQuery(Builder $query): static
    {
        $this->setRawAttributes(
            $this->setKeysForSelectQuery($query)
                ->useWritePdo()
                ->firstOrFail()
                ->attributes
        );

        $names = [];

        foreach ($this->relations as $name => $relation) {
            if ($relation instanceof Pivot || (is_object($relation) && isset(class_uses_recursive($relation)[AsPivot::class]))) {
                continue;
            }

            if (is_string($name) || $this->isRelation((string) $name)) {
                $names[] = (string) $name;
            }
        }

        $this->load($names);

        $this->syncOriginal();

        return $this;
    }

    /**
     * Clone the model into a new, non-existing instance.
     *
     * @param null|array<int, string> $except
     */
    public function replicate(?array $except = null): static
    {
        $defaults = array_values(array_filter([
            $this->primaryKey === null ? null : $this->getKeyName(),
            $this->getCreatedAtColumn(),
            $this->getUpdatedAtColumn(),
            ...$this->uniqueIds(),
            ...$this->refreshes,
            'hypervel_through_key',
        ], static fn (?string $column): bool => $column !== null && $column !== ''));

        $attributes = Arr::except(
            $this->getAttributes(),
            $except ? array_unique(array_merge($except, $defaults)) : $defaults
        );

        return tap(new static, function ($instance) use ($attributes) {
            $instance->setRawAttributes($attributes);

            $instance->setRelations($this->relations);

            $instance->fireModelEvent('replicating', false);
        });
    }

    /**
     * Clone the model into a new, non-existing instance without raising any events.
     *
     * @param null|array<int, string> $except
     */
    public function replicateQuietly(?array $except = null): static
    {
        return static::withoutEvents(fn () => $this->replicate($except));
    }

    /**
     * Determine if two models have the same ID and belong to the same table.
     */
    public function is(?self $model): bool
    {
        if ($model === null) {
            return false;
        }

        $key = $this->getKey();

        return $key !== null
            && self::normalizeKeyValue($key, 'string') === self::normalizeKeyValue($model->getKey(), 'string')
            && $this->getTable() === $model->getTable()
            && ConnectionName::withoutWriteType($this->getConnectionName()) === ConnectionName::withoutWriteType($model->getConnectionName());
    }

    /**
     * Determine if two models are not the same.
     */
    public function isNot(?self $model): bool
    {
        return ! $this->is($model);
    }

    /**
     * Get the database connection for the model.
     */
    public function getConnection(): Connection
    {
        return static::resolveConnection($this->getConnectionName());
    }

    /**
     * Check for an applicable transaction without borrowing a standard pooled connection.
     */
    public function hasApplicableTransaction(): bool
    {
        if ($this->usesDefaultConnectionResolution() && static::$resolver instanceof DatabaseManager) {
            return static::$resolver->hasApplicableTransaction($this->getConnectionName());
        }

        return $this->getConnection()->hasApplicableTransaction();
    }

    /**
     * Get the date format of the query grammar of the model's connection.
     *
     * Through the database manager this holds no pooled connection once the
     * connection's pool knows the format, so date casts in coroutines that run
     * no query borrow nothing. Models that override how their connection is
     * resolved get the format from that connection.
     */
    public function getConnectionDateFormat(): string
    {
        if ($this->usesDefaultConnectionResolution() && static::$resolver instanceof DatabaseManager) {
            return static::$resolver->connectionDateFormat($this->getConnectionName());
        }

        return $this->getConnection()->getQueryGrammar()->getDateFormat();
    }

    /**
     * Create models for stored records by copying one new instance, or return null when each needs its own construction.
     *
     * @param array<int, array<array-key, mixed>|object> $records
     * @return null|array<int, static>
     */
    public function newManyFromBuilder(array $records, bool $preventsLazyLoading = false, UnitEnum|string|null $connection = null): ?array
    {
        // Custom constructors and initializers run on each instance. For models we can copy,
        // construction-time calls such as setTable() and fill() run once per result.
        $class = static::class;
        if (! (static::$clonesNewInstances[$class] ??= static::canCloneNewInstances())) {
            return null;
        }

        // The constructor can record state for the next instance while building this one.
        $fromSnapshot = is_array(static::$initialStates[$class] ?? null);
        $prototype = $this->newInstance([], true);

        // Copies must not share mutable objects, resources or references. With the default setup,
        // only casts supplied by the query can introduce these after the first full check.
        if ($fromSnapshot && (self::$verifiedPrototypes[$class] ?? false)) {
            if ($prototype->casts !== [] && ! static::holdsOnlyValues($prototype->casts)) {
                return null;
            }
        } elseif (! static::holdsOnlyValues((array) $prototype)) {
            return null;
        } elseif ($fromSnapshot) {
            self::$verifiedPrototypes[$class] ??= (static::$defaultInstanceSetup[$class] ?? false)
                && static::inheritsModelMethods([
                    '__construct', 'canRecordInitialState', 'newInstance', 'setConnection', 'setTable', 'holdsOnlyValues',
                ]);
        }

        $assignsRows = static::$defaultRowHydration[$class] ??= static::inheritsModelMethods([
            'setRawAttributes', 'syncOriginal', 'getAttributes', 'mergeAttributesFromCachedCasts',
            'mergeAttributesFromClassCasts', 'mergeAttributesFromAttributeCasts', 'setConnection',
        ]);
        $connection ??= $this->getConnectionName();
        // Whether the event can reach anything is the same for every row, so it is worked out once.
        // Known difference: an event mapping that the class's own hydration steps add to one row is not followed.
        $firesRetrieved = ! $prototype->ignoresModelEvent('retrieved');

        if ($assignsRows) {
            // The new instance's own setup can read a cached accessor. setRawAttributes() empties these for
            // every row, so with the rows assigned directly the copies have to start without them.
            $prototype->classCastCache = $prototype->classCastStoredValues = [];
            $prototype->attributeCastCache = $prototype->attributeCastStoredValues = [];

            // setConnection() is the framework's own here, so once on the copy source is once for every row.
            $prototype->setConnection($connection);

            // Nothing of the class's own runs for a row that is assigned and fires no event, so the flag is set once.
            if ($preventsLazyLoading && ! $firesRetrieved) {
                $prototype->preventsLazyLoading = true;
            }
        }

        $models = [];

        // Each row ends up as newFromBuilder() would leave it. The steps that could not change that are left out.
        foreach ($records as $key => $record) {
            $model = clone $prototype;

            if ($assignsRows) {
                // The copy already has the connection and empty cast caches, so this is all that
                // setRawAttributes() and setConnection() would change.
                $model->attributes = $model->original = (array) $record;
            } else {
                $model->setRawAttributes((array) $record, true);

                $model->setConnection($connection);

                // The class's own steps above may lazy load, so the flag follows them.
                if ($preventsLazyLoading && ! $firesRetrieved) {
                    $model->preventsLazyLoading = true;
                }
            }

            if ($firesRetrieved) {
                $model->fireModelEvent('retrieved', false);

                // A retrieved listener may lazy load, so the flag follows the event.
                if ($preventsLazyLoading) {
                    $model->preventsLazyLoading = true;
                }
            }

            $models[$key] = $model;
        }

        return $models;
    }

    /**
     * Determine whether constructing the model runs only the framework's per-instance setup.
     */
    protected static function canCloneNewInstances(): bool
    {
        return ! method_exists(static::class, '__clone')
            && static::inheritsModelMethods(['__construct', 'newInstance', 'newFromBuilder', 'initializeTraits', 'initializeModelAttributes'])
            // The initializers of these optional traits only configure the deleted-at cast or unique-ID flag.
            && static::inheritsModelMethods(static::$traitInitializers[static::class], [SoftDeletes::class, HasUniqueStringIds::class]);
    }

    /**
     * Determine whether constructing the model runs only the framework's own steps and initializers.
     */
    protected static function canRecordInitialState(): bool
    {
        $initializers = static::$traitInitializers[static::class];

        return static::inheritsModelMethods(self::CONSTRUCTION_METHODS)
            // As for copying, the initializers of these optional traits only configure the deleted-at cast or unique-ID flag.
            && static::inheritsModelMethods($initializers, [SoftDeletes::class, HasUniqueStringIds::class])
            && (! in_array('initializeSoftDeletes', $initializers, true) || static::inheritsModelMethods(['getDeletedAtColumn'], [SoftDeletes::class]))
            // Reading the state with get_object_vars() runs get hooks, and assigning a record would run set hooks.
            && ! array_any((new ReflectionClass(static::class))->getProperties(), static fn (ReflectionProperty $property): bool => $property->hasHooks());
    }

    /**
     * Determine whether an array holds only scalars, nulls, enum cases and arrays of them, none by reference.
     *
     * @param array<array-key, mixed> $values
     */
    protected static function holdsOnlyValues(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (ReflectionReference::fromArrayElement($values, $key) !== null
                || (is_array($value) ? ! static::holdsOnlyValues($value) : ($value !== null && ! is_scalar($value) && ! $value instanceof UnitEnum))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether this model uses the framework's normal connection resolution.
     */
    protected function usesDefaultConnectionResolution(): bool
    {
        return static::$resolvesDefaultConnections[static::class] ??= (new ReflectionMethod(static::class, 'getConnection'))->class === self::class
            && (new ReflectionMethod(static::class, 'resolveConnection'))->class === self::class;
    }

    /**
     * Get the current connection name for the model.
     */
    public function getConnectionName(): ?string
    {
        return $this->connection instanceof UnitEnum
            ? (string) enum_value($this->connection)
            : $this->connection;
    }

    /**
     * Set the connection associated with the model.
     *
     * @return $this
     */
    public function setConnection(UnitEnum|string|null $name): static
    {
        $this->connection = $name;

        return $this;
    }

    /**
     * Resolve a connection instance.
     */
    public static function resolveConnection(UnitEnum|string|null $connection = null): Connection
    {
        // @phpstan-ignore method.nonObject (the database service provider sets the resolver)
        return static::$resolver->connection($connection);
    }

    /**
     * Get the connection resolver instance.
     */
    public static function getConnectionResolver(): ?Resolver
    {
        return static::$resolver;
    }

    /**
     * Set the connection resolver instance.
     *
     * The resolver persists in a static property for the worker lifetime and
     * is used by every model's connection resolution across all coroutines.
     */
    #[BootOnly]
    public static function setConnectionResolver(Resolver $resolver): void
    {
        static::$resolver = $resolver;
    }

    /**
     * Unset the connection resolver for models.
     *
     * Clears the worker-wide connection resolver shared by every coroutine;
     * concurrent model queries will fail or rebuild.
     */
    #[TestsOnly]
    public static function unsetConnectionResolver(): void
    {
        static::$resolver = null;
    }

    /**
     * Resolve an attribute from the model class or its parents.
     *
     * @template TAttribute of object
     *
     * @param class-string<TAttribute> $attributeClass
     * @param null|class-string $class
     */
    protected static function resolveClassAttribute(string $attributeClass, ?string $property = null, ?string $class = null): mixed
    {
        $class ??= static::class;

        // Nested by class, unlike Laravel's joined string key, so a lookup builds no string.
        // False marks a class without the attribute.
        $instance = static::$classAttributes[$class][$attributeClass] ?? null;

        if ($instance === null) {
            $instance = false;
            $reflection = new ReflectionClass($class);

            do {
                $attributes = $reflection->getAttributes($attributeClass);

                if ($attributes !== []) {
                    $instance = $attributes[0]->newInstance();
                    break;
                }

                foreach ($reflection->getTraits() as $trait) {
                    $attributes = $trait->getAttributes($attributeClass);

                    if ($attributes !== []) {
                        $instance = $attributes[0]->newInstance();
                        break 2;
                    }
                }
            } while ($reflection = $reflection->getParentClass());

            static::$classAttributes[$class][$attributeClass] = $instance;
        }

        return $instance === false ? null : ($property !== null ? $instance->{$property} : $instance);
    }

    /**
     * Determine whether this model explicitly declares a primary key type or incrementing setting.
     */
    protected static function hasExplicitPrimaryKeySettings(): bool
    {
        return static::$explicitPrimaryKeySettings[static::class] ??= (new ReflectionProperty(static::class, 'keyType'))->class !== self::class
            || (new ReflectionProperty(static::class, 'incrementing'))->class !== self::class;
    }

    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        return $this->table ?? (static::$derivedTables[static::class] ??= StrCache::snake(StrCache::pluralStudly(class_basename($this))));
    }

    /**
     * Set the table associated with the model.
     *
     * @return $this
     */
    public function setTable(string $table): static
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Get the primary key for the model.
     *
     * @throws LogicException
     */
    public function getKeyName(): string
    {
        return $this->primaryKey ?? throw new LogicException('No primary key defined on model.');
    }

    /**
     * Determine if the model has a primary key.
     *
     * Final because the model reads the property directly on its key access paths.
     */
    final public function hasPrimaryKey(): bool
    {
        return $this->primaryKey !== null;
    }

    /**
     * Set the primary key for the model.
     *
     * @return $this
     */
    public function setKeyName(?string $key): static
    {
        $this->primaryKey = $key;

        $this->flushCastCaches();

        return $this;
    }

    /**
     * Get the table qualified key name.
     */
    public function getQualifiedKeyName(): string
    {
        return $this->qualifyColumn($this->getKeyName());
    }

    /**
     * Get the auto-incrementing key type.
     */
    public function getKeyType(): string
    {
        return $this->keyType;
    }

    /**
     * Set the data type for the primary key.
     *
     * @return $this
     */
    public function setKeyType(string $type): static
    {
        $this->keyType = $type;

        $this->flushCastCaches();

        return $this;
    }

    /**
     * Get the value indicating whether the IDs are incrementing.
     */
    public function getIncrementing(): bool
    {
        // A keyless insert must not try to store a generated ID after writing the row.
        return $this->incrementing && $this->primaryKey !== null;
    }

    /**
     * Set whether IDs are incrementing.
     *
     * @return $this
     */
    public function setIncrementing(bool $value): static
    {
        $this->incrementing = $value;

        $this->flushCastCaches();

        return $this;
    }

    /**
     * Get the value of the model's primary key.
     */
    public function getKey(): mixed
    {
        return $this->primaryKey !== null ? $this->getAttribute($this->getKeyName()) : null;
    }

    /**
     * Get the current key for a query that takes a model, even when its original key differs.
     *
     * @internal
     */
    public function getKeyForDatabase(): mixed
    {
        if ($this->getIncrementing()) {
            return $this->getKey();
        }

        if ($this->primaryKey !== null && $this->hasRawBinaryKey($keyName = $this->getKeyName())) {
            return $this->prepareKeyForDatabase($this->attributes[$keyName]);
        }

        $key = $this->getKey();

        return $this->getKeyType() === 'string' ? self::normalizeKeyValue($key, 'string') : $key;
    }

    /**
     * Get the type of the keys that a column holds, or null when neither the key type nor a cast settles it.
     *
     * An integer key type isn't enough, since it is also the default of a model that forgot to declare text keys.
     *
     * @internal
     *
     * @return null|'int'|'string'
     */
    public function getColumnKeyType(string $column): ?string
    {
        if ($this->getKeyType() === 'string' && $this->primaryKey !== null && $column === $this->getKeyName()) {
            return 'string';
        }

        return match ($this->getCasts()[$column] ?? null) {
            'int', 'integer' => 'int',
            'string' => 'string',
            default => null,
        };
    }

    /**
     * Determine if the keys of a column are bound as strings.
     *
     * MySQL and MariaDB match an integer parameter with every text key of the same number, while a string
     * also finds integers. A string therefore suits every column of an unknown type but the primary key.
     *
     * @internal
     */
    public function shouldBindKeyAsString(string $column): bool
    {
        $type = $this->getColumnKeyType($column);

        return $type === 'string' || ($type === null && ($this->primaryKey === null || $column !== $this->getKeyName()));
    }

    /**
     * Prepare the keys of a column for a query.
     *
     * @internal
     *
     * @param array<array-key, mixed> $keys
     * @return array<array-key, mixed>
     */
    public function prepareKeysForQuery(string $column, array $keys): array
    {
        if (! $this->shouldBindKeyAsString($column)) {
            return $keys;
        }

        foreach ($keys as $index => $key) {
            if ($key instanceof DateTimeInterface) {
                $this->ensureDateKeyIsExact($key);
            } elseif ($key !== null && ! is_string($key)) {
                $keys[$index] = self::normalizeKeyValue($key, 'string');
            }
        }

        return $keys;
    }

    /**
     * Ensure that a date can be used as a relationship key.
     *
     * Most connections bind a date without its fraction of a second, which would select the rows of another date.
     * Keys with a fraction still work as text, when neither model casts them to a date.
     *
     * Text keys are compared as the database returns them. Reading them all as dates would spread date rules
     * through every relationship, so both models need the cast, and columns without it need the same type.
     * SQLite compares dates as text, so there they need the default date format. Except on ClickHouse, dates
     * match without their UTC offset, so both passes of an hour that a clock change repeats match each other.
     *
     * @internal
     *
     * @throws InvalidArgumentException
     */
    public function ensureDateKeyIsExact(DateTimeInterface $date): DateTimeInterface
    {
        if ($date->getMicrosecond() !== 0) {
            throw new InvalidArgumentException(sprintf(
                'The date [%s] of [%s] cannot be used as a relationship key, because it has a fraction of a second.',
                $date->format('Y-m-d H:i:s.u'),
                static::class,
            ));
        }

        return $date;
    }

    /**
     * Get the callback that reads the raw keys of a date column, or null when the column has other keys.
     *
     * @internal
     *
     * @return null|Closure(string): CarbonInterface
     */
    public function getDateKeyReader(string $column): ?Closure
    {
        return ($this->isDateAttribute($column) || $this->isDateCastableWithCustomFormat($column)) && ! $this->hasAnyGetMutator($column)
            ? $this->asDateTime(...)
            : null;
    }

    /**
     * Determine if a foreign key points to the given value of one of this model's key columns.
     *
     * @internal
     */
    public function matchesForeignKey(string $column, mixed $key, mixed $foreignKey): bool
    {
        if ((is_int($key) && is_int($foreignKey)) || (is_string($key) && is_string($foreignKey))) {
            return $key === $foreignKey;
        }

        if ($key instanceof DateTimeInterface && $foreignKey instanceof DateTimeInterface) {
            return $key == $foreignKey;
        }

        $key = self::normalizeKeyValue($key);
        $foreignKey = self::normalizeKeyValue($foreignKey);
        $type = ! $this->shouldBindKeyAsString($column) && (is_int($key) || is_int($foreignKey)) ? 'int' : 'string';

        return self::normalizeKeyValue($key, $type) === self::normalizeKeyValue($foreignKey, $type);
    }

    /**
     * Resolve a cast key to its scalar value without stripping binary binding information.
     *
     * With a key type, the value also takes that type. MySQL and MariaDB compare text with an
     * integer as numbers, so an integer 12 would match the text keys "12" and "0012".
     *
     * @internal
     */
    public static function normalizeKeyValue(mixed $key, ?string $type = null): mixed
    {
        if ($key instanceof UnitEnum) {
            $key = enum_value($key);
        } elseif ($key instanceof DateTimeInterface) {
            // Applications can change how dates convert to text.
            $key = $key->format($key->getMicrosecond() === 0 ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u');
        } elseif ($key instanceof Stringable && ! $key instanceof BinaryParameter) {
            $key = (string) $key;
        } elseif (is_bool($key)) {
            $key = (int) $key;
        }

        if (is_int($key)) {
            return $type === 'string' ? (string) $key : $key;
        }

        if ($type !== null && is_float($key)) {
            $key = Number::toString($key);
        }

        if (! is_string($key) || ! in_array($type, ['int', 'integer'], true) || ! is_numeric($key)) {
            return $key;
        }

        if (is_int($number = $key + 0)) {
            return $number;
        }

        // Read forms such as "1.0" and "1e1" exactly, but leave fractions and numbers beyond PHP's integer range alone.
        try {
            return BigInteger::parse(trim($key), NumberSyntax::SCIENTIFIC, maxDigits: 65)->toInt();
        } catch (MathException) {
            return $key;
        }
    }

    /**
     * Resolve a list of cast keys to scalar values of the given type.
     *
     * @internal
     *
     * @param array<array-key, mixed> $keys
     * @return ($keys is list ? list<mixed> : array<array-key, mixed>)
     */
    public static function normalizeKeyValues(array $keys, ?string $type): array
    {
        if ($type === null) {
            return $keys;
        }

        $isText = $type === 'string';

        foreach ($keys as $index => $key) {
            if ($key !== null && ! ($isText ? is_string($key) : is_int($key))) {
                $keys[$index] = self::normalizeKeyValue($key, $type);
            }
        }

        return $keys;
    }

    /**
     * Get the queueable identity for the entity.
     */
    public function getQueueableId(): mixed
    {
        return self::normalizeKeyValue($this->getKey());
    }

    /**
     * Get the queueable relationships for the entity.
     */
    public function getQueueableRelations(): array
    {
        return $this->withoutRecursion(function () {
            $relations = [];

            foreach ($this->getRelations() as $key => $relation) {
                if (! is_string($key) || ! method_exists($this, $key)) {
                    continue;
                }

                $relations[] = $key;

                if ($relation instanceof QueueableCollection) {
                    foreach ($relation->getQueueableRelations() as $collectionValue) {
                        $relations[] = $key . '.' . $collectionValue;
                    }
                }

                if ($relation instanceof QueueableEntity) {
                    foreach ($relation->getQueueableRelations() as $entityValue) {
                        $relations[] = $key . '.' . $entityValue;
                    }
                }
            }

            return array_unique($relations);
        }, []);
    }

    /**
     * Get the queueable connection for the entity.
     */
    public function getQueueableConnection(): ?string
    {
        return $this->getConnectionName();
    }

    /**
     * Get the value of the model's route key.
     */
    public function getRouteKey(): mixed
    {
        return $this->getAttribute($this->getRouteKeyName());
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return static::resolveClassAttribute(RouteKey::class, 'key')
            ?? $this->getKeyName();
    }

    /**
     * Retrieve the model for a bound value.
     */
    public function resolveRouteBinding(mixed $value, ?string $field = null): mixed
    {
        return $this->resolveRouteBindingQuery($this, $value, $field)->first();
    }

    /**
     * Retrieve the model for a bound value.
     */
    public function resolveSoftDeletableRouteBinding(mixed $value, ?string $field = null): mixed
    {
        return $this->resolveRouteBindingQuery($this, $value, $field)->withTrashed()->first();
    }

    /**
     * Retrieve the child model for a bound value.
     */
    public function resolveChildRouteBinding(string $childType, mixed $value, ?string $field): mixed
    {
        return $this->resolveChildRouteBindingQuery($childType, $value, $field)->first();
    }

    /**
     * Retrieve the child model for a bound value.
     */
    public function resolveSoftDeletableChildRouteBinding(string $childType, mixed $value, ?string $field): mixed
    {
        return $this->resolveChildRouteBindingQuery($childType, $value, $field)->withTrashed()->first();
    }

    /**
     * Retrieve the child model query for a bound value.
     *
     * @return Relation<self, $this, *>
     */
    protected function resolveChildRouteBindingQuery(string $childType, mixed $value, ?string $field): Relation
    {
        $relationship = $this->{$this->childRouteBindingRelationshipName($childType)}();

        $field = $field ?: $relationship->getRelated()->getRouteKeyName();

        if ($relationship instanceof HasManyThrough
            || $relationship instanceof BelongsToMany) {
            $field = $relationship->getRelated()->qualifyColumn($field);
        }

        return $relationship instanceof Model
            ? $relationship->resolveRouteBindingQuery($relationship, $value, $field)
            : $relationship->getRelated()->resolveRouteBindingQuery($relationship, $value, $field);
    }

    /**
     * Retrieve the child route model binding relationship name for the given child type.
     */
    protected function childRouteBindingRelationshipName(string $childType): string
    {
        return StrCache::plural(StrCache::camel($childType));
    }

    /**
     * Retrieve the model for a bound value.
     *
     * @template TModel of self
     * @template TQuery of Builder<*>|Relation<*, *, *>
     *
     * @param TModel|TQuery $query
     * @return ($query is self ? Builder<TModel> : TQuery)
     */
    public function resolveRouteBindingQuery(self|Builder|Relation $query, mixed $value, ?string $field = null): Builder|Relation
    {
        $field ??= $this->getRouteKeyName();

        if ($this->primaryKey !== null
            && in_array($this->getKeyType(), ['int', 'integer'], true)
            && Str::afterLast($field, '.') === $this->getKeyName()) {
            // An integer literal lets PostgreSQL compare keys wider than the column. An empty
            // predicate prevents malformed keys from matching and still allows a slug fallback.
            return $query->whereIntegerInRaw($field, $this->isValidIntegerRouteKey($value) ? [$value] : []);
        }

        // The model has no column type for non-key fields, so PostgreSQL can reject an out-of-range value.
        return $query->where($field, $value);
    }

    /**
     * Determine if the given value could address a row in an integer key column.
     */
    protected function isValidIntegerRouteKey(mixed $value): bool
    {
        if (! is_string($value)) {
            return is_int($value);
        }

        if (filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return true;
        }

        $normalized = preg_replace('/^(\s*[+-]?)0+(?=\d)/', '$1', $value);

        return $normalized !== $value && filter_var($normalized, FILTER_VALIDATE_INT) !== false;
    }

    /**
     * Get the default foreign key name for the model.
     */
    public function getForeignKey(): string
    {
        return self::snakeModelName() . '_' . $this->getKeyName();
    }

    /**
     * Get the snake-case model name shared by foreign keys and joining tables.
     */
    private static function snakeModelName(): string
    {
        return self::$snakeModelNames[static::class] ??= Str::snake(class_basename(static::class));
    }

    /**
     * Get the number of models to return per page.
     */
    public function getPerPage(): int
    {
        return $this->perPage;
    }

    /**
     * Set the number of models to return per page.
     *
     * @return $this
     */
    public function setPerPage(int $perPage): static
    {
        $this->perPage = $perPage;

        return $this;
    }

    /**
     * Determine if the model is soft deletable.
     */
    public static function isSoftDeletable(): bool
    {
        return static::$isSoftDeletable[static::class] ??= isset(class_uses_recursive(static::class)[SoftDeletes::class]);
    }

    /**
     * Determine if the model is prunable.
     */
    public static function isPrunable(): bool
    {
        return self::$isPrunable[static::class] ??= isset(class_uses_recursive(static::class)[Prunable::class]) || static::isMassPrunable();
    }

    /**
     * Determine if the model is mass prunable.
     */
    public static function isMassPrunable(): bool
    {
        return self::$isMassPrunable[static::class] ??= isset(class_uses_recursive(static::class)[MassPrunable::class]);
    }

    /**
     * Determine if lazy loading is disabled.
     */
    public static function preventsLazyLoading(): bool
    {
        return static::$modelsShouldPreventLazyLoading;
    }

    /**
     * Determine if relationships are being automatically eager loaded when accessed.
     */
    public static function isAutomaticallyEagerLoadingRelationships(): bool
    {
        return static::$modelsShouldAutomaticallyEagerLoadRelationships
            && ! CoroutineContext::get(self::AUTOMATIC_EAGER_LOADING_SUPPRESSED_CONTEXT_KEY, false);
    }

    /**
     * Determine if discarding guarded attribute fills is disabled.
     */
    public static function preventsSilentlyDiscardingAttributes(): bool
    {
        return static::$modelsShouldPreventSilentlyDiscardingAttributes;
    }

    /**
     * Determine if accessing missing attributes is disabled.
     *
     * @throws RuntimeException Always - reading a missing attribute on a retrieved model always throws in Hypervel
     */
    #[Unsupported('Reading a missing attribute on a retrieved model always throws.')]
    public static function preventsAccessingMissingAttributes(): never
    {
        throw new RuntimeException(
            'Model::preventsAccessingMissingAttributes() is not supported in Hypervel. '
            . 'Reading a missing attribute on a retrieved model always throws, so remove this check.'
        );
    }

    /**
     * Get the broadcast channel route definition that is associated with the given entity.
     */
    public function broadcastChannelRoute(): string
    {
        return str_replace('\\', '.', $this::class) . '.{' . Str::camel(class_basename($this)) . '}';
    }

    /**
     * Get the broadcast channel name that is associated with the given entity.
     */
    public function broadcastChannel(): string
    {
        return str_replace('\\', '.', $this::class) . '.' . $this->getKey();
    }

    /**
     * Flush cached guardable column metadata.
     */
    public static function flushGuardableColumns(): void
    {
        static::$guardableColumns = [];
    }

    /**
     * Flush local scope caches.
     */
    private static function flushScopeCaches(): void
    {
        static::$scopeMethodAttributes = [];
        static::$legacyScopeMethods = [];
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$resolver = null;
        static::$dispatcher = null;
        static::$booting = [];
        static::$booted = [];
        static::$bootFailures = [];
        static::$bootedCallbacks = [];
        static::$traitInitializers = [];
        static::$globalScopes = [];
        static::$resolvesDefaultConnections = [];
        static::$initialStates = [];
        static::$clonesNewInstances = [];
        self::$supportsArrayBatches = [];
        self::$verifiedPrototypes = [];
        static::$defaultRowHydration = [];
        static::$defaultEventFiring = [];
        static::$defaultInstanceSetup = [];
        static::$defaultUpdateChanges = [];
        static::$defaultOwnerTouching = [];
        static::$derivedTables = [];
        self::$snakeModelNames = [];
        static::$defaultRecursionGuards = [];
        static::$defaultRelationSerialization = [];
        static::$defaultCollectionSerialization = [];
        static::$classAttributes = [];
        static::$explicitPrimaryKeySettings = [];
        static::$guessedResources = [];
        static::$resourceAttributes = [];
        self::flushScopeCaches();
        static::$modelsShouldPreventLazyLoading = false;
        static::$modelsShouldAutomaticallyEagerLoadRelationships = false;
        static::$lazyLoadingViolationCallback = null;
        static::$modelsShouldPreventSilentlyDiscardingAttributes = false;
        static::$discardedAttributeViolationCallback = null;
        static::$resolvedBuilderClasses = [];
        static::$isSoftDeletable = [];
        static::$isPrunable = [];
        static::$isMassPrunable = [];
        static::$resolvedCollectionClasses = [];
        static::$relationResolvers = [];
        static::$defaultRelationResolvers = [];
        static::flushGuardableColumns();
        static::$snakeAttributes = true;
        static::$mutatorCache = [];
        static::$attributeMutatorCache = [];
        static::$getAttributeMutatorCache = [];
        static::$setAttributeMutatorCache = [];
        static::$attributeMethodNames = [];
        self::$snakeRelationNames = [];
        static::$defaultAttributeReads = [];
        static::$directAttributes = [];
        static::$defaultRelationReads = [];
        static::$directRelations = [];
        static::$defaultKeyCasts = [];
        static::$defaultAttributeWrites = [];
        static::$directWrites = [];
        static::$defaultAttributeComparisons = [];
        static::$defaultCastSerialization = [];
        static::$defaultDateSerialization = [];
        static::$defaultDateFormats = [];
        static::$defaultDateStorage = [];
        static::$defaultDirtyChecks = [];
        static::$defaultChangeSync = [];
        static::$serializationPlans = [];
        static::$declaredCasts = [];
        static::$casterCache = [];
        static::$castTypeCache = [];
        static::$encrypter = null;
    }

    /**
     * Dynamically retrieve attributes on the model.
     */
    public function __get(string $key): mixed
    {
        return $this->getAttribute($key);
    }

    /**
     * Dynamically set attributes on the model.
     */
    public function __set(string $key, mixed $value): void
    {
        $this->setAttribute($key, $value);
    }

    /**
     * Determine if the given attribute exists.
     *
     * @param mixed $offset
     */
    public function offsetExists($offset): bool
    {
        // getAttribute() takes a string. An integer offset names the attribute its string form does, as an array key would.
        if (is_int($offset)) {
            $offset = (string) $offset;
        }

        // Stored attributes and direct relation reads cannot report this name as missing.
        if (array_key_exists($offset, $this->attributes)
            || ! $this->exists
            || $this->wasRecentlyCreated
            || (array_key_exists($offset, $this->relations)
                && (static::$directRelations[static::class][$offset] ?? $this->readsRelationDirectly($offset))
                && ! array_key_exists($offset, $this->casts)
                && $offset !== $this->primaryKey)) {
            return $this->getAttribute($offset) !== null;
        }

        $check = CoroutineContext::get(self::EXISTENCE_CHECK_CONTEXT_KEY)
            ?? CoroutineContext::set(self::EXISTENCE_CHECK_CONTEXT_KEY, new ExistenceCheckState);
        $previousModel = $check->model;
        $previousKey = $check->key;
        $check->model = $this;
        $check->key = $offset;

        try {
            return $this->getAttribute($offset) !== null;
        } finally {
            $check->model = $previousModel;
            $check->key = $previousKey;
        }
    }

    /**
     * Get the value for a given offset.
     *
     * @param mixed $offset
     */
    public function offsetGet($offset): mixed
    {
        return $this->getAttribute(is_int($offset) ? (string) $offset : $offset);
    }

    /**
     * Set the value for a given offset.
     *
     * @param mixed $offset
     * @param mixed $value
     */
    public function offsetSet($offset, $value): void
    {
        $this->setAttribute($offset, $value);
    }

    /**
     * Unset the value for a given offset.
     *
     * @param mixed $offset
     */
    public function offsetUnset($offset): void
    {
        unset($this->attributes[$offset]);

        // Unsetting a key on an empty array allocates a table. Each cast cache owns its stored values.
        if ($this->relations !== []) {
            unset($this->relations[$offset]);
        }

        if ($this->attributeCastCache !== []) {
            unset($this->attributeCastCache[$offset], $this->attributeCastStoredValues[$offset]);
        }

        if ($this->classCastCache !== []) {
            unset($this->classCastCache[$offset], $this->classCastStoredValues[$offset]);
        }
    }

    /**
     * Determine if an attribute or relation exists on the model.
     */
    public function __isset(string $key): bool
    {
        return $this->offsetExists($key);
    }

    /**
     * Unset an attribute on the model.
     */
    public function __unset(string $key): void
    {
        $this->offsetUnset($key);
    }

    /**
     * Handle dynamic method calls into the model.
     *
     * @param array<int, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (in_array($method, ['increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly'])) {
            return $this->{$method}(...$parameters);
        }

        if ($resolver = $this->relationResolver(static::class, $method)) {
            return $resolver($this);
        }

        if (str_starts_with($method, 'through')
            && method_exists($this, $relationMethod = (new SupportStringable($method))->after('through')->lcfirst()->toString())) {
            return $this->through($relationMethod);
        }

        return $this->forwardCallTo($this->newQuery(), $method, $parameters);
    }

    /**
     * Handle dynamic static method calls into the model.
     *
     * @param array<int, mixed> $parameters
     */
    public static function __callStatic(string $method, array $parameters): mixed
    {
        if (static::isScopeMethodWithAttribute($method)) {
            return static::query()->{$method}(...$parameters);
        }

        return (new static)->{$method}(...$parameters);
    }

    /**
     * Convert the model to its string representation.
     */
    public function __toString(): string
    {
        return $this->escapeWhenCastingToString
            ? e($this->toJson())
            : $this->toJson();
    }

    /**
     * Indicate that the object's string representation should be escaped when __toString is invoked.
     *
     * @return $this
     */
    public function escapeWhenCastingToString(bool $escape = true): static
    {
        $this->escapeWhenCastingToString = $escape;

        return $this;
    }

    /**
     * Prepare the object for serialization.
     *
     * @return array<int, string>
     */
    public function __sleep(): array
    {
        $this->mergeAttributesFromCachedCasts();

        $this->classCastCache = [];
        $this->classCastStoredValues = [];
        $this->attributeCastCache = [];
        $this->attributeCastStoredValues = [];
        $this->flushCastCaches();
        $this->relationAutoloadCallback = null;
        $this->relationAutoloadContext = null;

        // Unlike Laravel, this names every stored property, including a subclass's private ones under
        // PHP's own keys, without running property hooks. Virtual properties store nothing, so the
        // array cast leaves them out. Protected names stay plain, as Laravel returns them, so
        // overrides that filter parent::__sleep() by name keep working.
        return array_map(
            static fn (string $key): string => str_starts_with($key, "\0*\0") ? substr($key, 3) : $key,
            array_keys((array) $this),
        );
    }

    /**
     * When a model is being unserialized, check if it needs to be booted.
     */
    public function __wakeup(): void
    {
        $this->bootIfNotBooted();

        $this->initializeTraits();

        $this->initializeModelAttributes();

        $this->modelInitialized = true;

        if (static::isAutomaticallyEagerLoadingRelationships()) {
            $this->withRelationshipAutoloading();
        }
    }
}
