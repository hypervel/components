<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use InvalidArgumentException;
use stdClass;

class SubmitEnumTagsBodyInput extends Data
{
    /**
     * Create the data object.
     */
    public function __construct(
        public IntegerFirstInput|IntegerSecondInput|Optional $integers = new Optional,
        public StringFirstInput|StringSecondInput|Optional $strings = new Optional,
    ) {
    }

    /**
     * Serialize provider fields independently of application transformations.
     */
    public function toWire(string $pointer = ''): stdClass
    {
        $data = [];

        if (! $this->integers instanceof Optional) {
            $data['integers'] = self::serializeValue1($this->integers, $pointer . '/integers');
        }

        if (! $this->strings instanceof Optional) {
            $data['strings'] = self::serializeValue4($this->strings, $pointer . '/strings');
        }

        return (object) $data;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue1(mixed $value, string $pointer): stdClass
    {
        if ((int) ($value instanceof IntegerFirstInput) + (int) ($value instanceof IntegerSecondInput) !== 1) {
            throw new InvalidArgumentException('Ambiguous or incompatible discriminator case at [' . $pointer . '].');
        }

        if ($value instanceof IntegerFirstInput) {
            $result = self::serializeValue2($value, $pointer);
            $data = get_object_vars($result);

            if (! array_key_exists('kind', $data)) {
                throw new InvalidArgumentException('Missing required value at [' . $pointer . '/kind].');
            }

            $tag = $data['kind'];

            if (! (is_string($tag) || is_int($tag) || is_bool($tag) || (is_float($tag) && is_finite($tag)))) {
                throw new InvalidArgumentException('Invalid discriminator tag at [' . $pointer . '/kind].');
            }

            $tag = is_string($tag) ? $tag : json_encode($tag, JSON_THROW_ON_ERROR);

            if (! in_array($tag, ['1', 'IntegerFirst'], true)) {
                throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
            }

            return $result;
        }

        $result = self::serializeValue3($value, $pointer);
        $data = get_object_vars($result);

        if (! array_key_exists('kind', $data)) {
            throw new InvalidArgumentException('Missing required value at [' . $pointer . '/kind].');
        }

        $tag = $data['kind'];

        if (! (is_string($tag) || is_int($tag) || is_bool($tag) || (is_float($tag) && is_finite($tag)))) {
            throw new InvalidArgumentException('Invalid discriminator tag at [' . $pointer . '/kind].');
        }

        $tag = is_string($tag) ? $tag : json_encode($tag, JSON_THROW_ON_ERROR);

        if (! in_array($tag, ['2', 'IntegerSecond'], true)) {
            throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue2(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof IntegerFirstInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue3(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof IntegerSecondInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue4(mixed $value, string $pointer): stdClass
    {
        if ((int) ($value instanceof StringFirstInput) + (int) ($value instanceof StringSecondInput) !== 1) {
            throw new InvalidArgumentException('Ambiguous or incompatible discriminator case at [' . $pointer . '].');
        }

        if ($value instanceof StringFirstInput) {
            $result = self::serializeValue5($value, $pointer);
            $data = get_object_vars($result);

            if (! array_key_exists('kind', $data)) {
                throw new InvalidArgumentException('Missing required value at [' . $pointer . '/kind].');
            }

            $tag = $data['kind'];

            if (! (is_string($tag) || is_int($tag) || is_bool($tag) || (is_float($tag) && is_finite($tag)))) {
                throw new InvalidArgumentException('Invalid discriminator tag at [' . $pointer . '/kind].');
            }

            $tag = is_string($tag) ? $tag : json_encode($tag, JSON_THROW_ON_ERROR);

            if (! in_array($tag, ['StringFirst', 'a', 'b'], true)) {
                throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
            }

            return $result;
        }

        $result = self::serializeValue6($value, $pointer);
        $data = get_object_vars($result);

        if (! array_key_exists('kind', $data)) {
            throw new InvalidArgumentException('Missing required value at [' . $pointer . '/kind].');
        }

        $tag = $data['kind'];

        if (! (is_string($tag) || is_int($tag) || is_bool($tag) || (is_float($tag) && is_finite($tag)))) {
            throw new InvalidArgumentException('Invalid discriminator tag at [' . $pointer . '/kind].');
        }

        $tag = is_string($tag) ? $tag : json_encode($tag, JSON_THROW_ON_ERROR);

        if (! in_array($tag, ['StringSecond', 'c'], true)) {
            throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue5(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof StringFirstInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue6(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof StringSecondInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }
}
