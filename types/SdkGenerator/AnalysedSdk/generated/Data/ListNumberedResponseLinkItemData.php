<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

class ListNumberedResponseLinkItemData extends Data
{
    /**
     * Create the data object.
     *
     * @param array<array-key, mixed> $additionalProperties
     */
    public function __construct(
        public readonly ?string $href = null,
        public readonly ?string $rel = null,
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
            if (isset(['href' => true, 'rel' => true][$key])) {
                continue;
            }

            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $additional[$key] = self::hydrateValue1($value, $itemPointer);
        }

        return new self(
            href: array_key_exists('href', $data) ? Wire::string($data['href'], $pointer . '/href') : null,
            rel: array_key_exists('rel', $data) ? Wire::string($data['rel'], $pointer . '/rel') : null,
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
