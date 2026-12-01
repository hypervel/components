<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use InvalidArgumentException;
use stdClass;

class SecondInput extends Data
{
    /**
     * Create the data object.
     *
     * @param array<array-key, mixed> $additionalProperties
     */
    public function __construct(
        public string $kind = 'Second',
        public int|Optional $second = new Optional,
        public array $additionalProperties = [],
    ) {
    }

    /**
     * Serialize provider fields independently of application transformations.
     */
    public function toWire(string $pointer = ''): stdClass
    {
        $data = [];

        $data['kind'] = $this->kind;

        if (! $this->second instanceof Optional) {
            $data['second'] = $this->second;
        }

        foreach ($this->additionalProperties as $key => $value) {
            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);

            if (isset(['kind' => true, 'second' => true][$key])) {
                throw new InvalidArgumentException('Additional property collides with a declared or excluded field at [' . $itemPointer . '].');
            }

            $data[$key] = self::serializeValue1($value, $itemPointer);
        }

        $tag = $data['kind'];

        if (! in_array($tag, ['Second'], true)) {
            throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
        }

        return (object) $data;
    }

    /**
     * Serialize an unconstrained JSON value.
     */
    private static function serializeValue1(mixed $value, string $pointer): mixed
    {
        if (! ($value === null || is_bool($value) || (is_int($value) || (is_float($value) && is_finite($value))) || is_string($value) || $value instanceof stdClass || is_array($value))) {
            throw new InvalidArgumentException('Expected JSON-compatible value at [' . $pointer . '].');
        }

        return is_array($value) && ! array_is_list($value) ? (object) $value : $value;
    }
}
