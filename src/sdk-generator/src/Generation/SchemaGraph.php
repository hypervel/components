<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\DiscriminatorCases;
use Hypervel\SdkGenerator\OpenApi\Model\EnumShape;
use Hypervel\SdkGenerator\OpenApi\Model\PresenceGroup;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaComposition;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;

use function array_any;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_key_first;
use function array_pop;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_string;
use function ksort;

class SchemaGraph
{
    /**
     * Compose generation-owned collaborators for one configured source.
     */
    public function __construct(
        private readonly SchemaCompositionResolver $compositions,
        private readonly SchemaResolver $schemas,
        private readonly DiscriminatorCaseResolver $cases,
        private readonly DiscriminatorResolver $discriminators,
        private readonly ExternalCompositionResolver $external,
        private readonly ObjectNormalizer $objects,
        private readonly ArrayNormalizer $arrays,
        private readonly EnumResolver $enums,
    ) {
    }

    /**
     * Build each reachable effective use once without recursively expanding references.
     *
     * @param iterable<SchemaUse> $roots
     * @return array<string, SchemaNode>
     */
    public function build(iterable $roots): array
    {
        $pending = [];

        foreach ($roots as $root) {
            $pending[$root->key()] = $root;
        }

        $roots = $pending;
        $nodes = [];

        while ($pending !== []) {
            $use = array_pop($pending);
            $node = $this->normalize($use);
            $nodes[$use->key()] = $node;

            foreach ($node->children() as $child) {
                $key = $child->key();

                if (! isset($nodes[$key])) {
                    $pending[$key] = $child;
                }
            }
        }

        [$nodes, $types] = $this->reduceUnions($nodes);
        $pending = $roots;
        $reachable = [];

        while ($pending !== []) {
            $use = array_pop($pending);
            $key = $use->key();
            $node = $nodes[$key];

            if ($node->enum?->types === []) {
                throw new InvalidOpenApiException('The enum sets and effective types accept no value.', $use->source->node->location);
            }

            // Explicit output mappings can deliberately collapse object and list values into PHP arrays.
            $mappedOutput = $use->direction === SchemaDirection::Output && (is_string($use->type)
                || array_any($node->composition->mapped, static fn (array $mapping): bool => is_string($mapping['rule']->type)
                    && in_array('array', explode('|', $mapping['rule']->type), true)));

            if (($node->alternatives !== [] || (! $mappedOutput && $node->types !== null && $node->object !== null && $node->array !== null))
                && (($types[$key] ?? null) === null || array_intersect($types[$key], ['object', 'array']) !== [])
                && ! $this->hasContainerAlternatives($node, $nodes)) {
                throw new InvalidOpenApiException('This collection union needs an unambiguous discriminator or an exact type mapping.', $use->source->node->location);
            }

            $reachable[$key] = $node;

            foreach ($node->children() as $child) {
                if (! isset($reachable[$child->key()])) {
                    $pending[$child->key()] = $child;
                }
            }
        }

        ksort($reachable, SORT_STRING);

        return $reachable;
    }

    /**
     * Admit one list or map converter and direction-safe DTOs beside disjoint scalars.
     *
     * @param array<string, SchemaNode> $nodes
     */
    private function hasContainerAlternatives(SchemaNode $node, array $nodes): bool
    {
        if ($node->types === null) {
            return false;
        }

        $objects = 0;
        $collections = 0;

        foreach ($node->leaves($nodes) as $leaf) {
            if (in_array('array', $leaf->types ?? [], true)) {
                ++$collections;
            }

            if (! in_array('object', $leaf->types ?? [], true)) {
                continue;
            }

            ++$objects;

            if ($leaf->external === null && SchemaClass::kindFor($leaf) !== ArtifactKind::Data
                && ! array_any($leaf->discriminators, static fn (DiscriminatorCases $discriminator): bool => $discriminator->cases !== [])) {
                if ($leaf->object === null) {
                    return false;
                }

                ++$collections;
            }
        }

        return $collections <= 1 && ($objects > 0 || $collections === 1)
            && ($node->composition->use->direction === SchemaDirection::Input || $objects <= 1);
    }

    /**
     * Resolve alternative kinds and finite sets before validating surviving value edges.
     *
     * @param array<string, SchemaNode> $nodes
     * @return array{array<string, SchemaNode>, array<string, null|list<string>>}
     */
    private function reduceUnions(array $nodes): array
    {
        $pending = [];
        $parents = [];
        $ready = [];
        $types = [];
        $localNulls = [];

        foreach ($nodes as $key => $node) {
            $children = [];

            foreach ($node->alternatives as $alternative) {
                $children[$alternative->key()] = true;
            }

            if ($children === []) {
                $ready[] = $key;
            } else {
                $pending[$key] = count($children);

                foreach ($children as $child => $_) {
                    $parents[$child][] = $key;
                }
            }
        }

        while ($ready !== []) {
            $key = array_pop($ready);
            $node = $nodes[$key];
            $types[$key] = $node->types;
            $enum = $node->enum;
            $membersAllowNull = true;

            if ($node->alternatives !== []) {
                $alternatives = [];
                $enums = [];
                $matchingNullArms = 0;
                $kind = $node->composition->groups[0]->kind;
                $types[$key] = [];

                foreach ($node->alternatives as $alternative) {
                    $childKey = $alternative->key();
                    $child = $nodes[$childKey];
                    $kinds = $types[$childKey];

                    if ($kinds === []) {
                        continue;
                    }

                    $alternatives[] = $alternative;
                    $types[$key] = SchemaTypes::union($types[$key], $kinds);
                    $enums[] = $child->alternatives === [] ? $child->enum : null;

                    if (isset($localNulls[$childKey])) {
                        ++$matchingNullArms;
                    }
                }

                $enum = $this->enums->union($kind, $enums, $node->enum, $matchingNullArms);

                if ($enum !== null) {
                    $alternatives = [];
                    $types[$key] = $enum->types;
                    $membersAllowNull = $matchingNullArms > 0;
                }

                $nodes[$key] = new SchemaNode($node->composition, null, null, null, $node->discriminators, $alternatives, $types[$key], $enum ?? $node->enum);
            }

            if (isset($parents[$key]) && $enum !== null && in_array('null', $enum->types, true)) {
                $use = $node->composition->use;

                // Parent unions count null only when this arm accepts it without the parent's constraints.
                if ($use->constraints === [] || $this->enums->allowsNull($this->compositions->resolve(new SchemaUse($use->source, $use->direction)), $membersAllowNull)) {
                    $localNulls[$key] = true;
                }
            }

            foreach ($parents[$key] ?? [] as $parent) {
                if (--$pending[$parent] === 0) {
                    $ready[] = $parent;
                }
            }
        }

        return [$nodes, $types];
    }

    /**
     * Resolve dispatch requirements before validating adapters or following child values.
     */
    private function normalize(SchemaUse $use): SchemaNode
    {
        $composition = $this->nullableComposition($this->compositions->resolve($use));

        if ($composition->types === []) {
            throw new InvalidOpenApiException('This schema accepts no value. Correct the source with an asserted patch.', $use->source->node->location);
        }

        $enum = $this->resolveEnum($composition);
        $types = $enum->types ?? $composition->types;
        $discriminators = $types === null || in_array('object', $types, true)
            ? $this->cases->resolve($composition, $this->discriminators)
            : [];
        $requirements = [];
        $dispatchOwners = [];
        $concrete = true;

        foreach ($discriminators as $discriminator) {
            if ($discriminator->requirement !== null) {
                $requirements[] = $discriminator->requirement;
            }

            if ($discriminator->requirement?->group === null) {
                $dispatchOwners[$discriminator->owner->address->key()] = true;
                $concrete = $discriminator->concreteTags !== [];
            }
        }

        $external = $use->type instanceof ExternalTypeMapping
            ? $use->type
            : $this->external->resolve($use->source, $composition->branches, $composition->mapped, $requirements, $composition->presenceGroups, $composition->consumedGroups);

        if ($external !== null) {
            return new SchemaNode($composition, $external, null, null, $discriminators, [], $composition->types);
        }

        if ($types === null && $discriminators !== []) {
            $types = ['object'];
        }

        foreach ($composition->branches as $branch) {
            if ($branch->structuralKeywords !== []) {
                $keyword = $branch->structuralKeywords[array_key_first($branch->structuralKeywords)];

                throw new InvalidOpenApiException('This structural keyword requires an exact schema or pointer type mapping.', $keyword->node->location);
            }
        }

        $alternatives = [];

        if (count($composition->groups) > 1) {
            throw new InvalidOpenApiException('Competing unresolved unions require an exact schema or pointer type mapping.', $use->source->node->location);
        }

        foreach ($types === [] ? [] : $composition->groups as $group) {
            if (isset($dispatchOwners[$group->schema->rawSource->address->key()])) {
                continue;
            }

            foreach ($group->members as $member) {
                if (SchemaTypes::intersect($types, $this->compositions->rootTypes($member)) === []) {
                    continue;
                }

                $alternatives[] = $this->compositions->specialize($composition, $member);
            }

            $concrete = false;
        }

        if ($types === null && $alternatives === []) {
            $types = $this->schemas->impliedTypes($composition->branches);
        }

        $forbidsValue = $use->inline
            ? fn (array $sources): bool => $this->compositions->forbidsValue($sources, inline: true)
            : $this->compositions->forbidsValue(...);
        $object = $concrete && ($types === null || in_array('object', $types, true))
            ? $this->objects->normalize(
                $composition->branches,
                fn (array $sources): bool => $this->schemas->isExcluded($sources, $use->direction),
                additionalRequired: $composition->presenceRequired(),
                forbidsValue: $forbidsValue,
            )
            : null;
        $array = $concrete && ($types === null || in_array('array', $types, true))
            ? $this->arrays->normalize($composition->branches, $forbidsValue)
            : null;

        return new SchemaNode($composition, null, $object, $array, $discriminators, $alternatives, $types, $enum);
    }

    /**
     * Retain one value shape after enum-expressed and declared null arms have the same meaning.
     */
    private function nullableComposition(SchemaComposition $composition): SchemaComposition
    {
        if (count($composition->groups) !== 1 || $composition->types === []) {
            return $composition;
        }

        $group = $composition->groups[0];
        $member = null;
        $memberTypes = null;
        $nulls = 0;

        foreach ($group->members as $candidate) {
            $types = $this->compositions->rootTypes($candidate);
            $resolved = null;

            if ($types === null || in_array('null', $types, true)) {
                $resolved = $this->compositions->resolve(new SchemaUse($candidate, $composition->use->direction));
                $types = $this->resolveEnum($resolved)->types ?? $resolved->types;
            }

            if ($types === null) {
                return $composition;
            }

            if ($types === ['null']) {
                if ($resolved->mapped !== [] || $resolved->groups !== []
                    || array_any($resolved->branches, static fn (Schema $schema): bool => $schema->structuralKeywords !== [])) {
                    return $composition;
                }

                ++$nulls;
            } elseif ($member === null) {
                $member = $candidate;
                $memberTypes = $types;
            } else {
                return $composition;
            }
        }

        if ($nulls === 0 || $member === null) {
            return $composition;
        }

        $selected = $this->compositions->resolve($this->compositions->specialize($composition, $member));

        // Unresolved alternatives still need the outer null edge during graph reduction.
        if ($selected->groups !== []) {
            return $composition;
        }

        $types = $this->resolveEnum($selected)->types ?? $selected->types ?? $memberTypes;
        $types = array_values(array_diff($types, ['null']));
        $nulls += (int) in_array('null', $memberTypes, true);

        if ($group->kind === 'anyOf' || $nulls === 1) {
            $types[] = 'null';
        }

        $branches = [];

        // Specialization can discard neutral wrappers whose local annotations still apply.
        foreach ([...$composition->branches, ...$selected->branches] as $branch) {
            $branches[$branch->rawSource->address->key()] ??= $branch;
        }

        $resolvedGroups = [];

        foreach ([...$composition->consumedGroups, ...$composition->presenceGroups, ...$selected->consumedGroups, ...$selected->presenceGroups] as $resolvedGroup) {
            $resolvedGroups[$resolvedGroup->schema->rawSource->address->key() . "\0" . $resolvedGroup->kind] = $resolvedGroup;
        }

        // Restored wrappers must not turn the folded union back into an unresolved constraint.
        $resolvedGroups[$group->schema->rawSource->address->key() . "\0" . $group->kind] ??= new SchemaGroup(
            $group->schema,
            $group->kind,
            $group->members,
            [$member],
        );

        return new SchemaComposition(
            $composition->use,
            SchemaTypes::intersect($composition->types, SchemaTypes::normalize($types)),
            array_values($branches),
            $selected->mapped,
            $selected->groups,
            array_values(array_filter($resolvedGroups, static fn (SchemaGroup|PresenceGroup $group): bool => $group instanceof SchemaGroup)),
            $selected->use->constraints === []
                ? $this->compositions->primary($composition->use, $selected->primary)
                : $composition->primary,
            array_values(array_filter($resolvedGroups, static fn (SchemaGroup|PresenceGroup $group): bool => $group instanceof PresenceGroup)),
        );
    }

    /**
     * Leave adapter-owned enum metadata to the configured converter.
     */
    private function resolveEnum(SchemaComposition $composition): ?EnumShape
    {
        $external = $composition->use->type instanceof ExternalTypeMapping
            || array_any($composition->mapped, static fn (array $mapped): bool => $mapped['rule']->type instanceof ExternalTypeMapping);

        return $external ? null : $this->enums->resolve($composition);
    }
}
