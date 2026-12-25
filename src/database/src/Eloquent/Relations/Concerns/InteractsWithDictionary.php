<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use DateTimeInterface;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Number;
use InvalidArgumentException;
use UnitEnum;

use function Hypervel\Support\enum_value;
use function is_bool;
use function is_float;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function method_exists;

trait InteractsWithDictionary
{
    /**
     * Get a dictionary key attribute - casting it to a string if necessary.
     *
     * @return ($attribute is null ? null : int|string)
     *
     * @throws InvalidArgumentException
     */
    protected function getDictionaryKey(mixed $attribute): int|string|null
    {
        if (is_null($attribute) || is_string($attribute) || is_int($attribute)) {
            return $attribute;
        }

        if (is_object($attribute)) {
            if ($attribute instanceof DateTimeInterface) {
                // Some connections keep the UTC offset, which tells the times of a repeated hour apart.
                return $this instanceof Relation && $attribute->getMicrosecond() === 0
                    ? $attribute->format($this->getBaseQuery()->getGrammar()->getDateFormat())
                    : Model::normalizeKeyValue($attribute);
            }

            if (method_exists($attribute, '__toString')) {
                return $attribute->__toString();
            }

            if ($attribute instanceof UnitEnum) {
                return enum_value($attribute);
            }

            throw new InvalidArgumentException('Model attribute value is an object but does not have a __toString method.');
        }

        // Unlike Laravel, false matches the 0 that databases store for it.
        if (is_bool($attribute)) {
            return (int) $attribute;
        }

        return is_float($attribute) ? Number::toString($attribute) : (string) $attribute;
    }
}
