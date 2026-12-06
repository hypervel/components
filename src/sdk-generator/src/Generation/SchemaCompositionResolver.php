<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Generator;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\TypeRule;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\PresenceGroup;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaComposition;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypeResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_fill_keys;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_pop;
use function array_push;
use function array_values;
use function in_array;

class SchemaCompositionResolver
{
    private readonly SchemaTypeResolver $typeResolver;

    private readonly SchemaImplicationResolver $implications;

    /** @var array<string, null|list<string>> */
    private array $resolvedTypes = [];

    /**
     * Combine schema references and composition within one configured source.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaResolver $schemas,
        private readonly TypeSelector $policies,
        private readonly TypeResolver $types,
        private readonly SchemaAncestry $ancestry,
    ) {
        $this->typeResolver = new SchemaTypeResolver($references);
        $this->implications = new SchemaImplicationResolver($references, $schemas, $policies);
    }

    /**
     * Apply mappings before collecting structural branches or following child values.
     */
    public function resolve(SchemaUse $use): SchemaComposition
    {
        $types = null;
        $branches = [];
        $mapped = [];

        foreach ([$use->source, ...$use->constraints] as $index => $source) {
            $inline = $index === 0 && $use->inline;

            if ($use->type !== null) {
                $this->policies->select($source, $this->references);
                $types = SchemaTypes::intersect($types, $this->schemas->outerTypes($source, $inline));

                continue;
            }

            [$sourceBranches, $sourceMappings] = $this->collect($source, $inline);
            $branches += $sourceBranches;
            $mapped += $sourceMappings;
        }

        if ($use->type !== null) {
            return new SchemaComposition(
                $use,
                SchemaTypes::intersect($this->types->mappedTypes($use->type, $types, $use->source->node->location), $use->kinds),
                [],
                [],
            );
        }

        [$groups, $consumed, $presence] = $this->groups($branches, array_fill_keys(array_keys($branches + $mapped), true));

        foreach ($branches as $schema) {
            $types = SchemaTypes::intersect($types, $schema->never ? [] : $schema->types);
        }

        foreach ($mapped as $key => $mapping) {
            $source = $mapping['source'];
            $rule = $mapping['rule'];
            $types = SchemaTypes::intersect($types, $this->mappingTypes(
                $source,
                $key === SchemaTypeResolver::key($source, true),
                $rule->type,
                in_array($rule->kind, ['pointer', 'schema'], true),
            ));
        }

        foreach ($groups as $group) {
            $alternatives = [];

            foreach ($group->members as $member) {
                $alternatives = SchemaTypes::union($alternatives, $this->rootTypes($member));
            }

            $types = SchemaTypes::intersect($types, $alternatives);
        }

        $branches = array_values($branches);
        $mapped = array_values($mapped);
        return new SchemaComposition($use, SchemaTypes::intersect($types, $use->kinds), $branches, $mapped, $groups, $consumed, $this->primary($use), $presence);
    }

    /**
     * Preserve a named wrapper before reusing a reduced member's declaration.
     */
    public function primary(SchemaUse $use, ?SourceTarget $fallback = null): ?SourceTarget
    {
        if ($use->inline) {
            return null;
        }

        $primary = null;

        foreach ($this->identities($use->source, singleAllOf: true) as $target) {
            $primary = $target;

            if ($this->references->registry()->name($target) !== null) {
                return $target;
            }
        }

        return $fallback ?? $primary;
    }

    /**
     * Follow transparent identities without loading sources or consuming policies.
     *
     * @return Generator<string, SourceTarget>
     */
    public function identities(SourceTarget $source, bool $singleAllOf = false): Generator
    {
        return $this->schemas->identities(
            $source,
            fn (SourceTarget $target): bool => ! $this->policies->hasPolicy($target, $this->references)
                && ! $this->schemas->resolve($target)->hasLocalConstraints(fn (bool|SourceTarget $constraint): bool => $this->policies->isUnconstrained($constraint, $this->references)),
            $singleAllOf,
        );
    }

    /**
     * Resolve policy-aware root kinds without applying another use's constraints.
     *
     * @return null|list<string>
     */
    public function rootTypes(SourceTarget $source, bool $inline = false): ?array
    {
        $key = SchemaTypeResolver::key($source, $inline);

        if (! array_key_exists($key, $this->resolvedTypes)) {
            foreach ($this->typeResolver->resolve($source, $inline, $this->describe(...), $this->resolvedTypes) as $target => $types) {
                $this->resolvedTypes[$target] = $types;
            }
        }

        return $this->resolvedTypes[$key];
    }

    /**
     * Identify positions whose effective kinds cannot admit a value.
     *
     * @param list<SourceTarget> $sources
     */
    public function forbidsValue(array $sources, bool $inline = false): bool
    {
        $types = null;

        foreach ($sources as $index => $source) {
            $types = SchemaTypes::intersect($types, $this->rootTypes($source, $inline && $index === 0));

            if ($types === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preserve the selected source while removing already-owned or proved-neutral constraints.
     */
    public function specialize(SchemaComposition $composition, SourceTarget $member): SchemaUse
    {
        $owned = $this->ancestry->conjunction($member);
        $known = [];

        foreach ($composition->branches as $branch) {
            $known[SchemaTypeResolver::key($branch->rawSource, false)] = true;
        }

        foreach ($composition->mapped as $mapped) {
            $known[SchemaTypeResolver::key($mapped['source'], false)] = true;
        }

        foreach ($owned as $target) {
            $known[SchemaTypeResolver::key($target, false)] = true;
        }

        $constraints = [];
        $groups = [];
        $queries = [];

        foreach ([$composition->use->source, ...$composition->use->constraints] as $candidate) {
            if (isset($owned[$candidate->address->key()])) {
                continue;
            }

            $key = $candidate->address->key();
            $candidateGroups = [];
            $retained = false;

            foreach ($this->ancestry->conjunction($candidate) as $address => $target) {
                if (isset($owned[$address])) {
                    continue;
                }

                if (! $this->references->scope($target)->isSupported() || $this->policies->hasPolicy($target, $this->references)) {
                    $retained = true;

                    break;
                }

                $schema = $this->schemas->resolve($target);

                if ($schema->hasLocalConstraints(fn (bool|SourceTarget $constraint): bool => $this->policies->isUnconstrained($constraint, $this->references))) {
                    $retained = true;

                    break;
                }

                foreach (['anyOf', 'oneOf'] as $kind) {
                    if (isset($schema->composition[$kind])) {
                        $candidateGroups[] = $schema->composition[$kind];
                    }
                }
            }

            if ($retained) {
                $constraints[$key] = $candidate;

                continue;
            }

            $groups[$key] = [$candidate, $candidateGroups];

            foreach ($candidateGroups as $members) {
                array_push($queries, ...$members);
            }
        }

        $proved = $this->implications->resolve($queries, $known);

        foreach ($groups as $key => [$candidate, $candidateGroups]) {
            foreach ($candidateGroups as $members) {
                $keys = array_map(static fn (SourceTarget $target): string => SchemaTypeResolver::key($target, false), $members);

                if (array_intersect_key($proved, array_fill_keys($keys, true)) === []) {
                    $constraints[$key] = $candidate;

                    break;
                }
            }
        }

        return new SchemaUse($member, $composition->use->direction, constraints: array_values($constraints), kinds: $composition->use->kinds);
    }

    /**
     * Describe a mapped terminal or the original schema's root dependencies.
     *
     * @return null|list<string>|Schema
     */
    private function describe(SourceTarget $source, bool $inline): Schema|array|null
    {
        $rule = $this->policies->select($source, $this->references);

        return $rule === null
            ? $this->schemas->resolve($source, $inline)
            : $this->mappingTypes($source, $inline, $rule->type, in_array($rule->kind, ['pointer', 'schema'], true));
    }

    /**
     * Collect each conjunction member once without copying descendant branch lists.
     *
     * @return array{array<string, Schema>, array<string, array{source: SourceTarget, rule: TypeRule}>}
     */
    private function collect(SourceTarget $source, bool $inline): array
    {
        $mapped = [];
        $branches = $this->schemas->conjunction($source, $inline, function (SourceTarget $source, bool $inline) use (&$mapped): bool {
            $rule = $this->policies->select($source, $this->references);

            if ($rule === null) {
                return false;
            }

            $mapped[SchemaTypeResolver::key($source, $inline)] = ['source' => $source, 'rule' => $rule];

            return true;
        });

        return [$branches, $mapped];
    }

    /**
     * Separate unresolved alternatives from groups implied by the current conjunction.
     *
     * @param array<string, Schema> $branches
     * @param array<string, true> $known
     * @return array{list<SchemaGroup>, list<SchemaGroup>, list<PresenceGroup>}
     */
    private function groups(array $branches, array $known): array
    {
        $groups = [];
        $consumed = [];
        $presence = [];
        $queries = [];
        $declaredProperties = [];

        foreach ($branches as $schema) {
            $declaredProperties += array_fill_keys(array_keys($schema->properties), true);

            foreach (['anyOf', 'oneOf'] as $kind) {
                array_push($queries, ...($schema->composition[$kind] ?? []));
            }
        }

        $proved = $this->implications->resolve($queries, $known);

        foreach ($branches as $schema) {
            foreach (['anyOf', 'oneOf'] as $kind) {
                if (! isset($schema->composition[$kind])) {
                    continue;
                }

                $members = $schema->composition[$kind];
                $implied = [];

                foreach ($members as $member) {
                    if (isset($proved[SchemaTypeResolver::key($member, false)])) {
                        $implied[] = $member;
                    }
                }

                $group = new SchemaGroup($schema, $kind, $members, $implied);
                $requirements = $this->schemas->presenceGroup($group, fn (SourceTarget $source): bool => $this->policies->hasPolicy($source, $this->references), $declaredProperties);

                if ($requirements !== null) {
                    $presence[] = $requirements;
                } elseif ($implied === []) {
                    $groups[] = $group;
                } else {
                    $consumed[] = $group;
                }
            }
        }

        return [$groups, $consumed, $presence];
    }

    /**
     * Keep external kinds source-owned and native kinds policy-owned.
     *
     * @return null|list<string>
     */
    private function mappingTypes(SourceTarget $source, bool $inline, string|ExternalTypeMapping $mapping, bool $exact): ?array
    {
        if (! $exact) {
            $this->validateBroadMapping($source, $inline);
        }

        $types = $this->schemas->outerTypes($source, $inline);

        return $this->types->mappedTypes($mapping, $types, $source->node->location);
    }

    /**
     * Prevent format and extension rules from hiding unsupported root vocabulary.
     */
    private function validateBroadMapping(SourceTarget $source, bool $inline): void
    {
        $pending = [[$source, $inline]];
        $seen = [];

        while ($pending !== []) {
            [$target, $inline] = array_pop($pending);
            $key = ($inline ? 'inline:' : 'schema:') . $target->address->key();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $scope = $this->references->scope($target);

            if (! $scope->isSupported()) {
                throw new InvalidOpenApiException('An unsupported dialect requires an exact schema or pointer type mapping.', $scope->dialect->location);
            }

            $schema = $this->schemas->resolveOuter($target, $inline);

            if ($schema->structuralKeywords !== []) {
                $keyword = $schema->structuralKeywords[array_key_first($schema->structuralKeywords)];

                throw new InvalidOpenApiException('This structural keyword requires reduction or an exact schema or pointer type mapping.', $keyword->node->location);
            }

            if ($schema->reference !== null) {
                $pending[] = [$this->references->resolve($schema->reference, ReferenceKind::Schema), false];
            }

            foreach ($schema->composition as $members) {
                foreach ($members as $member) {
                    $pending[] = [$member, false];
                }
            }
        }
    }
}
