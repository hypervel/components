<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

class SecondData extends Data
{
    /**
     * Create the data object.
     *
     * @param array<array-key, mixed> $additionalProperties
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?int $second = null,
        public readonly array $additionalProperties = [],
    ) {
    }

    /**
     * Hydrate the provider response at the given wire pointer.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromWire(array $data, string $pointer): self
    {
        if (! array_key_exists('kind', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/kind].');
        }

        $tag = Wire::tag($data['kind'], $pointer . '/kind');

        if (! in_array($tag, ['Second'], true)) {
            throw new HydrationException('Unexpected discriminator tag at [' . $pointer . '/kind].');
        }

        $additional = [];

        foreach ($data as $key => $value) {
            if (isset(['kind' => true, 'second' => true][$key])) {
                continue;
            }

            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $additional[$key] = self::hydrateValue1($value, $itemPointer);
        }

        return new self(
            kind: Wire::string($data['kind'], $pointer . '/kind'),
            second: array_key_exists('second', $data) ? Wire::integer($data['second'], $pointer . '/second') : null,
            additionalProperties: $additional,
        );
    }

    /**
     * Read an unconstrained JSON value.
     */
    private static function hydrateValue1(mixed $value, string $pointer): mixed
    {
        if (! ($value === null || is_bool($value) || (is_int($value) || (is_float($value) && is_finite($value))) || is_string($value) || $value instanceof stdClass || (is_array($value) && array_is_list($value)))) {
            throw new HydrationException('Expected JSON-compatible value at [' . $pointer . '].');
        }

        return $value;
    }
}
