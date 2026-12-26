<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Closure;
use Generator;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\PresenceGroup;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;

use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_push;
use function array_reverse;
use function array_unshift;
use function count;
use function in_array;
use function ksort;

class SchemaResolver
{
    /** @var array<string, Schema> */
    private array $schemas = [];

    /** @var array<string, null|list<string>> */
    private array $outerTypes = [];

    private readonly SchemaTypeResolver $typeResolver;

    /**
     * Share local schema facts within one configured source and generation run.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaNormalizer $normalizer,
    ) {
        $this->typeResolver = new SchemaTypeResolver($references);
    }

    /**
     * Normalize local facts without expanding the schema's child graph.
     */
    public function resolve(SourceTarget $source, bool $inline = false): Schema
    {
        $key = ($inline ? 'inline:' : 'schema:') . $source->address->key();

        if (isset($this->schemas[$key])) {
            return $this->schemas[$key];
        }

        $scope = $this->references->scope($source);

        if (! $scope->isSupported()) {
            throw new InvalidOpenApiException(
                'This schema uses an unsupported dialect; configure an exact schema or pointer type mapping.',
                $scope->dialect->location,
            );
        }

        return $this->schemas[$key] = $inline
            ? $this->normalizer->normalizeInline($source)
            : $this->normalizer->normalize($source, $this->references->version($source));
    }

    /**
     * Retain mapped-root facts without interpreting an opaque dialect or nested values.
     */
    public function resolveOuter(SourceTarget $source, bool $inline = false): Schema
    {
        $key = ($inline ? 'outer-inline:' : 'outer:') . $source->address->key();

        return $this->schemas[$key] ??= $this->references->scope($source)->isSupported()
            ? $this->normalizer->normalizeOuter($source, $this->references->version($source), $inline)
            : new Schema($source);
    }

    /**
     * Follow transparent identities without loading sources beyond the consumed graph.
     *
     * @param Closure(SourceTarget): bool $isNeutral local facts and policies permit identity reuse
     * @return Generator<string, SourceTarget>
     */
    public function identities(SourceTarget $source, Closure $isNeutral, bool $singleAllOf = false): Generator
    {
        $seen = [];

        while (! isset($seen[$key = $source->address->key()])) {
            $seen[$key] = true;

            yield $key => $source;

            if (! $this->references->scope($source)->isSupported() || ! $isNeutral($source)) {
                break;
            }

            $schema = $this->resolve($source);

            if ($schema->reference !== null && $schema->composition === []) {
                $target = $this->references->find($schema->reference, ReferenceKind::Schema);

                if ($target === null) {
                    break;
                }

                $source = $target;
            } elseif ($singleAllOf && $schema->reference === null && ! isset($schema->composition['anyOf']) && ! isset($schema->composition['oneOf'])) {
                $members = [];

                foreach ($schema->composition['allOf'] ?? [] as $member) {
                    if (! $this->references->scope($member)->isSupported() || ! $isNeutral($member)) {
                        $members[] = $member;
                        continue;
                    }

                    $child = $this->resolve($member);

                    if ($child->reference !== null || $child->composition !== []) {
                        $members[] = $member;
                    }
                }

                if (count($members) !== 1) {
                    break;
                }

                $source = $members[0];
            } else {
                break;
            }
        }
    }

    /**
     * Collect each mandatory branch once, stopping at caller-owned terminals.
     *
     * @param null|Closure(SourceTarget, bool): bool $isTerminal
     * @return array<string, Schema>
     */
    public function conjunction(SourceTarget $source, bool $inline = false, ?Closure $isTerminal = null, bool $outer = false): array
    {
        $branches = [];
        $seen = [];
        /** @var list<array{SourceTarget, bool}> $pending */
        $pending = [[$source, $inline]];

        while ($pending !== []) {
            [$source, $inline] = array_pop($pending);
            $key = SchemaTypeResolver::key($source, $inline);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if ($isTerminal !== null && $isTerminal($source, $inline)) {
                continue;
            }

            $schema = $outer ? $this->resolveOuter($source, $inline) : $this->resolve($source, $inline);
            $branches[$key] = $schema;
            $children = $schema->conjunctionMembers();

            if ($schema->reference !== null) {
                array_unshift($children, $this->references->resolve($schema->reference, ReferenceKind::Schema));
            }

            foreach (array_reverse($children) as $child) {
                $pending[] = [$child, false];
            }
        }

        return $branches;
    }

    /**
     * Inspect one source-owned conjunction without storing inferred kinds in source caches.
     *
     * @param list<SourceTarget> $sources
     * @param null|Closure(SourceTarget, bool): bool $isTerminal
     * @return array{array<string, Schema>, null|list<string>, array<string, null|list<PresenceGroup>>}
     */
    public function probe(array $sources, bool $inline = false, ?Closure $isTerminal = null, bool $outer = false): array
    {
        $branches = [];
        $types = null;
        $declaredProperties = [];

        foreach ($sources as $index => $source) {
            $branches += $this->conjunction($source, $index === 0 && $inline, $isTerminal, $outer);
        }

        foreach ($branches as $branch) {
            $types = SchemaTypes::intersect($types, $branch->never ? [] : $branch->types);
            $declaredProperties += array_fill_keys(array_keys($branch->properties), true);
        }

        if ($outer && $types !== null) {
            return [$branches, $types, []];
        }

        $groups = [];

        foreach ($branches as $key => $branch) {
            $groups[$key] = [];

            foreach (['anyOf', 'oneOf'] as $kind) {
                if (count($branch->composition[$kind] ?? []) < 2) {
                    continue;
                }

                $group = $this->presenceGroup(new SchemaGroup($branch, $kind, $branch->composition[$kind]), declaredProperties: $declaredProperties);

                if ($group === null) {
                    $groups[$key] = null;

                    return [$branches, $types, $groups];
                }

                $groups[$key][] = $group;
            }
        }

        return [$branches, $types ?? $this->impliedTypes($branches), $groups];
    }

    /**
     * Infer provider container hints without validating adapter-owned child metadata.
     *
     * @param array<Schema> $branches
     * @return null|list<string>
     */
    public function impliedTypes(array $branches): ?array
    {
        $types = [];
        $nullable = false;

        foreach ($branches as $branch) {
            $source = $branch->rawSource;

            if (! $this->references->scope($source)->isSupported()) {
                return null;
            }

            $version = $this->references->version($source);
            $modern = in_array($version, [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true);

            if (! $modern && $branch->reference !== null) {
                continue;
            }

            if ($source->get('enum') !== null || $source->get('x-extensible-enum') !== null
                || ($modern && $source->get('const') !== null)) {
                return null;
            }

            $properties = $source->get('properties');
            $additional = $source->get('additionalProperties');
            $items = $source->get('items');
            $prefix = $modern ? $source->get('prefixItems') : null;

            if (($properties?->node->kind === SourceKind::Object && $properties->node->value !== [])
                || ($additional !== null && ($additional->node->kind === SourceKind::Object || Schema::booleanValue($additional) === false))
                || $source->get('discriminator') !== null) {
                $types[] = 'object';
            }

            if (($prefix?->node->kind === SourceKind::Array && $prefix->node->value !== [])
                || ($items !== null && ($items->node->kind === SourceKind::Object || Schema::booleanValue($items) === false))) {
                $types[] = 'array';
            }

            $nullable = $nullable || match ($version) {
                OpenApiVersion::Swagger20 => $source->get('x-nullable')?->node->value === true,
                OpenApiVersion::OpenApi30 => $source->get('nullable')?->node->value === true,
                default => false,
            };
        }

        return $types === [] ? null : SchemaTypes::normalize($nullable ? [...$types, 'null'] : $types);
    }

    /**
     * Reduce presence-only alternatives through the same reference and conjunction rules.
     *
     * @param null|Closure(SourceTarget): bool $hasPolicy
     * @param array<array-key, true> $declaredProperties
     */
    public function presenceGroup(SchemaGroup $group, ?Closure $hasPolicy = null, array $declaredProperties = []): ?PresenceGroup
    {
        if ($group->schema->discriminator !== null || ($hasPolicy !== null && $hasPolicy($group->schema->rawSource))) {
            return null;
        }

        $alternatives = [];
        $isUnconstrained = static fn (bool|SourceTarget $constraint): bool => (Schema::booleanValue($constraint) === true
            || ($constraint instanceof SourceTarget && $constraint->node->kind === SourceKind::Object && $constraint->node->value === []))
            && (! $constraint instanceof SourceTarget || $hasPolicy === null || ! $hasPolicy($constraint));

        foreach ($group->members as $member) {
            $blocked = false;
            $branches = $this->conjunction($member, isTerminal: function (SourceTarget $source) use ($hasPolicy, &$blocked): bool {
                return $blocked = $blocked || ! $this->references->scope($source)->isSupported()
                    || ($hasPolicy !== null && $hasPolicy($source));
            });

            if ($blocked) {
                return null;
            }

            $required = [];

            foreach ($branches as $branch) {
                if ($branch->hasValueConstraints($isUnconstrained, $declaredProperties) || $branch->readOnly || $branch->writeOnly
                    || count($branch->composition['oneOf'] ?? []) > 1 || count($branch->composition['anyOf'] ?? []) > 1) {
                    return null;
                }

                foreach ($branch->required as $index => $name) {
                    // @phpstan-ignore property.nonObject (a branch's required names come from its `required` array), method.nonObject (a branch's required names come from its `required` array)
                    $required[$name] ??= $branch->rawSource->get('required')->get($index)->node->location;
                }
            }

            ksort($required, SORT_STRING);
            $alternatives[] = $required;
        }

        return new PresenceGroup($group->schema, $group->kind, $alternatives);
    }

    /**
     * Exclude a property when any applicable declaration forbids its direction.
     *
     * @param list<SourceTarget> $sources
     */
    public function isExcluded(array $sources, SchemaDirection $direction): bool
    {
        $seen = [];

        while ($sources !== []) {
            $source = array_pop($sources);
            $key = $source->address->key();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $schema = $this->resolveOuter($source);

            if ($direction === SchemaDirection::Input ? $schema->readOnly : $schema->writeOnly) {
                return true;
            }

            if ($schema->reference !== null) {
                $sources[] = $this->references->resolve($schema->reference, ReferenceKind::Schema);
            }

            array_push($sources, ...$schema->conjunctionMembers());
        }

        return false;
    }

    /**
     * Determine known outer types without consuming an adapter's nested values.
     *
     * Null means unconstrained or unknown, while an empty list admits no value.
     *
     * @return null|list<string>
     */
    public function outerTypes(SourceTarget $source, bool $inline = false): ?array
    {
        $key = SchemaTypeResolver::key($source, $inline);

        if (! array_key_exists($key, $this->outerTypes)) {
            foreach ($this->typeResolver->resolve($source, $inline, $this->resolveOuter(...), $this->outerTypes) as $target => $types) {
                $this->outerTypes[$target] = $types;
            }
        }

        return $this->outerTypes[$key];
    }
}
