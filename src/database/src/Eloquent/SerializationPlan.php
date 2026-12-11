<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use function array_flip;
use function in_array;

/**
 * How the models of one class convert their stored attributes to an array.
 *
 * Converting a model works out the same facts for every instance: which keys are dates and which
 * have casts or accessors. A plan holds those answers for a class and one set of casts, worked out
 * once. What a model can change on its own without changing them, such as its hidden attributes,
 * is still read from each model.
 *
 * A plan converts in place only the keys whose result it reproduces exactly: plain values, scalar
 * casts and dates. Every other key is a general key and still goes through the general methods.
 *
 * @internal
 */
class SerializationPlan
{
    /**
     * The general step that serializes the timestamp columns.
     */
    public const int DATES = 1;

    /**
     * The general step that runs accessors.
     */
    public const int MUTATORS = 2;

    /**
     * The general step that applies casts.
     */
    public const int CASTS = 4;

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
     * The general keys, with the general steps each needs.
     *
     * @var array<array-key, int>
     */
    public private(set) array $general;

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
     * @param array<array-key, string> $casts the model's casts, as getCasts() gives them
     * @param bool $comparesCastProperties whether a model has the class's casts while the next five properties are the class's own
     * @param array<array-key, string> $declaredCasts the model's $casts property
     * @param array<int, string> $hidden
     * @param array<int, string> $visible
     * @param array<array-key, true> $timestamps the timestamp column names, as keys
     * @param list<string> $mutated the attributes that have an accessor
     * @param bool $defaultDateSerialization whether the class inherits the methods that parse and serialize a date
     * @param bool $sharesDateFormats whether the answers a pass holds decide if the class serializes stored dates directly
     * @param bool $inheritsConnectionName whether a connection name held as a string can be read without getConnectionName()
     * @param bool $inheritsAttributesToArray whether the plan can convert a model without calling attributesToArray()
     */
    public function __construct(
        array $casts,
        public readonly bool $comparesCastProperties,
        public readonly array $declaredCasts,
        public readonly bool $incrementing,
        public readonly ?string $primaryKey,
        public readonly string $keyType,
        public readonly bool $usesUniqueIds,
        public readonly array $hidden,
        public readonly array $visible,
        public readonly array $timestamps,
        public readonly array $mutated,
        public readonly bool $defaultDateSerialization,
        public readonly bool $sharesDateFormats,
        public readonly bool $inheritsConnectionName,
        public readonly bool $inheritsAttributesToArray,
    ) {
        $this->hiddenKeys = array_flip($hidden);
        $this->visibleKeys = array_flip($visible);
        $this->classify($casts);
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
        $dates = $scalars = $general = [];

        foreach ($this->timestamps + $casts + array_flip($this->mutated) as $key => $value) {
            $cast = $casts[$key] ?? null;
            // The cast step skips accessor keys with this same loose test.
            $isMutated = in_array($key, $this->mutated);
            $steps = (isset($this->timestamps[$key]) ? self::DATES : 0)
                | ($isMutated ? self::MUTATORS : ($cast === null ? 0 : self::CASTS));

            // Only these exact spellings are converted in place, as in addCastAttributesToArray().
            if ($isMutated) {
                $general[$key] = $steps;
            } elseif ($cast === null) {
                $dates[$key] = null;
            } elseif (($cast === 'datetime' || $cast === 'immutable_datetime')
                // The date step and then the cast step convert a timestamp column that has a date cast.
                // Converting it once gives the same string only with the framework's own date methods.
                // Known difference: a Date::use() handler then runs once for the column and not twice,
                // which shows only for a handler that moves the time on every call.
                && ($this->defaultDateSerialization || ! isset($this->timestamps[$key]))) {
                $dates[$key] = $cast;
            } elseif (isset($this->timestamps[$key])) {
                $general[$key] = $steps;
            } elseif ($cast === 'int' || $cast === 'integer') {
                $scalars[$key] = self::INTEGER;
            } elseif ($cast === 'bool' || $cast === 'boolean') {
                $scalars[$key] = self::BOOLEAN;
            } elseif ($cast === 'string') {
                $scalars[$key] = self::STRING;
            } else {
                $general[$key] = $steps;
            }
        }

        $this->casts = $casts;
        $this->dates = $dates;
        $this->scalars = $scalars;
        $this->general = $general;
    }
}
