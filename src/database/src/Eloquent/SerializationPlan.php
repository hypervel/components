<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use ReflectionReference;

use function array_flip;

/**
 * How the models of one class convert their stored attributes to an array.
 *
 * Converting a model works out the same facts for every instance: which keys are dates and which
 * have casts or accessors. A plan holds those answers for a class and one set of casts, worked out
 * once. What a model can change on its own without changing them, such as its hidden attributes,
 * is still read from each model.
 *
 * Accessors run before the remaining casts so custom conversions observe the same order as
 * they do when the model converts each attribute through its own methods.
 *
 * @internal
 */
class SerializationPlan
{
    /**
     * A cast to an integer.
     */
    public const int INTEGER = 1;

    /**
     * A cast to a boolean.
     */
    public const int BOOLEAN = 2;

    /**
     * A cast to a string.
     */
    public const int STRING = 3;

    private const array SCALAR_CASTS = [
        'int' => self::INTEGER, 'integer' => self::INTEGER,
        'bool' => self::BOOLEAN, 'boolean' => self::BOOLEAN,
        'string' => self::STRING,
    ];

    /**
     * The casts the plan's keys follow from.
     *
     * @var array<array-key, string>
     */
    public private(set) array $casts;

    /**
     * The keys that hold dates, with the cast of each.
     *
     * Null marks a timestamp column without a cast, which is only a date while the model uses its timestamps.
     *
     * @var array<array-key, null|string>
     */
    public private(set) array $dates;

    /**
     * The keys with a scalar cast, and which.
     *
     * @var array<array-key, int>
     */
    public private(set) array $scalars;

    /**
     * The casts to apply after accessors, in declaration order.
     *
     * @var array<array-key, string>
     */
    public private(set) array $remainingCasts;

    /** @var array<array-key, string> */
    public readonly array $declaredCasts;

    /** @var array<int, string> */
    public readonly array $hidden;

    /** @var array<int, string> */
    public readonly array $visible;

    /**
     * The class's hidden attribute names, as keys.
     *
     * @var array<array-key, int>
     */
    public readonly array $hiddenKeys;

    /**
     * The class's visible attribute names, as keys.
     *
     * @var array<array-key, int>
     */
    public readonly array $visibleKeys;

    /**
     * The plan last used for a model of the class whose casts were changed.
     */
    private ?self $variant = null;

    /**
     * Create a new serialization plan from the settings of a newly constructed model of the class.
     *
     * @param array<array-key, string> $casts the cast definitions this plan can serialize
     * @param bool $comparesCastProperties whether a model has the class's casts while the next five properties are the class's own
     * @param array<array-key, string> $declaredCasts the model's $casts property
     * @param array<int, string> $hidden
     * @param array<int, string> $visible
     * @param null|array<array-key, null> $timestamps the date map before casts are applied, or null for instance-specific dates
     * @param list<string> $mutated the attributes that have an accessor
     * @param bool $defaultCastSerialization whether the class inherits the methods that convert primitive casts
     * @param bool $defaultDateSerialization whether the class inherits the methods that parse and serialize a date
     * @param bool $sharesDateFormats whether the answers a pass holds decide if the class serializes stored dates directly
     * @param bool $inheritsConnectionName whether a connection name held as a string can be read without getConnectionName()
     * @param bool $inheritsAttributesToArray whether the plan can convert a model without calling attributesToArray()
     */
    public function __construct(
        array $casts,
        public readonly bool $comparesCastProperties,
        array $declaredCasts,
        public readonly bool $incrementing,
        public readonly ?string $primaryKey,
        public readonly string $keyType,
        public readonly bool $usesUniqueIds,
        array $hidden,
        array $visible,
        public readonly ?array $timestamps,
        public readonly array $mutated,
        public readonly bool $defaultCastSerialization,
        public readonly bool $defaultDateSerialization,
        public readonly bool $sharesDateFormats,
        public readonly bool $inheritsConnectionName,
        public readonly bool $inheritsAttributesToArray,
    ) {
        $this->declaredCasts = self::snapshot($declaredCasts);
        $this->hidden = self::snapshot($hidden);
        $this->visible = self::snapshot($visible);
        $this->hiddenKeys = array_flip($this->hidden);
        $this->visibleKeys = array_flip($this->visible);
        $this->classify($casts);
    }

    /**
     * Detach references so the plan's settings cannot change independently of the keys derived from them.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $values
     * @return array<TKey, TValue>
     */
    private static function snapshot(array $values): array
    {
        foreach ($values as $key => $value) {
            if (ReflectionReference::fromArrayElement($values, $key) !== null) {
                return self::copyValues($values);
            }
        }

        return $values;
    }

    /**
     * Copy each value without carrying over PHP references.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $values
     * @return array<TKey, TValue>
     */
    private static function copyValues(array $values): array
    {
        $copy = [];

        foreach ($values as $key => $value) {
            $copy[$key] = $value;
        }

        return $copy;
    }

    /**
     * Get the plan for a model of the class whose casts were changed to the given ones.
     *
     * The models of one query share their casts, so the last plan is kept for the next model.
     *
     * @param array<array-key, string> $casts
     */
    public function forCasts(array $casts): self
    {
        if ($this->variant?->casts === $casts) {
            return $this->variant;
        }

        $variant = clone $this;
        // The copy would otherwise hold the plan it replaces, and that one the plan before it.
        $variant->variant = null;
        $variant->classify($casts);

        return $this->variant = $variant;
    }

    /**
     * Work out how each key that has a cast, an accessor or a timestamp is converted.
     *
     * @param array<array-key, string> $casts
     */
    private function classify(array $casts): void
    {
        $dates = $this->timestamps ?? [];
        $scalars = $remainingCasts = [];
        $mutated = $this->mutated === [] ? [] : array_flip($this->mutated);
        $scalarCasts = $this->defaultCastSerialization ? self::SCALAR_CASTS : [];
        $dateCasts = $this->defaultCastSerialization && $this->defaultDateSerialization;

        foreach ($casts as $key => $cast) {
            if (ReflectionReference::fromArrayElement($casts, $key) !== null) {
                $casts = self::copyValues($casts);
            }

            if (isset($mutated[$key])) {
                continue;
            }

            if (isset($scalarCasts[$cast])) {
                $scalars[$key] = $scalarCasts[$cast];
            } elseif ($dateCasts && ($cast === 'datetime' || $cast === 'immutable_datetime')) {
                // Custom date methods must run after accessors for casts, even on columns
                // already serialized as timestamps. The default methods combine both steps,
                // so a Date::use() handler runs once instead of twice on those columns.
                $dates[$key] = $cast;
            } else {
                $remainingCasts[$key] = $cast;
            }
        }

        $this->casts = $casts;
        $this->dates = $dates;
        $this->scalars = $scalars;
        $this->remainingCasts = $remainingCasts;
    }
}
