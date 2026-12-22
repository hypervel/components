<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes\Validation;

use Attribute;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Data\Support\Validation\References\ExternalReference;
use Hypervel\Data\Support\Validation\ValidationPath;
use Hypervel\Support\Arr;
use Hypervel\Validation\Rules\NotIn as BaseNotIn;
use UnitEnum;

use function array_first;
use function array_map;
use function count;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class NotIn extends ObjectValidationAttribute
{
    protected ?BaseNotIn $rule = null;

    /** @var array<array-key, array<array-key, mixed>|Arrayable<array<array-key, mixed>>|BaseNotIn|ExternalReference|string|UnitEnum> */
    protected array $values;

    /**
     * Create a new not-in validation attribute.
     *
     * @param array<array-key, mixed>|Arrayable<array<array-key, mixed>>|BaseNotIn|ExternalReference|string|UnitEnum ...$values
     */
    public function __construct(array|Arrayable|string|UnitEnum|BaseNotIn|ExternalReference ...$values)
    {
        $this->values = $values;
    }

    /**
     * Get the Validator rule object.
     */
    public function getRule(ValidationPath $path): object|string
    {
        if ($this->rule !== null) {
            return $this->rule;
        }

        $values = array_map(
            fn (mixed $value) => $this->normalizePossibleExternalReferenceParameter($value),
            $this->values,
        );

        // A named argument keeps its string key in the variadic array.
        if (count($values) === 1 && ($rule = array_first($values)) instanceof BaseNotIn) {
            return $this->rule = $rule;
        }

        $values = array_map(
            fn (mixed $value) => $value instanceof Arrayable ? $value->toArray() : $value,
            $values,
        );
        $values = Arr::flatten($values);

        $values = array_map(function (mixed $value) {
            $value = $this->normalizePossibleExternalReferenceParameter($value);

            return $value instanceof Arrayable ? $value->toArray() : $value;
        }, $values);

        return new BaseNotIn(Arr::flatten($values));
    }

    /**
     * Get the Validator rule keyword.
     */
    public static function keyword(): string
    {
        return 'not_in';
    }

    /**
     * Create the attribute from normalized membership parameters.
     */
    public static function create(?string ...$parameters): static
    {
        return new static(new BaseNotIn($parameters));
    }
}
