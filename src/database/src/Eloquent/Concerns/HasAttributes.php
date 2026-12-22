<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use BackedEnum;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException as BrickMathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeImmutable;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsInboundAttributes;
use Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute;
use Hypervel\Contracts\Encryption\Encrypter as EncrypterContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Eloquent\Attributes\Appends;
use Hypervel\Database\Eloquent\Attributes\DateFormat;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Casts\AsArrayObject;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Casts\AsCollection;
use Hypervel\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEncryptedCollection;
use Hypervel\Database\Eloquent\Casts\AsEnumArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEnumCollection;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Casts\Json;
use Hypervel\Database\Eloquent\InvalidCastException;
use Hypervel\Database\Eloquent\JsonEncodingException;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SerializationPass;
use Hypervel\Database\Eloquent\SerializationPlan;
use Hypervel\Database\LazyLoadingViolationException;
use Hypervel\Engine\Coroutine;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Exceptions\MathException;
use Hypervel\Support\Facades\Crypt;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Hash;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use InvalidArgumentException;
use JsonException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameter;
use Stringable;
use UnitEnum;
use ValueError;

use function abs;
use function array_combine;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_replace;
use function array_shift;
use function array_slice;
use function array_unique;
use function array_values;
use function call_user_func;
use function checkdate;
use function class_exists;
use function constant;
use function count;
use function ctype_lower;
use function date_default_timezone_get;
use function enum_exists;
use function explode;
use function filter_var;
use function func_get_args;
use function func_num_args;
use function get_class_methods;
use function gmdate;
use function Hypervel\Support\enum_from;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_resource;
use function is_string;
use function is_subclass_of;
use function json_last_error_msg;
use function lcfirst;
use function method_exists;
use function preg_match;
use function preg_match_all;
use function serialize;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strtolower;
use function strtotime;
use function substr;
use function trim;
use function var_export;

trait HasAttributes
{
    /**
     * The model's attributes.
     *
     * @var array<array-key, mixed>
     */
    protected array $attributes = [];

    /**
     * The model attribute's original state.
     *
     * @var array<array-key, mixed>
     */
    protected array $original = [];

    /**
     * The changed model attributes.
     *
     * @var array<array-key, mixed>
     */
    protected array $changes = [];

    /**
     * The previous state of the changed model attributes.
     *
     * @var array<array-key, mixed>
     */
    protected array $previous = [];

    /**
     * The attributes that should be cast.
     *
     * A cast may be declared as [$cast, ...$arguments], which the model normalizes to a string when it is constructed.
     *
     * @var array<array-key, list{string, ...<int|string>}|string>
     */
    protected array $casts = [];

    /**
     * The attributes that have been cast using custom classes.
     *
     * @var array<array-key, mixed>
     */
    protected array $classCastCache = [];

    /**
     * The stored attributes each cached class cast was created from or last wrote.
     *
     * @var array<array-key, array<array-key, mixed>>
     */
    protected array $classCastStoredValues = [];

    /**
     * The attributes that have been cast using "Attribute" return type mutators.
     *
     * @var array<array-key, mixed>
     */
    protected array $attributeCastCache = [];

    /**
     * The stored attributes each cached accessor was created from or last wrote.
     *
     * @var array<array-key, array<array-key, mixed>>
     */
    protected array $attributeCastStoredValues = [];

    /**
     * The cached merged casts array for this instance.
     *
     * @var null|array<array-key, string>
     */
    protected ?array $mergedCastsCache = null;

    /**
     * The cached results of cast metadata predicate methods for this instance.
     *
     * Keyed by predicate name then attribute name. Cleared whenever cast state
     * mutates via flushCastCaches().
     *
     * @var array{castType?: array<array-key, string>, ...<string, array<array-key, bool>>}
     */
    protected array $castMetadataCache = [];

    /**
     * The built-in, primitive cast types supported by Eloquent.
     *
     * @var string[]
     */
    protected static array $primitiveCastTypes = [
        'array',
        'bool',
        'boolean',
        'collection',
        'custom_datetime',
        'date',
        'datetime',
        'decimal',
        'double',
        'encrypted',
        'encrypted:array',
        'encrypted:collection',
        'encrypted:json',
        'encrypted:object',
        'float',
        'hashed',
        'immutable_date',
        'immutable_datetime',
        'immutable_custom_datetime',
        'int',
        'integer',
        'json',
        'json:unicode',
        'object',
        'real',
        'string',
        'timestamp',
    ];

    /**
     * The storage format of the model's date columns.
     */
    protected ?string $dateFormat = null;

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<string>
     */
    protected array $appends = [];

    /**
     * Indicates whether attributes are snake cased on arrays.
     */
    public static bool $snakeAttributes = true;

    /**
     * The cache of the mutated attributes for each class.
     *
     * @var array<class-string, list<string>>
     */
    protected static array $mutatorCache = [];

    /**
     * The cache of the "Attribute" return type marked mutated attributes for each class.
     *
     * @var array<class-string, array<string, bool>>
     */
    protected static array $attributeMutatorCache = [];

    /**
     * The cache of the "Attribute" return type marked mutated, gettable attributes for each class.
     *
     * @var array<class-string, array<string, bool>>
     */
    protected static array $getAttributeMutatorCache = [];

    /**
     * The cache of the "Attribute" return type marked mutated, settable attributes for each class.
     *
     * @var array<class-string, array<string, bool>>
     */
    protected static array $setAttributeMutatorCache = [];

    /**
     * The limit for each class's attribute lookups and the shared relation name table.
     */
    protected const int MAX_ATTRIBUTE_LOOKUPS = 1024;

    /**
     * The methods a class must inherit unchanged for direct conversion of primitive casts.
     */
    protected const array CAST_SERIALIZATION_METHODS = [
        'castAttribute', 'getCastType', 'hasCast', 'isEncryptedCastable', 'isEnumCastable', 'isClassCastable', 'isClassSerializable',
    ];

    /**
     * The getters that decide the key's cast when the model's own casts give it none.
     *
     * A class with its own version of either is asked for its key's cast. Every other attribute does without them.
     */
    protected const array KEY_CAST_METHODS = ['getKeyType', 'getIncrementing'];

    /**
     * The mark of a directly read attribute whose class has a key getter of its own.
     *
     * A read is too frequent to look that up per class, so the remembered answer for the name carries it.
     */
    protected const int DIRECT_WITH_KEY_GETTERS = 2;

    /**
     * The mark of a timestamp column that has no accessor, which is read as a date while the model uses timestamps.
     *
     * It is falsy, so every other direct read passes it over without a check of its own.
     */
    protected const int DIRECT_TIMESTAMP = 0;

    /**
     * The cast and date checks that a direct write and a direct comparison both do without.
     */
    protected const array ATTRIBUTE_CAST_METHODS = [
        'isDateAttribute', 'isDateCastable', 'hasCast', 'getCasts', 'getCastType', 'isEnumCastable', 'isClassCastable',
        'isEncryptedCastable', 'getDates', 'getCreatedAtColumn', 'getUpdatedAtColumn', 'getKeyName',
    ];

    /**
     * The methods a class must inherit unchanged for its attributes to be written without the mutator, date and cast checks.
     */
    protected const array ATTRIBUTE_WRITE_METHODS = [
        ...self::ATTRIBUTE_CAST_METHODS, 'hasSetMutator', 'hasAttributeSetMutator', 'isJsonCastable', 'parseCasterClass',
    ];

    /**
     * The methods a class must inherit unchanged for its changed attributes to be compared without the date and cast checks.
     */
    protected const array ATTRIBUTE_COMPARISON_METHODS = [
        ...self::ATTRIBUTE_CAST_METHODS, 'isDateCastableWithCustomFormat', 'castAttribute', 'isClassComparable',
    ];

    /**
     * The kind of each cast that is written or compared without the cast checks.
     *
     * Only these exact spellings qualify. Any other cast takes the checks.
     */
    protected const array DIRECT_CASTS = [
        'int' => 'int', 'integer' => 'int', 'float' => 'float', 'double' => 'float', 'real' => 'float',
        'string' => 'string', 'bool' => 'bool', 'boolean' => 'bool',
        'date' => 'date', 'datetime' => 'date', 'immutable_date' => 'date', 'immutable_datetime' => 'date',
        'array' => 'json', 'json' => 'json', 'json:unicode' => 'json', 'object' => 'json', 'collection' => 'json',
    ];

    /**
     * The methods a class must inherit unchanged for its stored dates to be serialized without date instances.
     */
    protected const array DATE_SERIALIZATION_METHODS = ['asDateTime', 'serializeDate', 'isStandardDateFormat'];

    /**
     * The studly and camel method spellings of each class's attribute names.
     *
     * Attribute names can come from query results and input, so each class caches a
     * limited number of them, and its mutator caches are trimmed with them.
     *
     * @var array<class-string, array<string, array{studly: string, camel: string}>>
     */
    protected static array $attributeMethodNames = [];

    /**
     * The snake-case spellings of relation names, shared across model classes.
     *
     * @var array<string, string>
     */
    private static array $snakeRelationNames = [];

    /**
     * The normalized casts declared by each model class.
     *
     * @var array<class-string, array<array-key, string>>
     */
    protected static array $declaredCasts = [];

    /**
     * The cache of the resolved custom caster class instances.
     *
     * @var array<class-string, array<string, object>>
     */
    protected static array $casterCache = [];

    /**
     * The cache of the converted cast types.
     *
     * @var array<string, string>
     */
    protected static array $castTypeCache = [];

    /**
     * Whether each class reads stored attributes with the framework's own accessor and cast methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultAttributeReads = [];

    /**
     * The attribute names of each class that are read without an accessor.
     *
     * A name of a class with a key getter of its own holds the mark in place of true, and a timestamp column its own.
     *
     * @var array<class-string, array<string, bool|int>>
     */
    protected static array $directAttributes = [];

    /**
     * Whether each class finds a loaded relation with the framework's own attribute and relation methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultRelationReads = [];

    /**
     * The names of each class that are read as a loaded relation without an accessor.
     *
     * @var array<class-string, array<string, bool>>
     */
    protected static array $directRelations = [];

    /**
     * Whether each class gets its key's cast from the framework's own key type and incrementing getters.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultKeyCasts = [];

    /**
     * Whether each class writes attributes with the framework's own mutator, date and cast checks.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultAttributeWrites = [];

    /**
     * The attribute names of each class that are written without a mutator.
     *
     * @var array<class-string, array<string, bool>>
     */
    protected static array $directWrites = [];

    /**
     * Whether each class compares changed attributes with the framework's own date and cast checks.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultAttributeComparisons = [];

    /**
     * Whether each class serializes cast attributes with the framework's own cast methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultCastSerialization = [];

    /**
     * Whether each class serializes dates with the framework's own conversion methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultDateSerialization = [];

    /**
     * Whether each class gets its date format from its own property or its connection's name with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultDateFormats = [];

    /**
     * Whether each class converts dates for storage with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultDateStorage = [];

    /**
     * Whether each class works out its changed attributes with the framework's own methods.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultDirtyChecks = [];

    /**
     * Whether each class stores its saved changes with the framework's own method.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultChangeSync = [];

    /**
     * The serialization plan of each class, or false for a class that converts through the general methods.
     *
     * @var array<class-string, false|SerializationPlan>
     */
    protected static array $serializationPlans = [];

    /**
     * The encrypter instance that is used to encrypt attributes.
     */
    public static ?EncrypterContract $encrypter = null;

    /**
     * Initialize the trait.
     */
    #[Initialize]
    protected function initializeHasAttributes(): void
    {
        if ($this->modelClassAttributesInitialized) {
            return;
        }

        $propertyCasts = $this->casts;
        $methodCasts = $this->casts();
        $casts = self::mergeAttributeMaps($propertyCasts, $methodCasts);
        $normalized = $this->ensureCastsAreStringValues($casts);
        $this->casts = $normalized;

        static::$declaredCasts[static::class] ??= self::declaredCastTypes($casts, $methodCasts, $normalized);

        /** @var null|string $dateFormat */
        $dateFormat = static::resolveClassAttribute(DateFormat::class, 'format');

        /** @var null|Table $table */
        $table = static::resolveClassAttribute(Table::class);

        $this->dateFormat ??= $dateFormat ?? $table?->dateFormat;

        $this->mergeAppends(static::resolveClassAttribute(Appends::class, 'columns') ?? []);

        $this->flushCastCaches();
    }

    /**
     * Preserve numeric column names without copying a shared array when only one side has values.
     *
     * @template TValue
     *
     * @param array<array-key, TValue> $defaults
     * @param array<array-key, TValue> $overrides
     * @return array<array-key, TValue>
     */
    private static function mergeAttributeMaps(array $defaults, array $overrides): array
    {
        if ($defaults === []) {
            return $overrides;
        }

        return $overrides === [] ? $defaults : array_replace($defaults, $overrides);
    }

    /**
     * Identify the casts that can be shared without retaining runtime arguments.
     *
     * @param array<array-key, list{string, ...<int|string>}|string|Stringable> $casts
     * @param array<array-key, list{string, ...<int|string>}|string|Stringable> $methodCasts
     * @param array<array-key, string> $normalized
     * @return array<array-key, string>
     */
    private static function declaredCastTypes(array $casts, array $methodCasts, array $normalized): array
    {
        if ($casts === [] || ! static::inheritsModelMethods(['ensureCastsAreStringValues'])) {
            return [];
        }

        // A constructor or trait initializer may have already changed the casts property.
        // Compare before normalization so a Stringable declaration is converted only once.
        $defaults = (new ReflectionProperty(static::class, 'casts'))->getDefaultValue() ?? [];
        $declared = self::mergeAttributeMaps($defaults, $methodCasts);

        // A reference in a declaration must not let later changes admit runtime casts to worker caches.
        $types = [];

        foreach ($casts as $key => $cast) {
            if (($declared[$key] ?? null) === $cast) {
                $types[$key] = $normalized[$key];
            }
        }

        return $types;
    }

    /**
     * Convert the model's attributes to an array.
     *
     * @return array<array-key, mixed>
     *
     * @phpstan-impure Accessors and casts can change the model, such as by loading a relation.
     */
    public function attributesToArray(): array
    {
        // Unlike Laravel, a class that inherits the methods these steps call converts through its serialization
        // plan, for speed: the plan holds what the steps below work out again for every model.
        // Known cost: a class the plan refuses pays for this lookup on every model before it takes those steps.
        $plan = static::$serializationPlans[static::class] ?? $this->compileSerializationPlan();

        if ($plan !== false) {
            return $this->plannedAttributesToArray($plan);
        }

        // If an attribute is a date, we will cast it to a string after converting it
        // to a DateTime / Carbon instance. This is so we will get some consistent
        // formatting while accessing attributes vs. arraying / JSONing a model.
        $attributes = $this->addDateAttributesToArray(
            $attributes = $this->getArrayableAttributes()
        );

        $attributes = $this->addMutatedAttributesToArray(
            $attributes,
            $mutatedAttributes = $this->getMutatedAttributes()
        );

        // Next we will handle any casts that have been setup for this model and cast
        // the values to their appropriate type. If the attribute has a mutator we
        // will not perform the cast on those attributes to avoid any confusion.
        $attributes = $this->addCastAttributesToArray(
            $attributes,
            $mutatedAttributes
        );

        // Here we will grab all of the appended, calculated attributes to this model
        // as these attributes may not be in the attributes array, but are run
        // when we need to array or JSON the model for convenience to the coder.
        foreach ($this->getArrayableAppends() as $key) {
            $attributes[$key] = $this->mutateAttributeForArray($key, $this->getAttributeFromArray($key));
        }

        return $attributes;
    }

    /**
     * Compile the serialization plan for the class, or return false when it converts through the general methods.
     */
    private function compileSerializationPlan(): SerializationPlan|false
    {
        // A model can be converted from its class's boot hooks, where another instance cannot be built yet.
        if (isset(static::$booting[static::class])) {
            return false;
        }

        // The plan does without every method named here.
        if (! static::inheritsModelMethods([
            'getArrayableAttributes', 'getArrayableItems', 'getAttributes', 'mergeAttributesFromCachedCasts', 'mergeAttributesFromClassCasts',
            'mergeAttributesFromAttributeCasts', 'getHidden', 'getVisible',
            'getMutatedAttributes', 'addDateAttributesToArray', 'addMutatedAttributesToArray', 'addCastAttributesToArray', 'getArrayableAppends',
        ])) {
            return static::$serializationPlans[static::class] = false;
        }

        $constructor = new ReflectionMethod(static::class, '__construct');

        // The class's own settings are read from a new instance, which the model has to be able to build.
        if ($constructor->isPrivate() || $constructor->getNumberOfRequiredParameters() > 0) {
            return static::$serializationPlans[static::class] = false;
        }

        // A constructor or initializer can convert the model it is building, which would start this compile
        // again without end. Until its plan exists, the class converts through the general methods.
        static::$serializationPlans[static::class] = false;

        $model = new static;
        $defaultDateSerialization = static::$defaultDateSerialization[static::class] ??= static::inheritsModelMethods(self::DATE_SERIALIZATION_METHODS);
        $timestamps = null;

        // Pivots and other models with dynamic date columns resolve them on each instance.
        if (static::inheritsModelMethods(['getDates', 'usesTimestamps', 'getCreatedAtColumn', 'getUpdatedAtColumn'])) {
            $timestamps = [];

            foreach ([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] as $column) {
                if ($column !== null) {
                    $timestamps[$column] = null;
                }
            }
        }

        $comparesCastProperties = static::inheritsModelMethods(
            ['getCasts', 'getIncrementing', 'getKeyName', 'getKeyType', 'uniqueIds', 'usesUniqueIds'],
            [HasUniqueStringIds::class],
        );

        // Custom getters may need the loaded row or a pivot's parent. Use the property defaults
        // as a candidate only. The live model's casts must match before it can reuse this plan.
        if ($comparesCastProperties) {
            $casts = $model->getCasts();
        } else {
            $casts = $model->primaryKey !== null && $this->getIncrementing()
                ? array_replace([$model->primaryKey => $model->keyType], $model->casts)
                : $model->casts;
        }

        return static::$serializationPlans[static::class] = new SerializationPlan(
            // @phpstan-ignore argument.type (The model normalized its casts during construction.)
            casts: $casts,
            comparesCastProperties: $comparesCastProperties,
            // @phpstan-ignore argument.type (The model normalized its casts during construction.)
            declaredCasts: $model->casts,
            incrementing: $model->incrementing,
            primaryKey: $model->primaryKey,
            keyType: $model->keyType,
            usesUniqueIds: $model->usesUniqueIds,
            hidden: $model->hidden,
            visible: $model->visible,
            timestamps: $timestamps,
            // The accessors are found on the model being converted, as the general methods find them: finding
            // them calls each method that builds one, and such a method can read its model.
            mutated: $this->getMutatedAttributes(),
            defaultCastSerialization: static::$defaultCastSerialization[static::class] ??= static::inheritsModelMethods(self::CAST_SERIALIZATION_METHODS),
            defaultDateSerialization: $defaultDateSerialization,
            sharesDateFormats: $defaultDateSerialization
                && static::inheritsModelMethods(['serializesStoredDatesDirectly'])
                && $model->usesDefaultDateFormatResolution(),
            inheritsConnectionName: static::inheritsModelMethods(['getConnectionName']),
            inheritsAttributesToArray: static::inheritsModelMethods(['attributesToArray']),
        );
    }

    /**
     * Serialize rows that share one plan, visibility list and set of timestamp columns.
     *
     * @internal
     *
     * @param array<int, array<array-key, mixed>> $rows
     * @param array<array-key, array<int, ?Model>> $relations
     * @return array<int, array<array-key, mixed>>
     */
    public function serializeAttributeRows(array $rows, SerializationPlan $plan, array $relations, ?SerializationPass $pass): array
    {
        $visible = $this->visible === $plan->visible ? $plan->visibleKeys : array_flip($this->visible);
        $hidden = $this->hidden === $plan->hidden ? $plan->hiddenKeys : array_flip($this->hidden);
        $dates = $plan->dates;

        if ($dates !== [] && (! $this->timestamps || static::isIgnoringTimestamps(static::class))) {
            $dates = array_filter($dates, static fn (?string $cast): bool => $cast !== null);
        }

        $direct = null;
        $converted = [];

        foreach ($rows as $index => $row) {
            if ($visible !== []) {
                $row = array_intersect_key($row, $visible);
            }

            if ($hidden !== []) {
                $row = array_diff_key($row, $hidden);
            }

            foreach ($dates as $key => $cast) {
                if (! isset($row[$key])) {
                    continue;
                }

                $value = $row[$key];

                // Resolve the connection's format only when the batch contains a stored date.
                if ($direct !== false && is_string($value)
                    && ($serialized = static::serializeStoredDate($value)) !== null
                    && ($direct ??= $this->serializesStoredDatesDirectly())) {
                    $row[$key] = $serialized;

                    continue;
                }

                $row[$key] = $this->serializeFallbackDate($value, $cast, $pass);
            }

            foreach ($plan->scalars as $key => $cast) {
                if (! isset($row[$key])) {
                    continue;
                }

                $value = $row[$key];

                if ($cast === SerializationPlan::INTEGER) {
                    if (! is_int($value)) {
                        $row[$key] = (int) $value;
                    }
                } elseif ($cast === SerializationPlan::BOOLEAN) {
                    if (! is_bool($value)) {
                        $row[$key] = (bool) $value;
                    }
                } elseif (! is_string($value)) {
                    $row[$key] = (string) $value;
                }
            }

            foreach ($relations as $name => $owners) {
                $this->relations[$name] = $owners[$index];
            }

            // Model::toArray() renumbers numeric attributes even when there are no relations.
            $converted[$index] = array_merge($row, $relations === [] ? [] : $this->relationsToArrayWithin($pass));
        }

        return $converted;
    }

    /**
     * Convert the model's attributes to an array with its class's serialization plan.
     *
     * @param null|SerializationPass $pass the pass the caller runs in, when it has it at hand
     * @return array<array-key, mixed>
     */
    private function plannedAttributesToArray(SerializationPlan $plan, ?SerializationPass $pass = null): array
    {
        // The plan's keys follow from the casts, so a model whose casts were changed gets the plan for those.
        // Every other setting a model can change is read from the model below.
        if ($plan->comparesCastProperties
            ? $this->casts !== $plan->declaredCasts || $this->incrementing !== $plan->incrementing || $this->primaryKey !== $plan->primaryKey
                || $this->keyType !== $plan->keyType || $this->usesUniqueIds !== $plan->usesUniqueIds
            : ($casts = $this->getCasts()) !== $plan->casts) {
            $plan = $plan->forCasts($casts ?? $this->getCasts());
        }

        // A cached cast can write to other columns, so it is merged first, as getAttributes() does.
        if ($this->classCastCache !== [] || $this->attributeCastCache !== []) {
            $this->mergeAttributesFromCachedCasts();
        }

        // The model's own hidden and visible names apply, as in getArrayableItems().
        // Known difference: these and the casts above are read once, before any attribute code runs. An accessor
        // that changes them on its own model while it is converted is not followed, here or for the appends below.
        $visible = $this->visible;
        $hidden = $this->hidden;

        $attributes = $this->attributes;

        if ($visible !== []) {
            $visible = $visible === $plan->visible ? $plan->visibleKeys : array_flip($visible);
            $attributes = array_intersect_key($attributes, $visible);
        }

        if ($hidden !== []) {
            $hidden = $hidden === $plan->hidden ? $plan->hiddenKeys : array_flip($hidden);
            $attributes = array_diff_key($attributes, $hidden);
        }

        if ($plan->timestamps === null) {
            $attributes = $this->addDateAttributesToArray($attributes);
        }

        if ($plan->dates !== []) {
            $pass ??= SerializationPass::current();
            $ignoresTimestamps = null;
            // serializesStoredDatesDirectly() decides this. For a class that leaves the decision to the
            // answers a pass holds, they are read here by that method's rule, so keep the two in step.
            $shares = $plan->sharesDateFormats && ! $this->dateFormat;
            $direct = $shares && $pass?->createsDefaultDates === false ? false : null;

            foreach ($plan->dates as $key => $cast) {
                if (! isset($attributes[$key])) {
                    continue;
                }

                // A timestamp column without a cast is only a date while the model uses its timestamps.
                if ($cast === null
                    && ($ignoresTimestamps ??= ! $this->timestamps || ($pass === null
                        ? static::isIgnoringTimestamps(static::class)
                        : $pass->ignoresTimestamps[static::class] ??= static::isIgnoringTimestamps(static::class)))) {
                    continue;
                }

                $value = $attributes[$key];

                // The value's shape is checked first, as in addDateAttributesToArray(): a model
                // that holds no stored date must not need its connection's format.
                if ($direct !== false
                    && is_string($value)
                    && ($serialized = static::serializeStoredDate($value)) !== null
                    && ($direct ??= ($shares && $pass?->createsDefaultDates
                        // The property can hold an enum, and a class can name its connection in the getter.
                        ? $pass->standardDateFormats[
                            $plan->inheritsConnectionName && is_string($this->connection) ? $this->connection : $this->getConnectionName() ?? ''
                        ] ?? null
                        : null) ?? $this->serializesStoredDatesDirectly())) {
                    $attributes[$key] = $serialized;

                    continue;
                }

                $attributes[$key] = $this->serializeFallbackDate($value, $cast, $pass);
            }
        }

        // Writing even an unchanged value can make PHP copy the entire row.
        foreach ($plan->scalars as $key => $cast) {
            if (! isset($attributes[$key])) {
                continue;
            }

            $value = $attributes[$key];

            if ($cast === SerializationPlan::INTEGER) {
                if (! is_int($value)) {
                    $attributes[$key] = (int) $value;
                }
            } elseif ($cast === SerializationPlan::BOOLEAN) {
                if (! is_bool($value)) {
                    $attributes[$key] = (bool) $value;
                }
            } elseif (! is_string($value)) {
                $attributes[$key] = (string) $value;
            }
        }

        foreach ($plan->mutated as $key) {
            if (array_key_exists($key, $attributes)) {
                $attributes[$key] = $this->mutateAttributeForArray($key, $attributes[$key]);
            }
        }

        foreach ($plan->remainingCasts as $key => $cast) {
            if (array_key_exists($key, $attributes)) {
                $attributes[$key] = $this->castAttributeForArray((string) $key, $cast, $attributes[$key], $plan->defaultCastSerialization);
            }
        }

        // The appended accessors that are not left out, as getArrayableAppends() gives them.
        // Known difference: a name listed twice runs its accessor twice, where that method lists it once.
        foreach ($this->appends as $key) {
            if (! isset($hidden[$key]) && ($visible === [] || isset($visible[$key]))) {
                $attributes[$key] = $this->mutateAttributeForArray($key, $this->getAttributeFromArray($key));
            }
        }

        return $attributes;
    }

    /**
     * Add the date attributes to the attributes array.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    protected function addDateAttributesToArray(array $attributes): array
    {
        $direct = null;

        foreach ($this->getDates() as $key) {
            if (is_null($key) || ! isset($attributes[$key])) {
                continue;
            }

            $value = $attributes[$key];

            // Unlike Laravel, a stored UTC timestamp becomes its JSON form without a date instance,
            // since parsing and formatting one per date dominated the cost of serializing a model.
            // The value's shape is checked first: other date forms never need the connection's format.
            if ($direct !== false
                && is_string($value)
                && ($serialized = static::serializeStoredDate($value)) !== null
                && ($direct ??= $this->serializesStoredDatesDirectly())) {
                $attributes[$key] = $serialized;

                continue;
            }

            $attributes[$key] = $this->serializeFallbackDate($value);
        }

        return $attributes;
    }

    /**
     * Determine whether the model class inherits each given method from the base model unchanged.
     *
     * A shortcut that skips overridable methods checks this first, so a class that customizes
     * one of them keeps the full path. Each list names every method its shortcut skips.
     *
     * @param list<string> $methods
     * @param list<trait-string> $traits framework traits whose own methods count as unchanged too
     */
    protected static function inheritsModelMethods(array $methods, array $traits = []): bool
    {
        // A class that uses this trait itself has no base model, and its own methods cannot be told from the trait's.
        if (static::class === self::class) {
            return false;
        }

        foreach ($methods as $method) {
            $reflection = new ReflectionMethod(static::class, $method);

            if ($reflection->class === self::class) {
                continue;
            }

            // An imported trait method reports the model as its class, so it is told by its file.
            foreach ($traits as $trait) {
                if ($reflection->getFileName() === (new ReflectionClass($trait))->getFileName()) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Determine whether stored UTC timestamps serialize to the same JSON without creating date instances.
     */
    protected function serializesStoredDatesDirectly(): bool
    {
        if (! (static::$defaultDateSerialization[static::class] ??= static::inheritsModelMethods(self::DATE_SERIALIZATION_METHODS))) {
            return false;
        }

        // The models of a collection share these answers, so a pass works each one out once.
        $pass = SerializationPass::current();
        $createsDefaultDates = $pass?->createsDefaultDates;

        if ($createsDefaultDates === null) {
            $createsDefaultDates = self::createsDefaultDates();

            if ($pass !== null) {
                $pass->createsDefaultDates = $createsDefaultDates;
            }
        }

        if (! $createsDefaultDates) {
            return false;
        }

        // A connection's format is shared by name. A model without a connection name follows the default
        // connection, which can change within a pass, and a model with its own format does not use the connection's.
        // plannedAttributesToArray() reads the two answers a pass holds by the same rule, and
        // serializeFallbackDate() repeats it to spare this method a call per model, so keep them in step.
        if ($pass === null
            || $this->dateFormat
            || ($connection = $this->getConnectionName()) === null
            || $connection === ''
            || ! (static::$defaultDateFormats[static::class] ?? $this->usesDefaultDateFormatResolution())) {
            return $this->getDateFormat() === 'Y-m-d H:i:s';
        }

        return $pass->standardDateFormats[$connection] ??= $this->getConnectionDateFormat() === 'Y-m-d H:i:s';
    }

    /**
     * Determine whether dates are created by the default date factory, in UTC and without a test clock.
     */
    private static function createsDefaultDates(): bool
    {
        return self::usesDefaultDateFactory()
            && date_default_timezone_get() === 'UTC'
            // Carbon consults a test clock on every parse, and a clock given as a closure can count on that.
            && ! CarbonImmutable::hasTestNow();
    }

    /**
     * Determine whether dates are created by the default date factory, with its default class and no handler.
     */
    private static function usesDefaultDateFactory(): bool
    {
        return Date::getFacadeRoot()::class === DateFactory::class && DateFactory::usesDefault();
    }

    /**
     * Determine whether the model stores a "Y-m-d H:i:s" UTC timestamp as it is given.
     */
    private function storesUtcTimestampsAsGiven(): bool
    {
        return self::createsDefaultDates() && $this->getDateFormat() === 'Y-m-d H:i:s';
    }

    /**
     * Determine whether the class gets its date format from its own property or its connection's name with the framework's own methods.
     */
    protected function usesDefaultDateFormatResolution(): bool
    {
        return static::$defaultDateFormats[static::class] ??= static::inheritsModelMethods(['getDateFormat', 'getConnectionDateFormat'])
            && $this->usesDefaultConnectionResolution();
    }

    /**
     * Serialize a stored "Y-m-d H:i:s" UTC timestamp, or return null when it needs the date parser.
     */
    protected static function serializeStoredDate(string $value): ?string
    {
        if (strlen($value) !== 19
            || preg_match('/^(?!0000)\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01]) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $value) !== 1) {
            return null;
        }

        // Only the last days of a month can be missing from it.
        if (($value[8] === '3' || ($value[8] === '2' && $value[9] === '9'))
            && ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        $value[10] = 'T';

        return $value . '.000000Z';
    }

    /**
     * Serialize a date that is not a stored UTC timestamp.
     */
    private function serializeFallbackDate(mixed $value, ?string $cast = null, ?SerializationPass $pass = null): string
    {
        // A stored timestamp in another zone converts to the same JSON without a date instance.
        if (is_string($value)
            && (static::$defaultDateSerialization[static::class] ??= static::inheritsModelMethods(self::DATE_SERIALIZATION_METHODS))) {
            $pass ??= SerializationPass::current();

            // In UTC a stored timestamp never reaches this method.
            if (! $pass?->createsDefaultDates) {
                $createsDefaultZoneDates = $pass?->createsDefaultZoneDates;

                if ($createsDefaultZoneDates === null) {
                    $createsDefaultZoneDates = date_default_timezone_get() !== 'UTC'
                        && self::usesDefaultDateFactory()
                        && ! CarbonImmutable::hasTestNow();

                    if ($pass !== null) {
                        $pass->createsDefaultZoneDates = $createsDefaultZoneDates;
                    }
                }

                // The value's shape is checked before the format: a date in another form must not need a connection.
                if ($createsDefaultZoneDates && static::serializeStoredDate($value) !== null) {
                    // The format rule of serializesStoredDatesDirectly().
                    $standardFormat = $pass === null
                        || $this->dateFormat
                        || ($connection = $this->getConnectionName()) === null
                        || $connection === ''
                        || ! (static::$defaultDateFormats[static::class] ?? $this->usesDefaultDateFormatResolution())
                        ? $this->getDateFormat() === 'Y-m-d H:i:s'
                        : ($pass->standardDateFormats[$connection] ??= $this->getConnectionDateFormat() === 'Y-m-d H:i:s');

                    if ($standardFormat && ($timestamp = strtotime($value)) !== false) {
                        return gmdate('Y-m-d\TH:i:s', $timestamp) . '.000000Z';
                    }
                }
            }
        }

        $date = $this->asDateTime($value);

        return $this->serializeDate($cast === 'immutable_datetime' ? $date->toImmutable() : $date);
    }

    /**
     * Add the mutated attributes to the attributes array.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<string> $mutatedAttributes
     * @return array<array-key, mixed>
     */
    protected function addMutatedAttributesToArray(array $attributes, array $mutatedAttributes): array
    {
        foreach ($mutatedAttributes as $key) {
            // We want to spin through all the mutated attributes for this model and call
            // the mutator for the attribute. We cache off every mutated attributes so
            // we don't have to constantly check on attributes that actually change.
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            // Next, we will call the mutator for this attribute so that we can get these
            // mutated attribute's actual values. After we finish mutating each of the
            // attributes we will return this final array of the mutated attributes.
            $attributes[$key] = $this->mutateAttributeForArray(
                $key,
                $attributes[$key]
            );
        }

        return $attributes;
    }

    /**
     * Add the casted attributes to the attributes array.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<string> $mutatedAttributes
     * @return array<array-key, mixed>
     */
    protected function addCastAttributesToArray(array $attributes, array $mutatedAttributes): array
    {
        $shortcuts = static::$defaultCastSerialization[static::class] ??= static::inheritsModelMethods(self::CAST_SERIALIZATION_METHODS);
        $direct = null;

        foreach ($this->getCasts() as $key => $value) {
            $key = (string) $key;

            if (! array_key_exists($key, $attributes)
                || in_array($key, $mutatedAttributes, true)) {
                continue;
            }

            // Scalar casts and stored timestamps need none of the checks below, so they
            // are converted in place when the model uses the framework's cast methods.
            // Only these exact spellings qualify: the date step below also matches them literally.
            if ($shortcuts) {
                $attribute = $attributes[$key];

                switch ($value) {
                    case 'int':
                    case 'integer':
                        $attributes[$key] = $attribute === null ? null : (int) $attribute;

                        continue 2;
                    case 'bool':
                    case 'boolean':
                        $attributes[$key] = $attribute === null ? null : (bool) $attribute;

                        continue 2;
                    case 'string':
                        $attributes[$key] = $attribute === null ? null : (string) $attribute;

                        continue 2;
                    case 'datetime':
                    case 'immutable_datetime':
                        if ($direct !== false
                            && is_string($attribute)
                            && ($serialized = static::serializeStoredDate($attribute)) !== null
                            && ($direct ??= $this->serializesStoredDatesDirectly())) {
                            $attributes[$key] = $serialized;

                            continue 2;
                        }

                        $attributes[$key] = $attribute === null ? null : $this->serializeFallbackDate($attribute, $value);

                        continue 2;
                }
            }

            $attributes[$key] = $this->castAttributeForArray($key, $value, $attributes[$key], $shortcuts);
        }

        return $attributes;
    }

    /**
     * Cast and serialize an attribute after the date and accessor steps.
     */
    private function castAttributeForArray(string $key, string $cast, mixed $value, bool $shortcuts): mixed
    {
        if ($shortcuts) {
            switch ($cast) {
                case 'float':
                case 'real':
                case 'double':
                    return $value === null ? null : $this->fromFloat($value);
                case 'collection':
                    return $value === null ? null : (new BaseCollection($this->fromJson($value)))->toArray();
                case 'array':
                case 'json':
                case 'json:unicode':
                case 'object':
                    if ($value === null) {
                        return null;
                    }

                    $decoded = $cast === 'object' ? $this->fromJson($value, true) : $this->fromJson($value);

                    return $decoded instanceof Arrayable ? $decoded->toArray() : $decoded;
            }
        }

        $value = $this->castAttribute($key, $value);
        $castType = $this->getCastType($key);

        if ($value === null) {
            return null;
        }

        // If the attribute cast was a date or a datetime, we will serialize the date as
        // a string. This allows the developers to customize how dates are serialized
        // into an array without affecting how they are persisted into the storage.
        if (in_array($cast, ['date', 'datetime', 'immutable_date', 'immutable_datetime'])) {
            $value = $this->serializeDate($value);
        }

        if ($this->isCustomDateTimeCast($cast) || $this->isImmutableCustomDateTimeCast($cast)) {
            $value = $value->format(explode(':', $cast, 2)[1]);
        }

        if (in_array($castType, static::$primitiveCastTypes, true)) {
            return $value instanceof Arrayable ? $value->toArray() : $value;
        }

        if ($value instanceof DateTimeInterface && $this->isClassCastable($key)) {
            $value = $this->serializeDate($value);
        }

        if ($this->isClassSerializable($key)) {
            $value = $this->serializeClassCastableAttribute($key, $value);
        }

        if ($this->isEnumCastable($key) && ! $value instanceof Arrayable) {
            $value = $this->getStorableEnumValue($cast, $value);
        }

        return $value instanceof Arrayable ? $value->toArray() : $value;
    }

    /**
     * Get an attribute array of all arrayable attributes.
     *
     * @return array<array-key, mixed>
     */
    protected function getArrayableAttributes(): array
    {
        return $this->getArrayableItems($this->getAttributes());
    }

    /**
     * Get all of the appendable values that are arrayable.
     *
     * @return array<string, string>
     */
    protected function getArrayableAppends(): array
    {
        if (! count($this->appends)) {
            return [];
        }

        return $this->getArrayableItems(
            array_combine($this->appends, $this->appends)
        );
    }

    /**
     * Get the model's relationships in array form.
     *
     * @return array<array-key, mixed>
     */
    public function relationsToArray(): array
    {
        // Unlike Laravel, the body is in relationsToArrayWithin(), for speed: a collection that converts its
        // models together hands it the pass, which saves each model with a related model a lookup.
        return $this->relationsToArrayWithin(null);
    }

    /**
     * Get the model's relationships in array form within the given serialization pass.
     *
     * @param null|SerializationPass $pass the pass the caller runs in, when it has it at hand
     * @return array<array-key, mixed>
     */
    private function relationsToArrayWithin(?SerializationPass $pass): array
    {
        $attributes = [];

        // Batch serializers supply a pass after checking for custom relation and visibility methods.
        $relations = $pass !== null && $this->visible === [] && $this->hidden === []
            ? $this->relations
            : $this->getArrayableRelations();

        foreach ($relations as $key => $value) {
            // Unlike Laravel, a related model that the parents of a collection share is converted once per
            // pass, so its accessors, casts and toArray() run once and not once per parent. That is intended:
            // code that gives another array for an unchanged model, or changes a shared model during the
            // conversion, is not supported. Only a model without loaded relations is reused: with relations,
            // its array depends on which models are being converted around it. A model that loads a relation
            // while it is converted has it when the next parent reaches it, so it is converted again there.
            if ($value instanceof self && $value->relations === [] && ($pass ??= SerializationPass::current() ?? false)) {
                $relation = $pass->related[$value] ??= $value->toArray();
            }

            // If the values implement the Arrayable interface we can just call this
            // toArray method on the instances which will convert both models and
            // collections to their proper array form and we'll set the values.
            elseif ($value instanceof Arrayable) {
                $relation = $value->toArray();
            }

            // If the value is null, we'll still go ahead and set it in this list of
            // attributes, since null is used to represent empty relationships if
            // it has a has one or belongs to type relationships on the models.
            elseif (is_null($value)) {
                $relation = null;
            } else {
                // Only arrayable and null relations are included in the output.
                continue;
            }

            // If the relationships snake-casing is enabled, we will snake case this
            // key so that the relation attribute is snake cased in this returned
            // array to the developers, making this consistent with attributes.
            if (static::$snakeAttributes && is_string($key) && ! ctype_lower($key)) {
                $key = self::$snakeRelationNames[$key] ?? self::snakeRelationName($key);
            }

            $attributes[$key] = $relation;
        }

        return $attributes;
    }

    /**
     * Remember the snake-case name without retaining every alias passed to setRelation().
     */
    private static function snakeRelationName(string $key): string
    {
        if (count(self::$snakeRelationNames) >= self::MAX_ATTRIBUTE_LOOKUPS) {
            self::$snakeRelationNames = array_slice(
                self::$snakeRelationNames,
                intdiv(self::MAX_ATTRIBUTE_LOOKUPS, 2),
                preserve_keys: true
            );
        }

        return self::$snakeRelationNames[$key] = Str::snake($key);
    }

    /**
     * Get an attribute array of all arrayable relations.
     *
     * @return array<array-key, mixed>
     */
    protected function getArrayableRelations(): array
    {
        return $this->getArrayableItems($this->relations);
    }

    /**
     * Get an attribute array of all arrayable values.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $values
     * @return array<TKey, TValue>
     */
    protected function getArrayableItems(array $values): array
    {
        if (count($this->getVisible()) > 0) {
            $values = array_intersect_key($values, array_flip($this->getVisible()));
        }

        if (count($this->getHidden()) > 0) {
            $values = array_diff_key($values, array_flip($this->getHidden()));
        }

        // @phpstan-ignore return.type (Visibility filters only remove keys from the input.)
        return $values;
    }

    /**
     * Determine whether an attribute exists on the model.
     */
    public function hasAttribute(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        return array_key_exists($key, $this->attributes)
            || array_key_exists($key, $this->casts)
            || $this->hasGetMutator($key)
            || $this->hasAttributeMutator($key)
            || $this->isClassCastable($key);
    }

    /**
     * Get an attribute from the model.
     */
    public function getAttribute(string $key): mixed
    {
        if (array_key_exists($key, $this->attributes)) {
            // Most reads are of a stored value that has no accessor, so those go to the conversion
            // their cast names without walking the accessor, cast and date checks below.
            if (($direct = static::$directAttributes[static::class][$key] ?? $this->readsAttributeDirectly($key))
                && ! isset($this->classCastCache[$key])) {
                // A class with a key type or incrementing getter of its own is asked for its key's cast.
                $cast = $this->casts[$key] ?? ($key !== $this->primaryKey ? null : ($direct === true
                    ? ($this->incrementing ? $this->keyType : null)
                    : ($this->getIncrementing() ? $this->getKeyType() : null)));

                if ($cast === null) {
                    return $this->attributes[$key];
                }

                $value = $this->attributes[$key];

                switch ($cast) {
                    case 'int':
                    case 'integer':
                        return $value === null ? null : (int) $value;
                    case 'bool':
                    case 'boolean':
                        return $value === null ? null : (bool) $value;
                    case 'string':
                        return $value === null ? null : (string) $value;
                    case 'real':
                    case 'float':
                    case 'double':
                        return $value === null ? null : $this->fromFloat($value);
                    case 'array':
                    case 'json':
                    case 'json:unicode':
                        return $value === null ? null : $this->fromJson($value);
                    case 'datetime':
                        return $value === null ? null : $this->asDateTime($value);
                    case 'date':
                        return $value === null ? null : $this->asDate($value);
                    case 'immutable_datetime':
                        return $value === null ? null : $this->asDateTime($value)->toImmutable();
                    case 'immutable_date':
                        return $value === null ? null : $this->asDate($value)->toImmutable();
                    case 'object':
                        return $value === null ? null : $this->fromJson($value, true);
                    case 'collection':
                        return $value === null ? null : new BaseCollection($this->fromJson($value));
                    case 'timestamp':
                        return $value === null ? null : $this->asTimestamp($value);
                    case 'hashed':
                    case 'encrypted':
                        return $this->castAttribute($key, $value);
                    default:
                        // Let castAttribute load an unfamiliar enum once. An enum implementing
                        // Castable supplies its own caster instead of using the built-in conversion.
                        // @phpstan-ignore argument.type (Model initialization and mergeCasts normalize declarations to strings.)
                        if (enum_exists($cast, false) && ! is_subclass_of($cast, Castable::class)) {
                            return $this->getEnumCastableAttributeValue($key, $value);
                        }

                        return $this->castAttribute($key, $value);
                }
            }

            // A timestamp column with no cast is a date while the model uses timestamps, as getDates() lists it.
            if ($direct === self::DIRECT_TIMESTAMP
                && ! array_key_exists($key, $this->casts)
                && $key !== $this->primaryKey
                && ! isset($this->classCastCache[$key])) {
                $value = $this->attributes[$key];

                return $value === null || ! $this->usesTimestamps() ? $value : $this->asDateTime($value);
            }
        } elseif (array_key_exists($key, $this->relations)
            && (static::$directRelations[static::class][$key] ?? $this->readsRelationDirectly($key))
            && ! array_key_exists($key, $this->casts)
            && $key !== $this->primaryKey) {
            // Unlike Laravel, a loaded relation is returned here when its name is not an attribute, a cast,
            // an accessor or one of the model's own methods, which is where the checks below arrive for it.
            return $this->relations[$key];
        }

        // Both direct read checks exclude the empty name, even when it was loaded.
        if ($key === '') {
            return null;
        }

        // If the attribute exists in the attribute array or has a "get" mutator we will
        // get the attribute's value. Otherwise, we will proceed as if the developers
        // are asking for a relationship's value. This covers both types of values.
        if ($this->hasAttribute($key)) {
            return $this->getAttributeValue($key);
        }

        // Here we will determine if the model base class itself contains this given key
        // since we don't want to treat any of those methods as relationships because
        // they are all intended as helper methods and none of these are relations.
        if (method_exists(self::class, $key)) {
            return $this->throwMissingAttributeExceptionIfApplicable($key);
        }

        return $this->isRelation($key) || $this->relationLoaded($key)
            ? $this->getRelationValue($key)
            : $this->throwMissingAttributeExceptionIfApplicable($key);
    }

    /**
     * Determine whether a stored attribute is read without an accessor or a customized conversion method.
     *
     * The timestamp columns are dates and get a mark of their own. A class with a key getter of its own gets one in place of true.
     */
    protected function readsAttributeDirectly(string $key): bool|int
    {
        if ($key === '') {
            return false;
        }

        $direct = (static::$defaultAttributeReads[static::class] ??= static::inheritsModelMethods([
            'getAttributeValue', 'getAttributeFromArray', 'transformModelValue', 'hasAttribute', 'hasGetMutator',
            'hasAttributeMutator', 'hasAttributeGetMutator', 'hasCast', 'getCasts', 'getCastType', 'castAttribute',
            'isEncryptedCastable', 'isEnumCastable', 'getDates', 'getCreatedAtColumn', 'getUpdatedAtColumn', 'getKeyName',
            'mergeAttributeFromCachedCasts', 'mergeAttributeFromClassCasts', 'mergeAttributeFromAttributeCasts',
        ])) && ! $this->hasGetMutator($key) && ! $this->hasAttributeMutator($key);

        if ($direct && ($key === static::CREATED_AT || $key === static::UPDATED_AT)) {
            $direct = self::DIRECT_TIMESTAMP;
        } elseif ($direct && ! (static::$defaultKeyCasts[static::class] ??= static::inheritsModelMethods(self::KEY_CAST_METHODS))) {
            // The mark is on every name of the class, so nothing remembered depends on one instance's key name.
            $direct = self::DIRECT_WITH_KEY_GETTERS;
        }

        if (isset(static::$attributeMethodNames[static::class][$key])) {
            static::$directAttributes[static::class][$key] = $direct;
        }

        return $direct;
    }

    /**
     * Determine whether a loaded relation of this name is read without an accessor or a customized lookup method.
     */
    protected function readsRelationDirectly(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        $direct = (static::$defaultRelationReads[static::class] ??= static::inheritsModelMethods([
            'hasAttribute', 'hasGetMutator', 'hasAttributeMutator', 'isClassCastable', 'getCasts',
            'isRelation', 'relationLoaded', 'getRelationValue',
        ])) && ! method_exists(self::class, $key) && ! $this->hasGetMutator($key) && ! $this->hasAttributeMutator($key);

        return $this->rememberAttributeMutator(static::$directRelations, $key, $direct);
    }

    /**
     * Reject missing attributes on retrieved models unless this attribute is being checked for existence.
     *
     * @throws MissingAttributeException
     */
    protected function throwMissingAttributeExceptionIfApplicable(string $key): mixed
    {
        if ($this->exists && ! $this->wasRecentlyCreated) {
            $check = CoroutineContext::get(self::EXISTENCE_CHECK_CONTEXT_KEY);

            if ($check === null || $check->model !== $this || $check->key !== $key) {
                throw new MissingAttributeException($this, $key);
            }
        }

        return null;
    }

    /**
     * Get a plain attribute (not a relationship).
     */
    public function getAttributeValue(string $key): mixed
    {
        return $this->transformModelValue($key, $this->getAttributeFromArray($key));
    }

    /**
     * Get an attribute from the $attributes array.
     */
    protected function getAttributeFromArray(string $key): mixed
    {
        $this->mergeAttributeFromCachedCasts($key);

        return $this->attributes[$key] ?? null;
    }

    /**
     * Get a relationship.
     */
    public function getRelationValue(string $key): mixed
    {
        // If the key already exists in the relationships array, it just means the
        // relationship has already been loaded, so we'll just return it out of
        // here because there is no need to query within the relations twice.
        if ($this->relationLoaded($key)) {
            return $this->relations[$key];
        }

        if (! $this->isRelation($key)) {
            return null;
        }

        if ($this->attemptToAutoloadRelation($key)) {
            return $this->relations[$key];
        }

        if ($this->preventsLazyLoading) {
            $this->handleLazyLoadingViolation($key);
        }

        // If the "attribute" exists as a method on the model, we will just assume
        // it is a relationship and will load and return results from the query
        // and hydrate the relationship's value on the "relationships" array.
        return $this->getRelationshipFromMethod($key);
    }

    /**
     * Determine if the given key is a relationship method on the model.
     */
    public function isRelation(string $key): bool
    {
        if ($this->hasAttributeMutator($key)) {
            return false;
        }

        return method_exists($this, $key)
               || $this->relationResolver(static::class, $key);
    }

    /**
     * Handle a lazy loading violation.
     *
     * @throws LazyLoadingViolationException
     */
    protected function handleLazyLoadingViolation(string $key): mixed
    {
        $exception = new LazyLoadingViolationException($this, $key);

        if (isset(static::$lazyLoadingViolationCallback)) {
            return call_user_func(
                static::$lazyLoadingViolationCallback,
                $this,
                $key,
                $exception
            );
        }

        if (! $this->exists || $this->wasRecentlyCreated) {
            return null;
        }

        throw $exception;
    }

    /**
     * Get a relationship value from a method.
     *
     * @throws LogicException
     */
    protected function getRelationshipFromMethod(string $method): mixed
    {
        $relation = Relation::withConstraintsForNestedRelation(fn (): mixed => $this->{$method}());

        if (! $relation instanceof Relation) {
            if (is_null($relation)) {
                throw new LogicException(sprintf(
                    '%s::%s must return a relationship instance, but "null" was returned. Was the "return" keyword used?',
                    static::class,
                    $method
                ));
            }

            throw new LogicException(sprintf(
                '%s::%s must return a relationship instance.',
                static::class,
                $method
            ));
        }

        return tap($relation->getResults(), function ($results) use ($method) {
            $this->setRelation($method, $results);
        });
    }

    /**
     * Determine if a get mutator exists for an attribute.
     */
    public function hasGetMutator(string $key): bool
    {
        $studly = (static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key))['studly'];

        // Separator-only names would otherwise match getAttribute() itself.
        return $studly !== '' && method_exists($this, 'get' . $studly . 'Attribute');
    }

    /**
     * Determine if a "Attribute" return type marked mutator exists for an attribute.
     */
    public function hasAttributeMutator(string $key): bool
    {
        if (isset(static::$attributeMutatorCache[$this::class][$key])) {
            return static::$attributeMutatorCache[$this::class][$key];
        }

        $method = (static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key))['camel'];

        if (! method_exists($this, $method)) {
            return $this->rememberAttributeMutator(static::$attributeMutatorCache, $key, false);
        }

        $returnType = (new ReflectionMethod($this, $method))->getReturnType();

        return $this->rememberAttributeMutator(
            static::$attributeMutatorCache,
            $key,
            $returnType instanceof ReflectionNamedType && $returnType->getName() === Attribute::class
        );
    }

    /**
     * Determine if a "Attribute" return type marked get mutator exists for an attribute.
     */
    public function hasAttributeGetMutator(string $key): bool
    {
        if (isset(static::$getAttributeMutatorCache[$this::class][$key])) {
            return static::$getAttributeMutatorCache[$this::class][$key];
        }

        $method = (static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key))['camel'];

        if (! $this->hasAttributeMutator($key)) {
            return $this->rememberAttributeMutator(static::$getAttributeMutatorCache, $key, false);
        }

        return $this->rememberAttributeMutator(static::$getAttributeMutatorCache, $key, is_callable($this->{$method}()->get));
    }

    /**
     * Determine if any get mutator exists for an attribute.
     */
    public function hasAnyGetMutator(string $key): bool
    {
        return $this->hasGetMutator($key) || $this->hasAttributeGetMutator($key);
    }

    /**
     * Get the value of an attribute using its mutator.
     */
    protected function mutateAttribute(string $key, mixed $value): mixed
    {
        $this->mergeAttributesFromCachedCasts();

        $names = static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key);

        return $this->{'get' . $names['studly'] . 'Attribute'}($value);
    }

    /**
     * Get the value of an "Attribute" return type marked attribute using its mutator.
     */
    protected function mutateAttributeMarkedAttribute(string $key, mixed $value): mixed
    {
        if (array_key_exists($key, $this->attributeCastCache)) {
            return $this->attributeCastCache[$key];
        }

        $this->mergeAttributesFromCachedCasts();

        $names = static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key);
        $attribute = $this->{$names['camel']}();

        $value = call_user_func($attribute->get ?: function ($value) {
            return $value;
        }, $value, $this->attributes);

        if ($attribute->withCaching || (is_object($value) && $attribute->withObjectCaching)) {
            $this->attributeCastCache[$key] = $value;
            $this->attributeCastStoredValues[$key] = $this->attributes;
        } else {
            unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
        }

        return $value;
    }

    /**
     * Get the value of an attribute using its mutator for array conversion.
     */
    protected function mutateAttributeForArray(string $key, mixed $value): mixed
    {
        // Unlike Laravel, an enum cast serializes through its get accessor, since instantiating the
        // enum as a class cast throws. The accessor lookup also fills the read cache for this
        // spelling, as cacheMutatedAttributes() keeps only snake case keys.
        if (! $this->isEnumCastable($key) && $this->isClassCastable($key)) {
            $value = $this->getClassCastableAttributeValue($key, $value);
        } elseif ($this->hasAttributeGetMutator($key)) {
            $value = $this->mutateAttributeMarkedAttribute($key, $value);

            $value = $value instanceof DateTimeInterface
                ? $this->serializeDate($value)
                : $value;
        } else {
            $value = $this->mutateAttribute($key, $value);
        }

        return $value instanceof Arrayable ? $value->toArray() : $value;
    }

    /**
     * Merge new casts with existing casts on the model.
     *
     * @param array<array-key, list{string, ...<int|string>}|string|Stringable> $casts
     * @return $this
     */
    public function mergeCasts(array $casts): static
    {
        $casts = $this->ensureCastsAreStringValues($casts);

        // Unlike Laravel, casts the model already has are not merged again. The merge would give the model
        // its own copy of an array it shares with the other models of its class.
        if ($casts !== [] && $casts !== $this->casts) {
            // Unlike Laravel, a value object already read through a cast that is being replaced is
            // written back through that cast now. The replacement could not store it later.
            foreach ($this->classCastCache as $key => $value) {
                if (isset($casts[$key]) && $casts[$key] !== ($this->casts[$key] ?? null)) {
                    $this->mergeAttributeFromClassCasts((string) $key);

                    unset($this->classCastCache[$key], $this->classCastStoredValues[$key]);
                }
            }

            $this->casts = $this->casts === [] ? $casts : array_replace($this->casts, $casts);
        }

        $this->flushCastCaches();

        return $this;
    }

    /**
     * Flush the per-instance cast metadata caches.
     */
    protected function flushCastCaches(): void
    {
        $this->mergedCastsCache = null;
        $this->castMetadataCache = [];
    }

    /**
     * Ensure that the given casts are strings.
     *
     * @param array<array-key, list{string, ...<int|string>}|string|Stringable> $casts
     * @return array<array-key, string>
     *
     * @throws InvalidArgumentException
     */
    protected function ensureCastsAreStringValues(array $casts): array
    {
        foreach ($casts as $attribute => $cast) {
            // Unlike Laravel, casts that are already strings are left alone, since this runs for every new model.
            if (is_array($cast)) {
                if (count($cast) === 1) {
                    $casts[$attribute] = $cast[0];
                } else {
                    $type = array_shift($cast);
                    $casts[$attribute] = $type . ':' . implode(',', $cast);
                }
            } elseif (is_object($cast)) {
                if (! $cast instanceof Stringable) {
                    throw new InvalidArgumentException(
                        "The cast object for the {$attribute} attribute must implement Stringable."
                    );
                }

                $casts[$attribute] = (string) $cast;
            }
        }

        // @phpstan-ignore return.type (The loop converted every array and Stringable declaration in place.)
        return $casts;
    }

    /**
     * Cast an attribute to a native PHP type.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        // For a column omitted from a query, transformModelValue() only lets custom class casts through.
        if ($value !== null
            || array_key_exists($key, $this->attributes)
            || ! $this->exists
            || $this->wasRecentlyCreated) {
            $castType = $this->getCastType($key);

            if (is_null($value) && in_array($castType, static::$primitiveCastTypes)) {
                return $value;
            }

            // If the key is one of the encrypted castable types, we'll first decrypt
            // the value and update the cast type so we may leverage the following
            // logic for casting this value to any additionally specified types.
            if ($this->isEncryptedCastable($key)) {
                $value = $this->fromEncryptedString($value);

                $castType = Str::after($castType, 'encrypted:');
            }

            switch ($castType) {
                case 'int':
                case 'integer':
                    return (int) $value;
                case 'real':
                case 'float':
                case 'double':
                    return $this->fromFloat($value);
                case 'decimal':
                    return $this->asDecimal($value, (int) explode(':', $this->getCasts()[$key], 2)[1]);
                case 'string':
                    return (string) $value;
                case 'bool':
                case 'boolean':
                    return (bool) $value;
                case 'object':
                    return $this->fromJson($value, true);
                case 'array':
                case 'json':
                case 'json:unicode':
                    return $this->fromJson($value);
                case 'collection':
                    return new BaseCollection($this->fromJson($value));
                case 'date':
                    return $this->asDate($value);
                case 'datetime':
                case 'custom_datetime':
                    return $this->asDateTime($value);
                case 'immutable_date':
                    return $this->asDate($value)->toImmutable();
                case 'immutable_custom_datetime':
                case 'immutable_datetime':
                    return $this->asDateTime($value)->toImmutable();
                case 'timestamp':
                    return $this->asTimestamp($value);
            }
        }

        if ($this->isEnumCastable($key)) {
            return $this->getEnumCastableAttributeValue($key, $value);
        }

        if ($this->isClassCastable($key)) {
            return $this->getClassCastableAttributeValue($key, $value);
        }

        return $value;
    }

    /**
     * Cast the given attribute using a custom cast class.
     */
    protected function getClassCastableAttributeValue(string $key, mixed $value): mixed
    {
        $caster = $this->resolveCasterClass($key);

        if (! array_key_exists($key, $this->attributes)
            && $this->exists
            && ! $this->wasRecentlyCreated
            && ($caster instanceof CastsInboundAttributes || $caster instanceof RequiresRetrievedAttribute)) {
            return $this->throwMissingAttributeExceptionIfApplicable($key);
        }

        $objectCachingDisabled = $caster->withoutObjectCaching ?? false;

        if (isset($this->classCastCache[$key]) && ! $objectCachingDisabled) {
            return $this->classCastCache[$key];
        }
        $value = $caster instanceof CastsInboundAttributes
            ? $value
            : $caster->get($this, $key, $value, $this->attributes);

        if ($caster instanceof CastsInboundAttributes
            || ! is_object($value)
            || $objectCachingDisabled) {
            unset($this->classCastCache[$key], $this->classCastStoredValues[$key]);
        } else {
            $this->classCastCache[$key] = $value;
            // The first writeback identifies the cast's backing columns. Until then,
            // retain the values it read without invoking its setter a second time.
            $this->classCastStoredValues[$key] = $this->attributes;
        }

        return $value;
    }

    /**
     * Cast the given attribute to an enum.
     */
    protected function getEnumCastableAttributeValue(string $key, mixed $value): mixed
    {
        if (is_null($value)) {
            return null;
        }

        $castType = $this->getCasts()[$key];

        if ($value instanceof $castType) {
            return $value;
        }

        return $this->getEnumCaseFromValue($castType, $value);
    }

    /**
     * Get the type of cast for a model attribute.
     */
    protected function getCastType(string $key): string
    {
        if (isset($this->castMetadataCache['castType'][$key])) {
            return $this->castMetadataCache['castType'][$key];
        }

        $castType = $this->getCasts()[$key];

        if (isset(static::$castTypeCache[$castType])) {
            return $this->castMetadataCache['castType'][$key] = static::$castTypeCache[$castType];
        }

        if ($this->isCustomDateTimeCast($castType)) {
            $convertedCastType = 'custom_datetime';
        } elseif ($this->isImmutableCustomDateTimeCast($castType)) {
            $convertedCastType = 'immutable_custom_datetime';
        } elseif ($this->isDecimalCast($castType)) {
            $convertedCastType = 'decimal';
        } else {
            $normalized = trim(strtolower($castType));
            $convertedCastType = $normalized !== $castType && class_exists($castType) ? $castType : $normalized;
        }

        if ($convertedCastType === 'decimal') {
            $this->ensureValidDecimalScale($castType, $key);
        }

        if (self::canShareCast($key, $castType) || in_array($castType, static::$primitiveCastTypes, true)) {
            static::$castTypeCache[$castType] = $convertedCastType;
        }

        return $this->castMetadataCache['castType'][$key] = $convertedCastType;
    }

    /**
     * Limit worker caches to declarations and one spelling per loaded class.
     */
    private static function canShareCast(string $key, string $castType): bool
    {
        return (static::$declaredCasts[static::class][$key] ?? null) === $castType
            || (class_exists($castType, false) && (new ReflectionClass($castType))->name === $castType);
    }

    /**
     * Increment or decrement the given attribute using the custom cast class.
     */
    protected function deviateClassCastableAttribute(string $method, string $key, mixed $value): mixed
    {
        return $this->resolveCasterClass($key)->{$method}(
            $this,
            $key,
            $value,
            $this->attributes
        );
    }

    /**
     * Serialize the given attribute using the custom cast class.
     */
    protected function serializeClassCastableAttribute(string $key, mixed $value): mixed
    {
        return $this->resolveCasterClass($key)->serialize(
            $this,
            $key,
            $value,
            $this->attributes
        );
    }

    /**
     * Compare two values for the given attribute using the custom cast class.
     */
    protected function compareClassCastableAttribute(string $key, mixed $original, mixed $value): bool
    {
        return $this->resolveCasterClass($key)->compare(
            $this,
            $key,
            $original,
            $value
        );
    }

    /**
     * Determine if the cast type is a custom date time cast.
     *
     * Final because all model classes share the same cached type for a cast string.
     */
    final protected function isCustomDateTimeCast(string $cast): bool
    {
        return str_starts_with($cast, 'date:')
                || str_starts_with($cast, 'datetime:');
    }

    /**
     * Determine if the cast type is an immutable custom date time cast.
     *
     * Final because all model classes share the same cached type for a cast string.
     */
    final protected function isImmutableCustomDateTimeCast(string $cast): bool
    {
        return str_starts_with($cast, 'immutable_date:')
                || str_starts_with($cast, 'immutable_datetime:');
    }

    /**
     * Determine if the cast type is a decimal cast.
     *
     * Final because all model classes share the same cached type for a cast string.
     */
    final protected function isDecimalCast(string $cast): bool
    {
        return str_starts_with($cast, 'decimal:');
    }

    /**
     * Ensure the decimal cast has a valid scale.
     *
     * Final because a scale validated for one model can be reused by any other model.
     */
    final protected function ensureValidDecimalScale(string $cast, string $attribute): void
    {
        $scale = explode(':', $cast, 2)[1] ?? null;

        if (filter_var($scale, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new InvalidArgumentException(
                "The decimal cast for attribute [{$attribute}] requires a non-negative integer scale."
            );
        }
    }

    /**
     * Set a given attribute on the model.
     */
    public function setAttribute(string|int $key, mixed $value): mixed
    {
        $key = (string) $key;

        // Most writes are of a name that has no mutator, and no cast or a common one, so those
        // are stored without walking the mutator, date and cast checks below.
        if (static::$directWrites[static::class][$key] ?? $this->writesAttributeDirectly($key)) {
            $cast = $this->casts[$key] ?? ($key === $this->primaryKey ? $this->keyCast() : null);
            // @phpstan-ignore offsetAccess.invalidOffset (Model initialization and mergeCasts normalize declarations to strings.)
            $kind = $cast === null ? 'none' : (self::DIRECT_CASTS[$cast] ?? null);

            if ($kind !== null) {
                // While the model uses timestamps its timestamp columns are dates, whatever their cast.
                if ($value !== null
                    && ($kind === 'date' || (($key === static::UPDATED_AT || $key === static::CREATED_AT) && $this->usesTimestamps()))) {
                    $value = $this->fromDateTime($value);
                }

                if ($value !== null) {
                    if ($kind === 'bool') {
                        $value = (bool) $value;
                    } elseif ($kind === 'json') {
                        $value = $this->castAttributeAsJson($key, $value);
                    }
                }

                $this->attributes[$key] = $value;

                // Avoid allocating two empty tables just to unset a key, as in offsetUnset().
                if ($this->attributeCastCache !== []) {
                    unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
                }

                return $this;
            }
        }

        // First we will check for the presence of a mutator for the set operation
        // which simply lets the developers tweak the attribute as it is set on
        // this model, such as "json_encoding" a listing of data for storage.
        if ($this->hasSetMutator($key)) {
            return $this->setMutatedAttributeValue($key, $value);
        }
        if ($this->hasAttributeSetMutator($key)) {
            return $this->setAttributeMarkedMutatedAttributeValue($key, $value);
        }

        // If an attribute is listed as a "date", we'll convert it from a DateTime
        // instance into a form proper for storage on the database tables using
        // the connection grammar's date format. We will auto set the values.
        if (! is_null($value) && $this->isDateAttribute($key)) {
            $value = $this->fromDateTime($value);
        }

        if (! is_null($value) && $this->hasCast($key, ['bool', 'boolean'])) {
            $value = (bool) $value;
        }

        if ($this->isEnumCastable($key)) {
            $this->setEnumCastableAttribute($key, $value);

            return $this;
        }

        if ($this->isClassCastable($key)) {
            $this->setClassCastableAttribute($key, $value);

            return $this;
        }

        if (! is_null($value) && $this->isJsonCastable($key)) {
            $value = $this->castAttributeAsJson($key, $value);
        }

        // If this attribute contains a JSON ->, we'll set the proper value in the
        // attribute's underlying array. This takes care of properly nesting an
        // attribute in the array's value in the case of deeply nested items.
        if (str_contains($key, '->')) {
            return $this->fillJsonAttribute($key, $value);
        }

        if (! is_null($value) && $this->isEncryptedCastable($key)) {
            $value = $this->castAttributeAsEncryptedString($key, $value);
        }

        if (! is_null($value) && $this->hasCast($key, 'hashed')) {
            $value = $this->castAttributeAsHashedString($key, $value);
        }

        $this->attributes[$key] = $value;

        if ($this->attributeCastCache !== []) {
            unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
        }

        return $this;
    }

    /**
     * Determine whether an attribute is written without a mutator or a customized check.
     */
    protected function writesAttributeDirectly(string $key): bool
    {
        $direct = (static::$defaultAttributeWrites[static::class] ??= static::inheritsModelMethods(self::ATTRIBUTE_WRITE_METHODS))
            // A JSON path is written into its column's value.
            && ! str_contains($key, '->') && ! $this->hasSetMutator($key) && ! $this->hasAttributeSetMutator($key);

        return $this->rememberAttributeMutator(static::$directWrites, $key, $direct);
    }

    /**
     * Determine if a set mutator exists for an attribute.
     */
    public function hasSetMutator(string $key): bool
    {
        $studly = (static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key))['studly'];

        return $studly !== '' && method_exists($this, 'set' . $studly . 'Attribute');
    }

    /**
     * Determine if an "Attribute" return type marked set mutator exists for an attribute.
     */
    public function hasAttributeSetMutator(string $key): bool
    {
        $class = $this::class;

        if (isset(static::$setAttributeMutatorCache[$class][$key])) {
            return static::$setAttributeMutatorCache[$class][$key];
        }

        $method = (static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key))['camel'];

        if (! method_exists($this, $method)) {
            return $this->rememberAttributeMutator(static::$setAttributeMutatorCache, $key, false);
        }

        $returnType = (new ReflectionMethod($this, $method))->getReturnType();

        return $this->rememberAttributeMutator(
            static::$setAttributeMutatorCache,
            $key,
            $returnType instanceof ReflectionNamedType
                && $returnType->getName() === Attribute::class
                && is_callable($this->{$method}()->set)
        );
    }

    /**
     * Set the value of an attribute using its mutator.
     */
    protected function setMutatedAttributeValue(string $key, mixed $value): mixed
    {
        $this->mergeAttributesFromCachedCasts();

        $names = static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key);
        $result = $this->{'set' . $names['studly'] . 'Attribute'}($value);

        // A legacy setter can refresh stored data after reading a cached accessor.
        // Class casts reconcile their own writes so in-place mutations survive.
        unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);

        return $result;
    }

    /**
     * Set the value of a "Attribute" return type marked attribute using its mutator.
     */
    protected function setAttributeMarkedMutatedAttributeValue(string $key, mixed $value): mixed
    {
        $this->mergeAttributesFromCachedCasts();

        $names = static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key);
        $attribute = $this->{$names['camel']}();

        $callback = $attribute->set ?: function ($value) use ($key) {
            $this->attributes[$key] = $value;
        };

        // Read attributes after the callback so its other writes and cast
        // synchronizations are not replaced by an earlier argument snapshot.
        $attributes = $this->normalizeCastClassResponse($key, $callback($value, $this->attributes));
        $this->attributes = array_replace($this->attributes, $attributes);

        // Setter-only inputs must not overwrite later changes to objects returned by class casts.
        if ($attribute->get && ($attribute->withCaching || (is_object($value) && $attribute->withObjectCaching))) {
            $this->attributeCastCache[$key] = $value;
            $this->attributeCastStoredValues[$key] = $this->attributes;
        } else {
            unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
        }

        return $this;
    }

    /**
     * Determine if the given attribute is a date or date castable.
     */
    protected function isDateAttribute(string $key): bool
    {
        return in_array($key, $this->getDates(), true)
            || $this->isDateCastable($key);
    }

    /**
     * Set a given JSON attribute on the model.
     *
     * @return $this
     */
    public function fillJsonAttribute(string $key, mixed $value): static
    {
        [$key, $path] = explode('->', $key, 2);

        $this->mergeAttributeFromCachedCasts($key);

        if ($this->exists && ! array_key_exists($key, $this->attributes)) {
            throw new MissingAttributeException($this, $key);
        }

        $value = $this->castAttributeAsJson($key, $this->getArrayAttributeWithValue(
            $path,
            $key,
            $value
        ));

        $this->attributes[$key] = match (true) {
            $this->isEncryptedCastable($key) => $this->castAttributeAsEncryptedString($key, $value),
            $this->isEncryptedClassCastable($key) => Crypt::encryptString($value),
            default => $value,
        };

        if ($this->isClassCastable($key)) {
            unset($this->classCastCache[$key], $this->classCastStoredValues[$key]);
        }

        unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);

        return $this;
    }

    /**
     * Set the value of a class castable attribute.
     */
    protected function setClassCastableAttribute(string $key, mixed $value): void
    {
        $caster = $this->resolveCasterClass($key);

        // A caster can update other attributes while producing its stored values.
        $attributes = $this->normalizeCastClassResponse($key, $caster->set($this, $key, $value, $this->attributes));
        $this->attributes = array_replace($this->attributes, $attributes);

        // A custom caster may read the accessor while preparing the new stored value.
        unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);

        // A caster may decline an assigned object that differs from what it reads back,
        // so the next read builds the value from the stored attributes instead.
        if ($caster instanceof CastsInboundAttributes
            || ! is_object($value)
            || ($caster->withoutObjectCaching ?? false)
            // @phpstan-ignore method.nonObject (resolveCasterClass returns a caster instance, not a class name.)
            || (method_exists($caster, 'shouldCacheObject') && ! $caster->shouldCacheObject($this, $key, $value))) {
            unset($this->classCastCache[$key], $this->classCastStoredValues[$key]);
        } else {
            $this->classCastCache[$key] = $value;
            $this->classCastStoredValues[$key] = $this->attributes;
        }
    }

    /**
     * Set the value of an enum castable attribute.
     *
     * @param null|int|string|UnitEnum $value
     */
    protected function setEnumCastableAttribute(string $key, mixed $value): void
    {
        $enumClass = $this->getCasts()[$key];

        if (! isset($value)) {
            $this->attributes[$key] = null;
        } elseif (is_object($value)) {
            $this->attributes[$key] = $this->getStorableEnumValue($enumClass, $value);
        } else {
            $this->attributes[$key] = $this->getStorableEnumValue(
                $enumClass,
                $this->getEnumCaseFromValue($enumClass, $value)
            );
        }

        unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
    }

    /**
     * Get an enum case instance from a given class and value.
     *
     * @return UnitEnum
     */
    protected function getEnumCaseFromValue(string $enumClass, string|int $value): mixed
    {
        return is_subclass_of($enumClass, BackedEnum::class)
            ? enum_from($enumClass, $value)
            : constant($enumClass . '::' . $value);
    }

    /**
     * Get the storable value from the given enum.
     *
     * @param UnitEnum $value
     *
     * @throws ValueError
     */
    protected function getStorableEnumValue(string $expectedEnum, mixed $value): string|int
    {
        if (! $value instanceof $expectedEnum) {
            throw new ValueError(sprintf('Value [%s] is not of the expected enum type [%s].', var_export($value, true), $expectedEnum));
        }

        return enum_value($value);
    }

    /**
     * Get an array attribute with the given key and value set.
     *
     * @return array<array-key, mixed>
     */
    protected function getArrayAttributeWithValue(string $path, string $key, mixed $value): array
    {
        return tap($this->getArrayAttributeByKey($key), function (&$array) use ($path, $value) {
            Arr::set($array, str_replace('->', '.', $path), $value);
        });
    }

    /**
     * Get an array attribute or return an empty array if it is not set.
     *
     * @return array<array-key, mixed>
     */
    protected function getArrayAttributeByKey(string $key): array
    {
        if (! isset($this->attributes[$key])) {
            return [];
        }

        return $this->fromJson(match (true) {
            $this->isEncryptedCastable($key) => $this->fromEncryptedString($this->attributes[$key]),
            $this->isEncryptedClassCastable($key) => Crypt::decryptString($this->attributes[$key]),
            default => $this->attributes[$key],
        });
    }

    /**
     * Cast the given attribute to JSON.
     *
     * @throws JsonEncodingException
     */
    protected function castAttributeAsJson(string $key, mixed $value): string
    {
        $value = $this->asJson($value, $this->getJsonCastFlags($key));

        if ($value === false) {
            throw JsonEncodingException::forAttribute(
                $this,
                $key,
                json_last_error_msg()
            );
        }

        return $value;
    }

    /**
     * Get the JSON casting flags for the given attribute.
     */
    protected function getJsonCastFlags(string $key): int
    {
        if ((static::$defaultAttributeWrites[static::class] ?? false)
            && ($cast = $this->casts[$key] ?? null) !== null
            // @phpstan-ignore offsetAccess.invalidOffset (Model initialization and mergeCasts normalize declarations to strings.)
            && (self::DIRECT_CASTS[$cast] ?? null) === 'json') {
            return $cast === 'json:unicode' ? JSON_UNESCAPED_UNICODE : 0;
        }

        return $this->hasCast($key, ['json:unicode']) ? JSON_UNESCAPED_UNICODE : 0;
    }

    /**
     * Encode the given value as JSON.
     */
    protected function asJson(mixed $value, int $flags = 0): string|false
    {
        return Json::encode($value, $flags);
    }

    /**
     * Decode the given JSON back into an array or object.
     */
    public function fromJson(string|int|float|null $value, bool $asObject = false): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Json::decode($value, ! $asObject);
    }

    /**
     * Decrypt the given encrypted string.
     */
    public function fromEncryptedString(string $value): string
    {
        return static::currentEncrypter()->decrypt($value, false);
    }

    /**
     * Cast the given attribute to an encrypted string.
     */
    protected function castAttributeAsEncryptedString(string $key, #[SensitiveParameter] mixed $value): string
    {
        return static::currentEncrypter()->encrypt($value, false);
    }

    /**
     * Set the encrypter instance that will be used to encrypt attributes.
     *
     * The encrypter persists in a static property for the worker lifetime and
     * is used by primitive encrypted casts across all coroutines.
     */
    #[BootOnly]
    public static function encryptUsing(?EncrypterContract $encrypter): void
    {
        static::$encrypter = $encrypter;
    }

    /**
     * Get the current encrypter being used by the model.
     */
    public static function currentEncrypter(): EncrypterContract
    {
        return static::$encrypter ?? Crypt::getFacadeRoot();
    }

    /**
     * Cast the given attribute to a hashed string.
     *
     * @throws RuntimeException
     */
    protected function castAttributeAsHashedString(string $key, #[SensitiveParameter] mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! Hash::isHashed($value)) {
            return Hash::make($value);
        }

        if (! Hash::verifyConfiguration($value)) {
            throw new RuntimeException("Could not verify the hashed value's configuration.");
        }

        return $value;
    }

    /**
     * Decode the given float.
     */
    public function fromFloat(mixed $value): float
    {
        // The match arms decode string database values, while PHP 8.5 warns when NAN is coerced to a string.
        if (is_float($value)) {
            return $value;
        }

        return match ((string) $value) {
            'Infinity' => INF,
            '-Infinity' => -INF,
            'NaN' => NAN,
            default => (float) $value,
        };
    }

    /**
     * Return a decimal as string.
     *
     * @throws MathException
     */
    protected function asDecimal(float|int|string $value, int $decimals): string
    {
        $value = is_float($value) ? Number::toString($value) : (string) $value;

        // Bound scientific-notation expansion without restricting explicit decimal precision.
        if (Number::exceedsMaxExponent($value)) {
            throw new MathException('Unable to cast value to a decimal.');
        }

        try {
            // @phpstan-ignore argument.type (ensureValidDecimalScale rejects negative scales.)
            return (string) BigDecimal::of($value)->toScale($decimals, RoundingMode::HalfUp);
        } catch (BrickMathException $e) {
            throw new MathException('Unable to cast value to a decimal.', previous: $e);
        }
    }

    /**
     * Return a timestamp as DateTime object with time set to 00:00:00.
     */
    protected function asDate(mixed $value): CarbonInterface
    {
        return $this->asDateTime($value)->startOfDay();
    }

    /**
     * Return a timestamp as DateTime object.
     */
    protected function asDateTime(mixed $value): CarbonInterface
    {
        // If this value is already a Carbon instance, we shall just return it as is.
        // This prevents us having to re-instantiate a Carbon instance when we know
        // it already is one, which wouldn't be fulfilled by the DateTime check.
        if ($value instanceof CarbonInterface) {
            return Date::instance($value);
        }

        // If the value is already a DateTime instance, we will just skip the rest of
        // these checks since they will be a waste of time, and hinder performance
        // when checking the field. We will just return the DateTime right away.
        if ($value instanceof DateTimeInterface) {
            return Date::parse(
                $value->format('Y-m-d H:i:s.u'),
                $value->getTimezone()
            );
        }

        // If this value is an integer, we will assume it is a UNIX timestamp's value
        // and format a Carbon object from this timestamp. This allows flexibility
        // when defining your date fields as they might be UNIX timestamps here.
        if (is_numeric($value)) {
            return Date::createFromTimestamp($value, date_default_timezone_get());
        }

        // If the value is in simply year, month, day format, we will instantiate the
        // Carbon instances from that format. Again, this provides for simple date
        // fields on the database, while still supporting Carbonized conversion.
        if ($this->isStandardDateFormat($value)) {
            return Date::parse($value)->startOfDay();
        }

        $format = $this->getDateFormat();

        // Finally, we will just assume this date is in the format used by default on
        // the database connection and use that format to create the Carbon object
        // that is returned back out to the developers after we convert it here.
        try {
            $date = self::usesDefaultDateFactory()
                ? CarbonImmutable::createFromFormat($format, $value)
                : Date::createFromFormat($format, $value);
        } catch (InvalidFormatException) {
            $date = null;
        }

        return $date ?? Date::parse($value);
    }

    /**
     * Determine if the given value is a standard date format.
     */
    protected function isStandardDateFormat(string $value): bool
    {
        // The pattern matches ten characters at most, and a line break after them. A stored timestamp is longer.
        return strlen($value) <= 11 && preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value);
    }

    /**
     * Convert a DateTime to a storable string.
     */
    public function fromDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (static::$defaultDateStorage[static::class] ??= static::inheritsModelMethods(['asDateTime', 'isStandardDateFormat', 'fromDateTime'])) {
            if (is_string($value)) {
                // A stored UTC timestamp converts to itself.
                if (static::serializeStoredDate($value) !== null && $this->storesUtcTimestampsAsGiven()) {
                    return $value;
                }
            } elseif ($value instanceof CarbonImmutable && self::usesDefaultDateFactory()) {
                // The default factory copies a date of its own class with a clone, which formats as the date does.
                return $value->format($this->getDateFormat());
            }
        }

        return $this->asDateTime($value)->format(
            $this->getDateFormat()
        );
    }

    /**
     * Return a timestamp as unix timestamp.
     */
    protected function asTimestamp(mixed $value): int
    {
        return $this->asDateTime($value)->getTimestamp();
    }

    /**
     * Prepare a date for array / JSON serialization.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        // The default immutable date serializes without mutation. A subclass can override toJSON().
        if ($date::class === CarbonImmutable::class) {
            return $date->toJSON();
        }

        return $date instanceof DateTimeImmutable
            ? CarbonImmutable::instance($date)->toJSON()
            // @phpstan-ignore hypervel.mutableDate (copies the date only to serialize it, keeping a mutable Carbon subclass's toJSON())
            : Carbon::instance($date)->toJSON();
    }

    /**
     * Get the attributes that should be converted to dates.
     *
     * @return array<int, null|string>
     */
    public function getDates(): array
    {
        return $this->usesTimestamps() ? [
            $this->getCreatedAtColumn(),
            $this->getUpdatedAtColumn(),
        ] : [];
    }

    /**
     * Get the format for database stored dates.
     */
    public function getDateFormat(): string
    {
        return $this->dateFormat ?: $this->getConnectionDateFormat();
    }

    /**
     * Set the date format used by the model.
     *
     * @return $this
     */
    public function setDateFormat(string $format): static
    {
        $this->dateFormat = $format;

        return $this;
    }

    /**
     * Determine whether an attribute should be cast to a native type.
     *
     * @param null|array<int, string>|string $types
     */
    public function hasCast(string $key, array|string|null $types = null): bool
    {
        if (array_key_exists($key, $this->getCasts())) {
            return $types ? in_array($this->getCastType($key), (array) $types, true) : true;
        }

        return false;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<array-key, string>
     */
    public function getCasts(): array
    {
        if ($this->getIncrementing()) {
            // @phpstan-ignore assign.propertyType (The model stores normalized cast strings.), return.type (The key type is also a string.)
            return $this->mergedCastsCache ??= array_replace(
                [$this->getKeyName() => $this->getKeyType()],
                $this->casts,
            );
        }

        // @phpstan-ignore return.type (Model initialization and mergeCasts normalize declarations to strings.)
        return $this->casts;
    }

    /**
     * Get the cast getCasts() gives the key when the model's own casts give it none.
     */
    private function keyCast(): ?string
    {
        return (static::$defaultKeyCasts[static::class] ??= static::inheritsModelMethods(self::KEY_CAST_METHODS))
            ? ($this->incrementing ? $this->keyType : null)
            : ($this->getIncrementing() ? $this->getKeyType() : null);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<array-key, list{string, ...<int|string>}|string|Stringable>
     */
    protected function casts(): array
    {
        return [];
    }

    /**
     * Get the default attribute values for the model.
     *
     * @return array<array-key, mixed>
     */
    protected function defaults(): array
    {
        return [];
    }

    /**
     * Merge the default values into the model's attributes.
     */
    protected function mergeDefaultAttributes(): void
    {
        $this->attributes = self::mergeAttributeMaps($this->attributes, $this->defaults());
    }

    /**
     * Determine whether a value is Date / DateTime castable for inbound manipulation.
     */
    protected function isDateCastable(string $key): bool
    {
        return $this->castMetadataCache['dateCastable'][$key] ??= $this->hasCast($key, ['date', 'datetime', 'immutable_date', 'immutable_datetime']);
    }

    /**
     * Determine whether a value is Date / DateTime custom-castable for inbound manipulation.
     */
    protected function isDateCastableWithCustomFormat(string $key): bool
    {
        return $this->castMetadataCache['dateCastableWithCustomFormat'][$key] ??= $this->hasCast($key, ['custom_datetime', 'immutable_custom_datetime']);
    }

    /**
     * Determine whether a value is JSON castable for inbound manipulation.
     */
    protected function isJsonCastable(string $key): bool
    {
        return $this->castMetadataCache['jsonCastable'][$key] ??= $this->hasCast($key, ['array', 'json', 'json:unicode', 'object', 'collection', 'encrypted:array', 'encrypted:collection', 'encrypted:json', 'encrypted:object']);
    }

    /**
     * Determine whether a value is an encrypted castable for inbound manipulation.
     */
    protected function isEncryptedCastable(string $key): bool
    {
        return $this->castMetadataCache['encryptedCastable'][$key] ??= $this->hasCast($key, ['encrypted', 'encrypted:array', 'encrypted:collection', 'encrypted:json', 'encrypted:object']);
    }

    /**
     * Determine whether a value is an encrypted class castable for inbound manipulation.
     */
    protected function isEncryptedClassCastable(string $key): bool
    {
        return $this->isClassCastable($key)
            && Str::startsWith($this->getCasts()[$key], [AsEncryptedArrayObject::class, AsEncryptedCollection::class]);
    }

    /**
     * Determine if the given key is cast using a custom class.
     *
     * @throws InvalidCastException
     */
    protected function isClassCastable(string $key): bool
    {
        if (isset($this->castMetadataCache['classCastable'][$key])) {
            return $this->castMetadataCache['classCastable'][$key];
        }

        $casts = $this->getCasts();

        if (! array_key_exists($key, $casts)) {
            return $this->castMetadataCache['classCastable'][$key] = false;
        }

        $castType = $this->parseCasterClass($casts[$key]);

        // Unlike Laravel, a primitive cast in another case, such as BOOLEAN, is primitive here too, as getCastType()
        // normalizes it for reads, so writes do not throw.
        if (in_array($castType, static::$primitiveCastTypes) || in_array($this->getCastType($key), static::$primitiveCastTypes)) {
            return $this->castMetadataCache['classCastable'][$key] = false;
        }

        if (class_exists($castType)) {
            return $this->castMetadataCache['classCastable'][$key] = true;
        }

        throw new InvalidCastException($this, $key, $castType);
    }

    /**
     * Determine if the given key is cast using an enum.
     */
    protected function isEnumCastable(string $key): bool
    {
        if (isset($this->castMetadataCache['enumCastable'][$key])) {
            return $this->castMetadataCache['enumCastable'][$key];
        }

        $casts = $this->getCasts();

        if (! array_key_exists($key, $casts)) {
            return $this->castMetadataCache['enumCastable'][$key] = false;
        }

        $castType = $casts[$key];

        if (in_array($castType, static::$primitiveCastTypes)) {
            return $this->castMetadataCache['enumCastable'][$key] = false;
        }

        if (is_subclass_of($castType, Castable::class)) {
            return $this->castMetadataCache['enumCastable'][$key] = false;
        }

        return $this->castMetadataCache['enumCastable'][$key] = enum_exists($castType);
    }

    /**
     * Determine if the key is deviable using a custom class.
     *
     * @throws InvalidCastException
     */
    protected function isClassDeviable(string $key): bool
    {
        if (isset($this->castMetadataCache['classDeviable'][$key])) {
            return $this->castMetadataCache['classDeviable'][$key];
        }

        if (! $this->isClassCastable($key)) {
            return $this->castMetadataCache['classDeviable'][$key] = false;
        }

        $castType = $this->resolveCasterClass($key);

        return $this->castMetadataCache['classDeviable'][$key] = method_exists($castType::class, 'increment') && method_exists($castType::class, 'decrement');
    }

    /**
     * Determine if the key is serializable using a custom class.
     *
     * @throws InvalidCastException
     */
    protected function isClassSerializable(string $key): bool
    {
        return $this->castMetadataCache['classSerializable'][$key] ??= ! $this->isEnumCastable($key)
            && $this->isClassCastable($key)
            && method_exists($this->resolveCasterClass($key), 'serialize');
    }

    /**
     * Determine if the key is comparable using a custom class.
     */
    protected function isClassComparable(string $key): bool
    {
        return $this->castMetadataCache['classComparable'][$key] ??= ! $this->isEnumCastable($key)
            && $this->isClassCastable($key)
            && method_exists($this->resolveCasterClass($key), 'compare');
    }

    /**
     * Resolve the custom caster class for a given key.
     */
    protected function resolveCasterClass(string $key): mixed
    {
        $castType = $this->getCasts()[$key];

        if ($caster = static::$casterCache[static::class][$castType] ?? null) {
            return $caster;
        }

        $arguments = [];

        $castClass = $castType;

        if (is_string($castClass) && str_contains($castClass, ':')) {
            $segments = explode(':', $castClass, 2);

            $castClass = $segments[0];
            $arguments = explode(',', $segments[1]);
        }

        if (is_subclass_of($castClass, Castable::class)) {
            $castClass = $castClass::castUsing($arguments);
        }

        $caster = is_object($castClass) ? $castClass : new $castClass(...$arguments);

        if (self::canShareCast($key, $castType)) {
            static::$casterCache[static::class][$castType] = $caster;
        }

        return $caster;
    }

    /**
     * Flush the caster cache for the model.
     *
     * Clears the worker-wide caster instance cache shared by every coroutine;
     * next attribute access rebuilds the casters.
     */
    public static function flushCasterCache(): void
    {
        static::$casterCache = [];
    }

    /**
     * Parse the given caster class, removing any arguments.
     */
    protected function parseCasterClass(string $class): string
    {
        return ! str_contains($class, ':')
            ? $class
            : explode(':', $class, 2)[0];
    }

    /**
     * Merge the cast class and attribute cast attributes back into the model.
     */
    protected function mergeAttributesFromCachedCasts(): void
    {
        $this->mergeAttributesFromClassCasts();
        $this->mergeAttributesFromAttributeCasts();
    }

    /**
     * Merge the cast class and attribute cast attribute back into the model.
     */
    protected function mergeAttributeFromCachedCasts(string $key): void
    {
        $this->mergeAttributeFromClassCasts($key);
        $this->mergeAttributeFromAttributeCasts($key);
    }

    /**
     * Merge the cast class attributes back into the model.
     */
    protected function mergeAttributesFromClassCasts(): void
    {
        foreach ($this->classCastCache as $key => $value) {
            $this->mergeAttributeFromClassCasts((string) $key);
        }
    }

    /**
     * Merge the cast class attribute back into the model.
     */
    protected function mergeAttributeFromClassCasts(string $key): void
    {
        if (! isset($this->classCastCache[$key])) {
            return;
        }

        $value = $this->classCastCache[$key];
        $caster = $this->resolveCasterClass($key);

        $attributes = $caster instanceof CastsInboundAttributes
            ? [$key => $value]
            : $this->normalizeCastClassResponse($key, $caster->set($this, $key, $value, $this->attributes));

        if ($this->mergeCachedCastAttributes($attributes, $this->classCastStoredValues[$key])) {
            unset($this->classCastCache[$key], $this->classCastStoredValues[$key]);
        }
    }

    /**
     * Merge the cast class attributes back into the model.
     */
    protected function mergeAttributesFromAttributeCasts(): void
    {
        foreach ($this->attributeCastCache as $key => $value) {
            $this->mergeAttributeFromAttributeCasts((string) $key);
        }
    }

    /**
     * Merge the cast class attribute back into the model.
     */
    protected function mergeAttributeFromAttributeCasts(string $key): void
    {
        if (! array_key_exists($key, $this->attributeCastCache)) {
            return;
        }

        $value = $this->attributeCastCache[$key];
        $names = static::$attributeMethodNames[static::class][$key] ?? $this->resolveAttributeMethodNames($key);
        $attribute = $value === null ? null : $this->{$names['camel']}();

        // Cached nulls and get-only accessors have no writeback. Refresh them when
        // their raw input changes without invoking a setter or guessing dependencies.
        if ($attribute === null || ($attribute->get && ! $attribute->set)) {
            if (($this->attributes[$key] ?? null) !== ($this->attributeCastStoredValues[$key][$key] ?? null)) {
                unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
            }

            return;
        }

        $callback = $attribute->set ?: function ($value) use ($key) {
            $this->attributes[$key] = $value;
        };

        // Preserve writes performed by the setter before merging its returned values.
        $attributes = $this->normalizeCastClassResponse($key, $callback($value, $this->attributes));

        if ($this->mergeCachedCastAttributes($attributes, $this->attributeCastStoredValues[$key])) {
            unset($this->attributeCastCache[$key], $this->attributeCastStoredValues[$key]);
        }
    }

    /**
     * Merge cached cast values, advance their baseline, and indicate whether stored replacements took precedence.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $storedValues
     */
    protected function mergeCachedCastAttributes(array $attributes, array &$storedValues): bool
    {
        $replaced = false;

        // Replaced backing values take precedence over cached edits. Keep edits
        // to other columns; unrelated attributes can change independently,
        // including encrypted casts that are written back during reads.
        foreach ($attributes as $column => $attribute) {
            if (($this->attributes[$column] ?? null) !== ($storedValues[$column] ?? null)) {
                unset($attributes[$column]);
                $replaced = true;
            }
        }

        $this->attributes = array_replace($this->attributes, $attributes);

        if (! $replaced) {
            // Partial responses retain omitted columns. Skip unchanged values so
            // read-only writeback does not copy the shared attribute snapshot.
            foreach ($attributes as $column => $attribute) {
                if (($storedValues[$column] ?? null) !== $attribute) {
                    $storedValues[$column] = $attribute;
                }
            }
        }

        return $replaced;
    }

    /**
     * Normalize the response from a custom class caster.
     *
     * @return array<array-key, mixed>
     */
    protected function normalizeCastClassResponse(string $key, mixed $value): array
    {
        return is_array($value) ? $value : [$key => $value];
    }

    /**
     * Get all of the current attributes on the model.
     *
     * @return array<array-key, mixed>
     */
    public function getAttributes(): array
    {
        $this->mergeAttributesFromCachedCasts();

        return $this->attributes;
    }

    /**
     * Get all of the current attributes on the model for an insert operation.
     *
     * @return array<array-key, mixed>
     */
    protected function getAttributesForInsert(): array
    {
        return $this->getAttributes();
    }

    /**
     * Prepare the model's insert attributes for database binding.
     *
     * @internal
     * @return array<array-key, mixed>
     */
    public function getDatabaseAttributesForInsert(): array
    {
        return $this->prepareBinaryAttributesForDatabase($this->getAttributesForInsert());
    }

    /**
     * Determine whether the given attribute uses the binary cast.
     */
    private function isBinaryCast(?string $cast): bool
    {
        return $cast === AsBinary::class
            || ($cast !== null && str_starts_with($cast, AsBinary::class . ':'));
    }

    /**
     * Wrap raw binary attribute bytes or streams for database binding.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    public function prepareBinaryAttributesForDatabase(array $attributes): array
    {
        $casts = $this->getCasts();

        foreach ($attributes as $key => $value) {
            if (! $this->isBinaryCast($casts[$key] ?? null)) {
                continue;
            }

            if (is_resource($value)) {
                $attributes[$key] = BinaryParameter::fromStream($value);
            } elseif (is_string($value)) {
                $attributes[$key] = new BinaryParameter($value);
            }
        }

        return $attributes;
    }

    /**
     * Encode a binary attribute's cast value, such as a UUID string, for database binding.
     *
     * Preserve explicit binary parameters and raw streams without encoding them again.
     */
    public function encodeBinaryAttributeForDatabase(string $key, mixed $value): mixed
    {
        if ($value instanceof BinaryParameter || ! $this->isBinaryCast($this->getCasts()[$key] ?? null)) {
            return $value;
        }

        if (is_resource($value)) {
            return BinaryParameter::fromStream($value);
        }

        $bytes = $this->resolveCasterClass($key)->set($this, $key, $value, $this->attributes)[$key];

        return is_string($bytes) ? new BinaryParameter($bytes) : $bytes;
    }

    /**
     * Set the array of model attributes. No checking is done.
     *
     * @param array<array-key, mixed> $attributes
     * @return $this
     */
    public function setRawAttributes(array $attributes, bool $sync = false): static
    {
        $this->attributes = $attributes;

        // Laravel clears these after syncing, which writes objects from the old row over the replacement values.
        $this->classCastCache = [];
        $this->classCastStoredValues = [];
        $this->attributeCastCache = [];
        $this->attributeCastStoredValues = [];

        if ($sync) {
            $this->syncOriginal();
        }

        return $this;
    }

    /**
     * Get the model's original attribute values.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    public function getOriginal(?string $key = null, mixed $default = null): mixed
    {
        return (new static)->setRawAttributes(
            $this->original,
            sync: true
        )->getOriginalWithoutRewindingModel($key, $default);
    }

    /**
     * Get the model's original attribute values.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    protected function getOriginalWithoutRewindingModel(?string $key = null, mixed $default = null): mixed
    {
        if ($key !== null && $key !== '') {
            return $this->transformModelValue(
                $key,
                Arr::get($this->original, $key, $default)
            );
        }

        return (new Collection($this->original))
            ->mapWithKeys(fn ($value, $key) => [$key => $this->transformModelValue((string) $key, $value)])
            ->all();
    }

    /**
     * Get the model's raw original attribute values.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    public function getRawOriginal(?string $key = null, mixed $default = null): mixed
    {
        return Arr::get($this->original, $key, $default);
    }

    /**
     * Get a subset of the model's attributes.
     *
     * @param array<string>|mixed $attributes
     * @return array<array-key, mixed>
     */
    public function only(mixed $attributes): array
    {
        $results = [];

        foreach (is_array($attributes) ? $attributes : func_get_args() as $attribute) {
            $results[$attribute] = $this->getAttribute(is_int($attribute) ? (string) $attribute : $attribute);
        }

        return $results;
    }

    /**
     * Get all attributes except the given ones.
     *
     * @param array<string>|mixed $attributes
     * @return array<array-key, mixed>
     */
    public function except(mixed $attributes): array
    {
        $excluded = array_flip(is_array($attributes) ? $attributes : func_get_args());

        $results = [];

        foreach ($this->getAttributes() as $key => $value) {
            if (! isset($excluded[$key])) {
                $results[$key] = $this->getAttribute((string) $key);
            }
        }

        return $results;
    }

    /**
     * Sync the original attributes with the current.
     *
     * @return $this
     */
    public function syncOriginal(): static
    {
        $this->original = $this->getAttributes();

        return $this;
    }

    /**
     * Sync a single original attribute with its current value.
     *
     * @return $this
     */
    public function syncOriginalAttribute(string $attribute): static
    {
        return $this->syncOriginalAttributes($attribute);
    }

    /**
     * Sync multiple original attribute with their current values.
     *
     * @param array<string>|string $attributes
     * @return $this
     */
    public function syncOriginalAttributes(array|string $attributes): static
    {
        $attributes = is_array($attributes) ? $attributes : func_get_args();

        $modelAttributes = $this->getAttributes();

        foreach ($attributes as $attribute) {
            $this->original[$attribute] = $modelAttributes[$attribute];
        }

        return $this;
    }

    /**
     * Sync the changed attributes.
     *
     * @return $this
     */
    public function syncChanges(): static
    {
        /** @var null|array{model: static, changes: array<array-key, mixed>} $pending */
        $pending = CoroutineContext::get(self::SYNC_CHANGES_CONTEXT_KEY);

        return $this->storeChanges(($pending['model'] ?? null) === $this ? $pending['changes'] : $this->getDirty());
    }

    /**
     * Sync the supplied changed attributes.
     *
     * @param array<array-key, mixed> $changes
     * @return $this
     */
    private function syncChangesFrom(array $changes): static
    {
        if (static::$defaultChangeSync[static::class] ??= static::inheritsModelMethods(['syncChanges'])) {
            return $this->storeChanges($changes);
        }

        // Pass stored values through the zero-argument hook so overrides run without repeating cached setters.
        $previous = CoroutineContext::get(self::SYNC_CHANGES_CONTEXT_KEY);
        CoroutineContext::set(self::SYNC_CHANGES_CONTEXT_KEY, ['model' => $this, 'changes' => $changes]);

        try {
            return $this->syncChanges();
        } finally {
            CoroutineContext::set(self::SYNC_CHANGES_CONTEXT_KEY, $previous);
        }
    }

    /**
     * Store the changed attributes and the values they replaced.
     *
     * @param array<array-key, mixed> $changes
     * @return $this
     */
    private function storeChanges(array $changes): static
    {
        $this->changes = $changes;
        $this->previous = array_intersect_key($this->getRawOriginal(), $changes);

        return $this;
    }

    /**
     * Determine if the model or any of the given attribute(s) have been modified.
     *
     * @param null|array<string>|string $attributes
     */
    public function isDirty(array|string|null $attributes = null): bool
    {
        // One name, or none, is answered without the list of every changed attribute.
        if (! is_array($attributes) && func_num_args() <= 1
            && (static::$defaultDirtyChecks[static::class] ??= static::inheritsModelMethods(['getDirty', 'hasChanges']))) {
            if ($attributes !== null) {
                return array_key_exists($attributes, $this->getAttributes()) && ! $this->originalIsEquivalent($attributes);
            }

            // Known difference: the first changed attribute ends the search, so a comparison
            // that would throw for a later attribute is not reached.
            foreach ($this->getAttributes() as $key => $value) {
                if (! $this->originalIsEquivalent((string) $key)) {
                    return true;
                }
            }

            return false;
        }

        // Unlike Laravel, an explicit null names no attribute, as leaving the argument out does.
        return $this->hasChanges(
            $this->getDirty(),
            is_array($attributes) || ($attributes === null && func_num_args() <= 1) ? (array) $attributes : func_get_args()
        );
    }

    /**
     * Determine if the model or all the given attribute(s) have remained the same.
     *
     * @param null|array<string>|string $attributes
     */
    public function isClean(array|string|null $attributes = null): bool
    {
        return ! $this->isDirty(...func_get_args());
    }

    /**
     * Discard attribute changes and reset the attributes to their original state.
     *
     * @return $this
     */
    public function discardChanges(): static
    {
        [$this->attributes, $this->changes, $this->previous] = [$this->original, [], []];

        $this->classCastCache = [];
        $this->classCastStoredValues = [];
        $this->attributeCastCache = [];
        $this->attributeCastStoredValues = [];

        return $this;
    }

    /**
     * Determine if the model or any of the given attribute(s) were changed when the model was last saved.
     *
     * @param null|array<string>|string $attributes
     */
    public function wasChanged(array|string|null $attributes = null): bool
    {
        // Unlike Laravel, an explicit null names no attribute, as leaving the argument out does.
        return $this->hasChanges(
            $this->getChanges(),
            is_array($attributes) || ($attributes === null && func_num_args() <= 1) ? (array) $attributes : func_get_args()
        );
    }

    /**
     * Determine if any of the given attributes were changed when the model was last saved.
     *
     * @param array<string> $changes
     * @param null|array<string>|string $attributes
     */
    protected function hasChanges(array $changes, array|string|null $attributes = null): bool
    {
        // If no specific attributes were provided, we will just see if the dirty array
        // already contains any attributes. If it does we will just return that this
        // count is greater than zero. Else, we need to check specific attributes.
        if ($attributes === null || $attributes === [] || $attributes === '') {
            return count($changes) > 0;
        }

        // Here we will spin through every attribute and see if this is in the array of
        // dirty attributes. If it is, we will return true and if we make it through
        // all of the attributes for the entire array we will return false at end.
        foreach (Arr::wrap($attributes) as $attribute) {
            if (array_key_exists($attribute, $changes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the attributes that have been changed since the last sync.
     *
     * @return array<array-key, mixed>
     */
    public function getDirty(): array
    {
        return $this->getDirtyFromAttributes($this->getAttributes());
    }

    /**
     * Get the changed values from the supplied attribute set.
     *
     * The supplied array determines the output keys and values, while attribute
     * equivalence remains based on the model's current state.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    private function getDirtyFromAttributes(array $attributes): array
    {
        $dirty = [];

        foreach ($attributes as $key => $value) {
            if (! $this->originalIsEquivalent((string) $key)) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Get the attributes that have been changed since the last sync for an update operation.
     *
     * @return array<array-key, mixed>
     */
    protected function getDirtyForUpdate(): array
    {
        return $this->getDirty();
    }

    /**
     * Get the attributes that were changed when the model was last saved.
     *
     * @return array<array-key, mixed>
     */
    public function getChanges(): array
    {
        return $this->changes;
    }

    /**
     * Get the attributes that were previously original before the model was last saved.
     *
     * @return array<array-key, mixed>
     */
    public function getPrevious(): array
    {
        return $this->previous;
    }

    /**
     * Determine if the new and old values for a given key are equivalent.
     */
    public function originalIsEquivalent(string $key): bool
    {
        if (! array_key_exists($key, $this->original)) {
            return false;
        }

        $attribute = array_key_exists($key, $this->attributes) ? $this->attributes[$key] : Arr::get($this->attributes, $key);
        $original = $this->original[$key];

        if ($attribute === $original) {
            return true;
        }
        if (is_null($attribute)) {
            return false;
        }

        // Most changed attributes have no cast or a common one, so their kind is read
        // from the cast itself and they are compared without walking the checks below.
        $kind = null;

        if (static::$defaultAttributeComparisons[static::class] ??= static::inheritsModelMethods(self::ATTRIBUTE_COMPARISON_METHODS)) {
            $cast = $this->casts[$key] ?? ($key === $this->primaryKey ? $this->keyCast() : null);
            // @phpstan-ignore offsetAccess.invalidOffset (Model initialization and mergeCasts normalize declarations to strings.)
            $kind = $cast === null ? 'none' : (self::DIRECT_CASTS[$cast] ?? null);
        }

        // While the model uses timestamps its timestamp columns are dates, whatever their cast.
        if ($kind === null
            ? $this->isDateAttribute($key) || $this->isDateCastableWithCustomFormat($key)
            : $kind === 'date' || (($key === static::UPDATED_AT || $key === static::CREATED_AT) && $this->usesTimestamps())) {
            // A stored UTC timestamp, null and '' each convert to themselves, and the two values already differ.
            // serializeStoredDate() accepts only such timestamps.
            if (is_string($attribute)
                && ($original === null || is_string($original))
                && (static::$defaultDateStorage[static::class] ??= static::inheritsModelMethods(['asDateTime', 'isStandardDateFormat', 'fromDateTime']))
                && ($attribute === '' || static::serializeStoredDate($attribute) !== null)
                && ($original === null || $original === '' || static::serializeStoredDate($original) !== null)
                && $this->storesUtcTimestampsAsGiven()) {
                return false;
            }

            return $this->fromDateTime($attribute)
                === $this->fromDateTime($original);
        }

        // The float and JSON kinds have comparisons of their own below.
        switch ($kind) {
            case 'none':
                return is_numeric($attribute) && is_numeric($original)
                    && strcmp((string) $attribute, (string) $original) === 0;
            case 'int':
                return $original !== null && (int) $attribute === (int) $original;
            case 'string':
                return $original !== null && (string) $attribute === (string) $original;
            case 'bool':
                return $original !== null && (bool) $attribute === (bool) $original;
        }

        if ($this->hasCast($key, ['object', 'collection'])) {
            return $this->jsonIsEquivalent($attribute, $original, $this->hasCast($key, ['object']));
        }
        if ($this->hasCast($key, ['real', 'float', 'double'])) {
            if ($original === null) {
                return false;
            }

            return abs($this->castAttribute($key, $attribute) - $this->castAttribute($key, $original)) < PHP_FLOAT_EPSILON * 4;
        }
        if ($this->isEncryptedCastable($key) && ! empty(static::currentEncrypter()->getPreviousKeys())) {
            return false;
        }
        if ($original !== null && $this->hasCast($key, ['encrypted:object', 'encrypted:collection'])) {
            return $this->jsonIsEquivalent(
                $this->fromEncryptedString($attribute),
                $this->fromEncryptedString($original),
                $this->hasCast($key, ['encrypted:object']),
            );
        }
        if ($this->hasCast($key, static::$primitiveCastTypes)) {
            $current = $this->castAttribute($key, $attribute);

            try {
                $original = $this->castAttribute($key, $original);
            } catch (JsonException) {
                return false;
            }

            return $current === $original;
        }
        if ($this->isClassCastable($key) && Str::startsWith($this->getCasts()[$key], [AsArrayObject::class, AsCollection::class])) {
            $current = $this->fromJson($attribute);

            try {
                $original = $this->fromJson($original);
            } catch (JsonException) {
                return false;
            }

            return $current === $original;
        }
        if ($this->isClassCastable($key) && Str::startsWith($this->getCasts()[$key], [AsEnumArrayObject::class, AsEnumCollection::class])) {
            $current = $this->fromJson($attribute);

            try {
                $original = $this->fromJson($original);
            } catch (JsonException) {
                return false;
            }

            return $current === $original;
        }
        if ($this->isClassCastable($key) && $original !== null && Str::startsWith($this->getCasts()[$key], [AsEncryptedArrayObject::class, AsEncryptedCollection::class])) {
            // These casts use Crypt, independently of the model's custom encrypter.
            if (empty(Crypt::getPreviousKeys())) {
                return Crypt::decryptString($attribute) === Crypt::decryptString($original);
            }

            return false;
        }
        if ($this->isClassComparable($key)) {
            return $this->compareClassCastableAttribute($key, $original, $attribute);
        }

        return is_numeric($attribute) && is_numeric($original)
            && strcmp((string) $attribute, (string) $original) === 0;
    }

    /**
     * Compare JSON values using the structure exposed by their cast.
     */
    protected function jsonIsEquivalent(string|int|float|null $attribute, string|int|float|null $original, bool $asObject): bool
    {
        $current = $this->fromJson($attribute, $asObject);

        try {
            $original = $this->fromJson($original, $asObject);
        } catch (JsonException) {
            return false;
        }

        // Object casts preserve nested objects versus arrays as well as scalar types.
        return $asObject ? serialize($current) === serialize($original) : $current === $original;
    }

    /**
     * Transform a raw model value using mutators, casts, etc.
     */
    protected function transformModelValue(string $key, mixed $value): mixed
    {
        // If the attribute has a get mutator, we will call that then return what
        // it returns as the value, which is useful for transforming values on
        // retrieval from the model to a form that is more useful for usage.
        if ($this->hasGetMutator($key)) {
            return $this->mutateAttribute($key, $value);
        }
        if ($this->hasAttributeGetMutator($key)) {
            return $this->mutateAttributeMarkedAttribute($key, $value);
        }

        // If the attribute exists within the cast array, we will convert it to
        // an appropriate native PHP type dependent upon the associated value
        // given with the key in the pair. Dayle made this comment line up.
        if ($this->hasCast($key)) {
            // Check before castAttribute() so a custom conversion cannot supply a default for an omitted column.
            if (! array_key_exists($key, $this->attributes)
                && $this->exists
                && ! $this->wasRecentlyCreated
                && ($this->isEnumCastable($key) || ! $this->isClassCastable($key))) {
                return $this->throwMissingAttributeExceptionIfApplicable($key);
            }

            return $this->castAttribute($key, $value);
        }

        if ($value === null && ! array_key_exists($key, $this->attributes)) {
            return $this->throwMissingAttributeExceptionIfApplicable($key);
        }

        // If the attribute is listed as a date, we will convert it to a DateTime
        // instance on retrieval, which makes it quite convenient to work with
        // date fields without having to create a mutator for each property.
        if ($value !== null
            && in_array($key, $this->getDates(), true)) {
            return $this->asDateTime($value);
        }

        return $value;
    }

    /**
     * Append attributes to query when building a query.
     *
     * @param array<string>|string $attributes
     * @return $this
     */
    public function append(array|string $attributes): static
    {
        $this->appends = array_values(array_unique(
            array_merge($this->appends, is_string($attributes) ? func_get_args() : $attributes)
        ));

        return $this;
    }

    /**
     * Get the accessors that are being appended to model arrays.
     *
     * @return array<string>
     */
    public function getAppends(): array
    {
        return $this->appends;
    }

    /**
     * Set the accessors to append to model arrays.
     *
     * @param array<string> $appends
     * @return $this
     */
    public function setAppends(array $appends): static
    {
        $this->appends = $appends;

        return $this;
    }

    /**
     * Merge new appended attributes with existing appended attributes on the model.
     *
     * @param array<string> $appends
     * @return $this
     */
    public function mergeAppends(array $appends): static
    {
        if ($appends === []) {
            return $this;
        }

        $this->appends = array_values(array_unique(array_merge($this->appends, $appends)));

        return $this;
    }

    /**
     * Return whether the accessor attribute has been appended.
     */
    public function hasAppended(string $attribute): bool
    {
        return in_array($attribute, $this->appends, true);
    }

    /**
     * Remove all appended properties from the model.
     *
     * @return $this
     */
    public function withoutAppends(): static
    {
        return $this->setAppends([]);
    }

    /**
     * Get the mutated attributes for a given instance.
     *
     * @return list<string>
     */
    public function getMutatedAttributes(): array
    {
        if (! isset(static::$mutatorCache[static::class])) {
            static::cacheMutatedAttributes($this);
        }

        return static::$mutatorCache[static::class];
    }

    /**
     * Extract and cache all the mutated attributes of a class.
     *
     * @param class-string|object $classOrInstance
     */
    public static function cacheMutatedAttributes(object|string $classOrInstance): void
    {
        $reflection = new ReflectionClass($classOrInstance);

        $class = $reflection->getName();

        // The class's serialization plan was compiled from the accessors found last time. A refusal
        // was not, and neither was the marker of a compile in progress, so both are left in place.
        if ((static::$serializationPlans[$class] ?? false) !== false) {
            unset(static::$serializationPlans[$class]);
        }

        $normalize = static fn (string $method): string => lcfirst(static::$snakeAttributes ? StrCache::snake($method) : $method);
        $attributes = array_map($normalize, static::getAttributeMarkedMutatorMethods($classOrInstance));

        static::$getAttributeMutatorCache[$class] = array_fill_keys($attributes, true);
        static::$mutatorCache[$class] = array_merge(array_map($normalize, static::getMutatorMethods($class)), $attributes);
    }

    /**
     * Get all of the attribute mutator methods.
     *
     * @return list<string>
     */
    protected static function getMutatorMethods(mixed $class): array
    {
        preg_match_all('/(?<=^|;)get([^;]+?)Attribute(;|$)/', implode(';', get_class_methods($class)), $matches);

        return $matches[1];
    }

    /**
     * Get all of the "Attribute" return typed attribute mutator methods.
     *
     * @return list<string>
     */
    protected static function getAttributeMarkedMutatorMethods(mixed $class): array
    {
        $instance = is_object($class) ? $class : new $class;

        $methods = [];

        foreach ((new ReflectionClass($instance))->getMethods() as $method) {
            $returnType = $method->getReturnType();

            if ($returnType instanceof ReflectionNamedType
                && $returnType->getName() === Attribute::class
                && is_callable($method->invoke($instance)->get)) {
                $methods[] = $method->name;
            }
        }

        return $methods;
    }

    /**
     * Resolve the method spellings of an attribute name not cached for this class.
     *
     * @return array{studly: string, camel: string}
     */
    protected function resolveAttributeMethodNames(string $key): array
    {
        $studly = Str::studly($key);
        $names = ['studly' => $studly, 'camel' => Str::lcfirst($studly)];

        // A name the mass assignment guard checks may be request input it is about to reject. The
        // marker holds the checking coroutine's ID, since a child coroutine can copy the context.
        if (CoroutineContext::get(self::GUARDING_ATTRIBUTE_CONTEXT_KEY) === Coroutine::id()) {
            return $names;
        }

        $class = static::class;

        // Dropping the older half at the limit lets names still in use return on their next
        // lookup without tracking each hit. The mutator caches drop the same names. Report
        // aliases and unusual accepted spellings, such as "first__name", also take slots: an
        // accepted tradeoff, since the limit bounds memory and churn only repeats lookups.
        if (count(static::$attributeMethodNames[$class] ?? []) >= self::MAX_ATTRIBUTE_LOOKUPS) {
            $remaining = static::$attributeMethodNames[$class] = array_slice(
                static::$attributeMethodNames[$class],
                intdiv(self::MAX_ATTRIBUTE_LOOKUPS, 2),
                preserve_keys: true
            );

            static::$attributeMutatorCache[$class] = array_intersect_key(static::$attributeMutatorCache[$class] ?? [], $remaining);
            static::$getAttributeMutatorCache[$class] = array_intersect_key(static::$getAttributeMutatorCache[$class] ?? [], $remaining);
            static::$setAttributeMutatorCache[$class] = array_intersect_key(static::$setAttributeMutatorCache[$class] ?? [], $remaining);
            static::$directAttributes[$class] = array_intersect_key(static::$directAttributes[$class] ?? [], $remaining);
            static::$directRelations[$class] = array_intersect_key(static::$directRelations[$class] ?? [], $remaining);
            static::$directWrites[$class] = array_intersect_key(static::$directWrites[$class] ?? [], $remaining);
        }

        return static::$attributeMethodNames[$class][$key] = $names;
    }

    /**
     * Cache a mutator check for an attribute whose method spellings are cached.
     *
     * @param array<class-string, array<string, bool>> $cache
     */
    protected function rememberAttributeMutator(array &$cache, string $key, bool $result): bool
    {
        if (isset(static::$attributeMethodNames[static::class][$key])) {
            $cache[static::class][$key] = $result;
        }

        return $result;
    }
}
