<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\Rendering\SchemaDocumentation;

use function array_any;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function count;
use function in_array;
use function ksort;
use function serialize;
use function sort;
use function str_starts_with;

class SchemaComparator
{
    /** @var array<string, string> */
    private array $enumClasses = [];

    /** @var array<string, array{string, array<string, null|SchemaUse>}> */
    private array $descriptions = [];

    /** @var array<string, string> */
    private array $enumDeclarations = [];

    /** @var array<string, array{string, array<string, null|SchemaUse>}> */
    private array $dataDeclarations = [];

    /** @var array<string, bool> */
    private array $compared = [];

    /**
     * Compare emitted contracts within one generation without retaining source resolvers.
     *
     * @param array<string, string> $names
     */
    public function __construct(
        private readonly SdkModel $model,
        private readonly NameResolver $naming,
        private readonly SchemaNameResolver $schemas,
        private readonly ScalarConversionResolver $scalars,
        private readonly array $names,
    ) {
        foreach ($model->sources as $api) {
            foreach ($api->schemas as $key => $node) {
                if ($node->enum?->backingType !== null) {
                    $primary = $schemas->primary($node, $api->registry);
                    $name = $schemas->base($this->names[$key], $primary, $node->composition->use->constraints);
                    $this->enumClasses[$key] = $model->definition->package->classForPath($model->definition->sourcePath($primary->node->location->source, 'Enums/' . $name . '.php'));
                }
            }
        }
    }

    /**
     * Compare declarations separately from the surrounding value's kinds and enum policy.
     */
    public function declarationsEquivalent(SchemaUse $left, SchemaUse $right): bool
    {
        $this->describe($left);
        $this->describe($right);
        $leftEnum = $this->enumDeclarations[$left->key()] ?? null;
        $rightEnum = $this->enumDeclarations[$right->key()] ?? null;

        if ($leftEnum !== null || $rightEnum !== null) {
            return $leftEnum === $rightEnum;
        }

        $leftData = $this->dataDeclarations[$left->key()] ?? null;
        $rightData = $this->dataDeclarations[$right->key()] ?? null;

        if ($leftData === null || $rightData === null) {
            return $leftData === $rightData && $this->equivalent($left, $right);
        }

        if ($leftData[0] !== $rightData[0] || array_keys($leftData[1]) !== array_keys($rightData[1])) {
            return false;
        }

        foreach ($leftData[1] as $role => $child) {
            if (! $this->equivalent($child, $rightData[1][$role])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compare recursive value graphs without treating a repeated pair as a new subtree.
     */
    public function equivalent(?SchemaUse $left, ?SchemaUse $right): bool
    {
        $root = serialize([$left?->key(), $right?->key()]);

        if (array_key_exists($root, $this->compared)) {
            return $this->compared[$root];
        }

        $pending = [[$left, $right]];
        $seen = [];

        while ($pending !== []) {
            [$left, $right] = array_pop($pending);

            if ($left?->key() === $right?->key()) {
                continue;
            }

            $key = serialize([$left?->key(), $right?->key()]);

            if (isset($seen[$key]) || ($this->compared[$key] ?? false)) {
                continue;
            }

            if (($this->compared[$key] ?? null) === false) {
                return $this->compared[$root] = false;
            }

            [$leftSignature, $leftChildren] = $this->describe($left);
            [$rightSignature, $rightChildren] = $this->describe($right);

            if ($leftSignature !== $rightSignature || array_keys($leftChildren) !== array_keys($rightChildren)) {
                return $this->compared[$root] = false;
            }

            $seen[$key] = true;

            foreach ($leftChildren as $role => $child) {
                $pending[] = [$child, $rightChildren[$role]];
            }
        }

        foreach ($seen as $key => $_) {
            $this->compared[$key] = true;
        }

        return true;
    }

    /**
     * Describe local conversion and PHP metadata separately from recursive child identities.
     *
     * @return array{string, array<string, null|SchemaUse>}
     */
    private function describe(?SchemaUse $use): array
    {
        if ($use === null) {
            return [serialize([
                'scalars' => [serialize([ScalarConversionKind::Native->name, null, 'mixed', null, null])],
                'object' => [[], [], [], true],
                'array' => [0, true],
            ]), ['additional' => null, 'item' => null]];
        }

        $key = $use->key();

        if (isset($this->descriptions[$key])) {
            return $this->descriptions[$key];
        }

        $api = $this->model->sources[$use->source->node->location->source];
        $node = $api->schemas[$key];
        $children = [];
        $signature = [];

        foreach ($node->discriminators as $discriminator) {
            $requirement = $discriminator->requirement;
            $tags = $requirement->tags ?? $discriminator->concreteTags;
            sort($tags, SORT_STRING);
            $role = serialize([$discriminator->discriminator->property, $requirement?->group, $tags]);
            $signature['discriminators'][$role] = $use->direction === SchemaDirection::Input
                && in_array($discriminator->discriminator->property, $node->object->directionExcluded ?? [], true);

            if ($node->external === null && $requirement?->group === null) {
                foreach ($discriminator->cases as $tag => $child) {
                    $children['case:' . $role . ':' . $tag] = $child;
                }
            }
        }

        if (isset($signature['discriminators'])) {
            ksort($signature['discriminators'], SORT_STRING);
        }

        if ($node->external !== null) {
            $mapping = $node->external;

            return $this->descriptions[$key] = [serialize([
                'external', $node->types, $mapping->class,
                [$mapping->hydrator->class, $mapping->hydrator->name],
                [$mapping->serializer->class, $mapping->serializer->name, $mapping->staticSerializer],
                $signature['discriminators'] ?? [],
            ]), []];
        }

        $primary = $this->schemas->primary($node, $api->registry);

        if (SchemaClass::kindFor($node) !== null) {
            $signature['declaration'] = [
                $this->model->definition->sourcePath($primary->node->location->source, $this->schemas->base($this->names[$key], $primary, $use->constraints)),
                SchemaDocumentation::declaration($node, $primary),
            ];
        }

        if ($node->enum?->backingType !== null) {
            $cases = [];

            foreach ($node->enum->values as $value) {
                $literal = $node->enum->caseValue($value);
                $cases[LiteralValue::key($literal)] = $this->naming->resolve((string) $literal, NameKind::EnumCase, $value);
            }

            ksort($cases, SORT_STRING);
            // @phpstan-ignore offsetAccess.notFound (every schema with a class, including enums, has a declaration)
            $this->enumDeclarations[$key] = serialize([$signature['declaration'], $node->enum->backingType, $cases]);
            $signature['enum'] = [$node->enum->mode->name, $node->enum->backingType, $node->enum->types, $cases];
        } else {
            $conversions = [];

            foreach ($this->scalars->resolve($node, $api->schemas, $this->enumClasses) as $conversion) {
                $mapping = $conversion->node->external;
                $conversionKey = serialize([
                    $conversion->kind->name, $conversion->kinds, $conversion->type->native, $conversion->format,
                    $mapping === null ? null : [
                        $mapping->class, $mapping->hydrator->class, $mapping->hydrator->name,
                        $mapping->serializer->class, $mapping->serializer->name, $mapping->staticSerializer,
                    ],
                ]);
                $conversions[$conversionKey] = true;

                if ($conversion->kind === ScalarConversionKind::Enum) {
                    $children['enum:' . $conversionKey] = $conversion->node->composition->use;
                }
            }

            ksort($conversions, SORT_STRING);
            $signature['scalars'] = array_keys($conversions);
        }

        if ($node->alternatives !== []) {
            $counts = [];

            foreach ($node->leaves($api->schemas) as $alternative) {
                if ($alternative->external !== null) {
                    continue;
                }

                if ($alternative->array !== null) {
                    $children['arrayAlternative'] = $alternative->composition->use;
                }

                if (! in_array('object', $alternative->types ?? [], true)) {
                    continue;
                }

                $child = $alternative->composition->use;
                $primary = $this->schemas->primary($alternative, $api->registry);
                $base = $this->schemas->base($this->names[$child->key()], $primary, $child->constraints);
                $index = $counts[$base] ?? 0;
                $counts[$base] = $index + 1;
                $children['objectAlternative:' . $base . ':' . $index] = $child;
            }
        }

        if ($node->object !== null) {
            $object = $node->object;
            $properties = [];
            $names = $this->schemas->properties($node, $this->names[$key]);

            foreach ($object->properties as $wireName => $constraints) {
                $child = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
                $childNode = $api->schemas[$child->key()];
                $childPrimary = $this->schemas->primary($childNode, $api->registry);
                $presence = in_array((string) $wireName, $object->required, true)
                    ? 'required' : ($use->direction === SchemaDirection::Input ? 'optional' : 'nullable');
                $properties[$wireName] = [
                    $names[$wireName], $presence,
                    SchemaDocumentation::occurrence($childNode, $childPrimary, SchemaClass::kindFor($childNode) !== null),
                    array_any($childNode->composition->branches, static fn (Schema $branch): bool => $branch->format === 'password'),
                ];
                $children['property:' . $wireName] = $child;
            }

            $signature['object'] = [$properties, $object->required, $object->excluded, $object->additionalProperties !== false];

            if ($object->additionalProperties !== false) {
                $children['additional'] = SchemaUse::fromConstraints($object->additionalProperties, $use->direction, $use->inline);
            }
        }

        if ($node->array !== null) {
            $signature['array'] = [count($node->array->prefixItems), $node->array->items !== false];

            foreach ($node->array->prefixItems as $index => $constraints) {
                $children['position:' . $index] = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
            }

            if ($node->array->items !== false) {
                $children['item'] = SchemaUse::fromConstraints($node->array->items, $use->direction, $use->inline);
            }
        }

        ksort($children, SORT_STRING);

        if (SchemaClass::kindFor($node) === ArtifactKind::Data) {
            $declaration = array_intersect_key($signature, ['declaration' => true, 'object' => true, 'discriminators' => true]);
            $members = array_filter($children, static fn (string $role): bool => $role === 'additional'
                || str_starts_with($role, 'property:') || str_starts_with($role, 'case:'), ARRAY_FILTER_USE_KEY);
            $this->dataDeclarations[$key] = [serialize($declaration), $members];
        }

        return $this->descriptions[$key] = [serialize($signature), $children];
    }
}
