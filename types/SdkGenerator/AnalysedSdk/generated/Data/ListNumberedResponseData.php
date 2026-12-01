<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

class ListNumberedResponseData extends Data
{
    /**
     * Create the data object.
     *
     * @param list<string>|null $items
     * @param list<ListNumberedResponseLinkItemData>|null $links
     * @param array<array-key, mixed> $additionalProperties
     */
    public function __construct(
        public readonly ?array $items = null,
        public readonly ?array $links = null,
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
        $additional = [];

        foreach ($data as $key => $value) {
            if (isset(['items' => true, 'links' => true][$key])) {
                continue;
            }

            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $additional[$key] = self::hydrateValue3($value, $itemPointer);
        }

        return new self(
            items: array_key_exists('items', $data) ? self::hydrateValue1($data['items'], $pointer . '/items') : null,
            links: array_key_exists('links', $data) ? self::hydrateValue2($data['links'], $pointer . '/links') : null,
            additionalProperties: $additional,
        );
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return list<string>
     */
    private static function hydrateValue1(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = Wire::string($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return list<ListNumberedResponseLinkItemData>
     */
    private static function hydrateValue2(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = ListNumberedResponseLinkItemData::fromWire(get_object_vars(Wire::object($value[$index], $pointer . '/' . $index)), $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Read an unconstrained JSON value.
     */
    private static function hydrateValue3(mixed $value, string $pointer): mixed
    {
        if (! ($value === null || is_bool($value) || (is_int($value) || (is_float($value) && is_finite($value))) || is_string($value) || $value instanceof stdClass || (is_array($value) && array_is_list($value)))) {
            throw new HydrationException('Expected JSON-compatible value at [' . $pointer . '].');
        }

        return $value;
    }
}
