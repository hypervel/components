<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;

use function array_is_list;
use function explode;
use function is_int;
use function is_string;

class BodyPath
{
    /**
     * Normalize a body path without giving literal segments special meaning.
     *
     * @param list<int|string>|string $path
     * @return list<int|string>
     */
    public static function normalize(string|array $path, string $definition): array
    {
        $path = is_string($path) ? explode('.', $path) : $path;

        if (! array_is_list($path)) {
            throw new InvalidDefinitionException("Response paths in [{$definition}] must be dot notation or a list of literal segments.");
        }

        $segments = [];

        foreach ($path as $segment) {
            if (! is_int($segment) && ! is_string($segment)) {
                throw new InvalidDefinitionException("Response path segments in [{$definition}] must be integers or strings.");
            }

            $segments[] = $segment;
        }

        return $segments;
    }
}
