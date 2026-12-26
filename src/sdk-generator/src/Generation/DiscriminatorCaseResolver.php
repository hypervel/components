<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\Discriminator;
use Hypervel\SdkGenerator\OpenApi\Model\DiscriminatorCases;
use Hypervel\SdkGenerator\OpenApi\Model\DiscriminatorRequirement;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaComposition;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaRegistry;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_intersect_key;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function iterator_to_array;
use function ksort;

class DiscriminatorCaseResolver
{
    /**
     * Share ancestry when selecting concrete schema uses for wire tags.
     */
    public function __construct(
        private readonly SchemaAncestry $ancestry,
        private readonly SchemaRegistry $registry,
        private readonly TypeSelector $policies,
        private readonly SchemaCompositionResolver $compositions,
    ) {
    }

    /**
     * Resolve active dispatch and consumed requirements without entering mapped roots.
     *
     * @return list<DiscriminatorCases>
     */
    public function resolve(SchemaComposition $composition, DiscriminatorResolver $declarations): array
    {
        $owners = [];
        $groups = [];
        $active = [];

        foreach ([...$composition->groups, ...$composition->consumedGroups] as $group) {
            $groups[$group->schema->rawSource->address->key()][] = $group;
        }

        foreach ($composition->branches as $schema) {
            $source = $schema->rawSource;
            $name = $this->registry->name($source);
            $override = $name === null ? null : $this->policies->discriminator($name, $source->node->location->source);

            if ($schema->discriminator === null && $override === null) {
                continue;
            }

            $key = $source->address->key();
            $owners[$key] = $schema;

            if (! isset($groups[$key])) {
                $active[$key] = $source;
            } else {
                foreach ($groups[$key] as $group) {
                    if ($group->implied === []) {
                        $active[$key] = $source;
                    }
                }
            }
        }

        $selected = $active === [] ? null : $this->ancestry->mostSpecific(array_values($active));
        $unresolved = 0;

        foreach ($composition->groups as $group) {
            $key = $group->schema->rawSource->address->key();

            if (isset($owners[$key]) && (++$unresolved > 1 || $selected?->address->key() !== $key)) {
                throw new InvalidOpenApiException('Competing unresolved discriminator groups require an exact type mapping or source correction.', $group->schema->rawSource->node->location);
            }
        }

        $cases = [];

        foreach ($owners as $key => $schema) {
            if (! isset($groups[$key]) && $selected?->address->key() !== $key) {
                continue;
            }

            /** @var Discriminator $discriminator An owner has a discriminator or an override. */
            $discriminator = $declarations->resolve($schema, $this->registry->name($schema->rawSource));

            if (isset($groups[$key])) {
                foreach ($groups[$key] as $group) {
                    $cases[] = $this->explicit($composition, $group, $discriminator);
                }
            } else {
                $root = $this->root($composition, $schema->rawSource, $discriminator);
                $cases[] = $this->inherited($composition, $root, $schema->rawSource, $discriminator);
            }
        }

        return $cases;
    }

    /**
     * Match listed alternatives without treating narrowed schemas as aliases.
     */
    public function explicit(SchemaComposition $composition, SchemaGroup $group, Discriminator $discriminator): DiscriminatorCases
    {
        $members = $group->implied === [] ? $group->members : $group->implied;
        $identities = [];
        $mapping = [];

        foreach ($members as $index => $member) {
            $identities[$index] = iterator_to_array($this->compositions->identities($member));

            foreach ($identities[$index] as $target) {
                if (($name = $this->registry->name($target)) !== null) {
                    $mapping[$name][$index] = true;
                }
            }
        }

        foreach ($discriminator->mapping as $tag => $target) {
            unset($mapping[$tag]);
            $matches = [];

            foreach ($identities as $index => $chain) {
                if (isset($chain[$target->address->key()])) {
                    $matches[$index] = true;
                }
            }

            if ($matches === []) {
                $targetIdentities = iterator_to_array($this->compositions->identities($target));

                foreach ($identities as $index => $chain) {
                    if (array_intersect_key($chain, $targetIdentities) !== []) {
                        $matches[$index] = true;
                    }
                }
            }

            if ($matches === [] && $group->implied !== [] && count($group->implied) < count($group->members)) {
                continue;
            }

            if (count($matches) !== 1) {
                $this->invalidMapping((string) $tag, $members, $discriminator);
            }

            $mapping[$tag] = $matches;
        }

        ksort($mapping, SORT_STRING);
        $cases = [];
        $uses = [];

        foreach ($mapping as $tag => $matches) {
            if (count($matches) !== 1) {
                $this->invalidMapping((string) $tag, $members, $discriminator);
            }

            $index = array_key_first($matches);
            $cases[$tag] = $uses[$index] ??= $this->compositions->specialize($composition, $members[$index]);
        }

        foreach ($members as $index => $member) {
            if (! isset($uses[$index])) {
                throw new InvalidOpenApiException(
                    'This alternative has no discriminator value. Add a mapping to its schema URI or pointer.',
                    $member->node->location,
                );
            }
        }

        $requirement = $group->implied === [] ? null : new DiscriminatorRequirement(
            $discriminator->property,
            array_map(strval(...), array_keys($cases)),
            $group->schema->rawSource,
            $group->kind,
        );

        return new DiscriminatorCases($discriminator, $group->schema->rawSource, [], $cases, $requirement);
    }

    /**
     * Restrict inherited dispatch to the requested root and its named descendants.
     */
    public function inherited(SchemaComposition $composition, SourceTarget $root, SourceTarget $owner, Discriminator $discriminator): DiscriminatorCases
    {
        $roots = $this->ancestry->referenceChain($root);
        $owners = $this->ancestry->referenceChain($owner);
        $mapping = $this->ancestry->namedReferenceChain($root) + $this->ancestry->descendants($root);

        foreach ($discriminator->mapping as $tag => $target) {
            unset($mapping[$tag]);
            $parents = $this->ancestry->conjunction($target);

            if (array_intersect_key($parents, $owners) === []) {
                throw new InvalidOpenApiException(
                    "Discriminator mapping [{$tag}] targets [{$target->node->location}] outside its declared schema hierarchy. Configure an exact enclosing-schema type mapping or correct the source.",
                    $discriminator->rawSource->get('mapping')?->get($tag)?->node->location ?? $discriminator->rawSource->node->location,
                );
            }

            if (array_intersect_key($parents, $roots) !== []) {
                $mapping[$tag] = $target;
            }
        }

        ksort($mapping, SORT_STRING);
        $concrete = [];
        $cases = [];
        $uses = [];

        foreach ($mapping as $tag => $target) {
            $key = $target->address->key();

            if (isset($roots[$key])) {
                $concrete[] = (string) $tag;

                continue;
            }

            if (! isset($uses[$key])) {
                $uses[$key] = $this->compositions->specialize($composition, $target);
            }

            $cases[$tag] = $uses[$key];
        }

        return new DiscriminatorCases(
            $discriminator,
            $owner,
            $concrete,
            $cases,
            $concrete === [] ? null : new DiscriminatorRequirement($discriminator->property, $concrete, $owner),
            $root,
        );
    }

    /**
     * Find the most-specific named or explicitly mapped member of an inherited use.
     */
    private function root(SchemaComposition $composition, SourceTarget $owner, Discriminator $discriminator): SourceTarget
    {
        $candidates = [];
        $mapped = [];

        foreach ($discriminator->mapping as $target) {
            $mapped += $this->ancestry->referenceChain($target);
        }

        $sources = array_map(static fn (Schema $schema): SourceTarget => $schema->rawSource, $composition->branches);

        foreach ($composition->mapped as $mapping) {
            $sources[] = $mapping['source'];
        }

        foreach ($sources as $source) {
            if (($this->registry->name($source) !== null || isset($mapped[$source->address->key()]))
                && isset($this->ancestry->conjunction($source)[$owner->address->key()])) {
                $candidates[$source->address->key()] = $source;
            }
        }

        return $candidates === [] ? $owner : $this->ancestry->mostSpecific(array_values($candidates));
    }

    /**
     * Identify the declaration to correct instead of guessing between alternatives.
     *
     * @param list<SourceTarget> $members
     */
    private function invalidMapping(string $tag, array $members, Discriminator $discriminator): never
    {
        $locations = array_map(static fn (SourceTarget $member): string => (string) $member->node->location, $members);

        throw new InvalidOpenApiException(
            "Discriminator value [{$tag}] must identify exactly one listed alternative: " . implode(', ', $locations) . '. Correct the mapping or list the intended schema.',
            $discriminator->rawSource->get('mapping')?->get($tag)?->node->location ?? $discriminator->rawSource->node->location,
        );
    }
}
