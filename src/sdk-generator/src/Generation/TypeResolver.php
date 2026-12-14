<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;

use function array_intersect;
use function array_push;
use function array_values;
use function explode;
use function in_array;

class TypeResolver
{
    /**
     * Resolve mapped wire types while preserving an external adapter's source kinds.
     *
     * @param null|list<string> $sourceTypes
     * @return null|list<string>
     */
    public function mappedTypes(string|ExternalTypeMapping $type, ?array $sourceTypes, SourcePointer $location): ?array
    {
        if ($sourceTypes === []) {
            throw new InvalidOpenApiException('This schema accepts no value and cannot be replaced by a type mapping; correct the source with an asserted patch.', $location);
        }

        if ($type instanceof ExternalTypeMapping) {
            return $sourceTypes;
        }

        if ($type === 'mixed') {
            return null;
        }

        $members = explode('|', $type);
        $containers = array_values(array_intersect($sourceTypes ?? [], ['object', 'array']));
        $array = in_array('array', $members, true);

        if ($array && $containers === []) {
            throw new InvalidDefinitionException("Native mapping [{$type}] at [{$location}] requires a known object or array wire shape; use mixed for an opaque value.");
        }

        if (! $array && $containers !== []) {
            throw new InvalidDefinitionException("Native mapping [{$type}] at [{$location}] cannot represent its object or array wire shape; include array or use mixed.");
        }

        $types = [];

        foreach ($members as $member) {
            if ($member === 'array') {
                array_push($types, ...$containers);
            } else {
                $types[] = match ($member) {
                    'int' => 'integer',
                    'float' => 'number',
                    'bool' => 'boolean',
                    default => $member,
                };
            }
        }

        if (in_array('null', $sourceTypes ?? [], true)) {
            $types[] = 'null';
        }

        return SchemaTypes::normalize($types);
    }
}
