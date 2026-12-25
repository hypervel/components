<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\TypeRule;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\DiscriminatorRequirement;
use Hypervel\SdkGenerator\OpenApi\Model\PresenceGroup;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_diff;
use function array_diff_key;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_push;
use function array_values;
use function count;
use function implode;
use function in_array;
use function sort;

class ExternalCompositionResolver
{
    /**
     * Distinguish a mapped value's own ancestors from genuinely enclosing additions.
     */
    public function __construct(
        private readonly SchemaAncestry $ancestry,
        private readonly TypeSelector $policies,
        private readonly ReferenceResolver $references,
    ) {
    }

    /**
     * Reuse one mapped member only when its enclosing branches preserve conversion.
     *
     * @param list<Schema> $branches fully normalized, unmapped enclosing branches
     * @param list<array{source: SourceTarget, rule: TypeRule}> $mapped
     * @param list<DiscriminatorRequirement> $requirements
     * @param list<PresenceGroup> $presenceGroups
     * @param list<SchemaGroup> $consumedGroups
     */
    public function resolve(SourceTarget $root, array $branches, array $mapped, array $requirements = [], array $presenceGroups = [], array $consumedGroups = []): ?ExternalTypeMapping
    {
        $targets = [];
        $external = null;
        $member = null;

        foreach ($mapped as $candidate) {
            $source = $candidate['source'];
            $key = $source->node->location->source . "\0" . $source->address->key();
            $targets[$key] ??= $candidate;

            if ($external === null && $candidate['rule']->type instanceof ExternalTypeMapping) {
                $external = $candidate['rule']->type;
                $member = $candidate;
            }
        }

        if ($member === null) {
            return null;
        }

        $context = "External mapping {$member['rule']->describe()} at [{$member['source']->node->location}] cannot represent the composition at [{$root->node->location}] in [{$root->node->location->definition}]";
        $remedy = 'Configure an exact mapping on the enclosing schema or correct the source with an asserted patch.';

        if (count($targets) > 1) {
            $locations = array_map(static fn (array $target): string => (string) $target['source']->node->location, array_values($targets));
            sort($locations, SORT_STRING);

            throw new InvalidDefinitionException("{$context}: multiple mapped targets [" . implode('], [', $locations) . "]. {$remedy}");
        }

        $owned = $this->ancestry->conjunction($member['source']);
        $allowed = [];
        $presence = [];

        foreach ($consumedGroups as $group) {
            $source = $group->schema->rawSource;
            $key = $source->node->location->source . "\0" . $source->address->key();
            $allowed[$key]['groups'][$group->kind] = true;
        }

        foreach ($presenceGroups as $group) {
            $source = $group->schema->rawSource;
            $key = $source->node->location->source . "\0" . $source->address->key();
            $presence[$key][$group->kind] = $group;
        }

        foreach ($requirements as $requirement) {
            $key = $requirement->owner->node->location->source . "\0" . $requirement->owner->address->key();
            $allowed[$key]['properties'][$requirement->property] = true;

            if ($requirement->group !== null) {
                $allowed[$key]['groups'][$requirement->group] = true;
            }
        }

        foreach ($branches as $schema) {
            if (isset($owned[$schema->rawSource->address->key()])) {
                continue;
            }

            $key = $schema->rawSource->node->location->source . "\0" . $schema->rawSource->address->key();
            $permission = $allowed[$key] ?? null;
            $properties = $schema->properties;
            $required = $schema->required;
            $inferred = [];

            foreach ($presence[$key] ?? [] as $group) {
                $inferred += $group->required();
            }

            array_push($required, ...array_map(strval(...), array_keys($inferred)));

            if ($permission !== null) {
                $properties = array_diff_key($properties, $permission['properties'] ?? []);
                $required = array_diff($required, array_keys($permission['properties'] ?? []));
            }

            $field = match (true) {
                $schema->never => 'false schema',
                $properties !== [] => 'properties',
                $required !== [] => 'required',
                ! $this->policies->isUnconstrained($schema->additionalProperties, $this->references) => 'additionalProperties',
                ! $this->policies->isUnconstrained($schema->items, $this->references) => 'items',
                $schema->prefixItems !== [] => 'prefixItems',
                isset($schema->composition['anyOf']) && ! isset($permission['groups']['anyOf']) && ! isset($presence[$key]['anyOf']) => 'anyOf',
                isset($schema->composition['oneOf']) && ! isset($permission['groups']['oneOf']) && ! isset($presence[$key]['oneOf']) => 'oneOf',
                $schema->structuralKeywords !== [] => array_key_first($schema->structuralKeywords),
                $schema->enum !== null => 'enum',
                $schema->constant !== null && ! in_array($schema->constant->kind, [SourceKind::Object, SourceKind::Array], true) => 'const',
                $schema->extensibleEnum !== null => 'x-extensible-enum',
                $schema->format !== null => 'format',
                $schema->discriminator !== null && $permission === null => 'discriminator',
                default => null,
            };

            if ($field !== null) {
                $location = $schema->rawSource->get($field)?->node->location ?? $schema->rawSource->node->location;

                if ($field === 'properties') {
                    $location = $properties[array_key_first($properties)]->node->location;
                } elseif ($field === 'required') {
                    $location = $schema->rawSource->get('required')?->get(array_key_first($required))?->node->location
                        // @phpstan-ignore offsetAccess.notFound (the required field is chosen only when names are required)
                        ?? $inferred[$required[array_key_first($required)]] ?? $location;
                }

                throw new InvalidDefinitionException("{$context}: [{$field}] at [{$location}] adds a different conversion requirement. {$remedy}");
            }
        }

        return $external;
    }
}
