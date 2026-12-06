<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Yaml\BigInteger;

use function abs;
use function count;
use function floor;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function pack;
use function strtolower;

class LiteralValue
{
    /**
     * Recognize exactly the integral values accepted by generated wire conversion.
     */
    public static function isInteger(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value)
            && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value);
    }

    /**
     * Match effective wire kinds without coercing numeric strings or unsafe floats.
     *
     * @param null|list<string> $types
     */
    public static function accepts(?array $types, SourceNode $value): bool
    {
        return $types === null || in_array(strtolower($value->kind->name), $types, true)
            || ($value->kind === SourceKind::Integer && in_array('number', $types, true))
            || (self::isInteger($value->value) && in_array('integer', $types, true));
    }

    /**
     * Index scalar wire values without changing source-patch equality or losing integer precision.
     */
    public static function key(BigInteger|string|int|float|bool|null $value): string
    {
        if ($value instanceof BigInteger) {
            return 'integer:' . $value->toString();
        }

        if (self::isInteger($value)) {
            return 'integer:' . (int) $value;
        }

        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => 'number:' . pack('E', $value),
            default => 'string:' . $value,
        };
    }

    /**
     * Compare fixed JSON literals without treating object order or safe integral spelling as significant.
     */
    public static function equals(SourceNode $left, SourceNode $right): bool
    {
        if (! is_array($left->value) && ! is_array($right->value)) {
            return self::key($left->value) === self::key($right->value);
        }

        if ($left->kind !== $right->kind || ! is_array($left->value) || ! is_array($right->value)
            || count($left->value) !== count($right->value)) {
            return false;
        }

        foreach ($left->value as $key => $value) {
            $candidate = $right->get($key);

            if ($candidate === null || ! self::equals($value, $candidate)) {
                return false;
            }
        }

        return true;
    }
}
