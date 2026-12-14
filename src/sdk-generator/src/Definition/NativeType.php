<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;

use function array_map;
use function array_unique;
use function count;
use function explode;
use function implode;
use function in_array;
use function sort;
use function str_starts_with;
use function substr;

class NativeType
{
    /**
     * Normalize native value types without accepting one-way class mappings.
     */
    public static function normalize(string $type, string $definition): string
    {
        $type = \trim($type);

        if (str_starts_with($type, '?')) {
            $type = substr($type, 1) . '|null';
        }

        $members = array_map(trim(...), explode('|', $type));

        foreach ($members as $member) {
            if (! in_array($member, ['int', 'float', 'string', 'bool', 'array', 'mixed', 'null'], true)) {
                throw new InvalidDefinitionException("Invalid native mapping [{$type}] in [{$definition}]; use native value types or a bidirectional ExternalType.");
            }
        }

        if (count($members) !== count(array_unique($members)) || (count($members) > 1 && in_array('mixed', $members, true))) {
            throw new InvalidDefinitionException("Redundant native union [{$type}] in [{$definition}].");
        }

        sort($members, SORT_STRING);

        return implode('|', $members);
    }
}
