<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

class NodeData extends Data
{
    /**
     * Create the data object.
     */
    public function __construct(
        public readonly string $name,
        public readonly ?NodeData $next = null,
    ) {
    }

    /**
     * Hydrate the provider response at the given wire pointer.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromWire(array $data, string $pointer): self
    {
        if (! array_key_exists('name', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/name].');
        }

        return new self(
            name: Wire::string($data['name'], $pointer . '/name'),
            next: array_key_exists('next', $data) ? self::hydrateValue1($data['next'], $pointer . '/next') : null,
        );
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue1(mixed $value, string $pointer): ?NodeData
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return NodeData::fromWire(get_object_vars($value), $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }
}
