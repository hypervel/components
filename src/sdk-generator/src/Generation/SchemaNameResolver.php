<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Generator;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\OpenApi\Model\ApiModel;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SchemaRegistry;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Support\Str;
use SplQueue;

use function array_filter;
use function array_key_last;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function ksort;
use function preg_match;
use function serialize;
use function str_starts_with;
use function strtr;
use function substr;
use function usort;

class SchemaNameResolver
{
    /** @var array<string, string> */
    private array $baseNames = [];

    /** @var array<string, array<array-key, string>> */
    private array $propertyNames = [];

    /**
     * Share identifier normalization without consuming schema overrides before artifact selection.
     */
    public function __construct(private readonly NameResolver $names)
    {
    }

    /**
     * Assign semantic names to reachable schemas without expanding shared or recursive graphs.
     *
     * @return array<string, string> schema-use key to original component or normalized inline name
     */
    public function resolve(SdkModel $model): array
    {
        $roots = [];

        foreach ($model->sources as $api) {
            foreach ($api->operations as $operation) {
                foreach ($this->roots($operation) as [$use, $name]) {
                    $roots[] = [$use, $name];
                }
            }
        }

        usort($roots, static fn (array $left, array $right): int => [$left[1], $left[0]->key()] <=> [$right[1], $right[0]->key()]);
        /** @var SplQueue<array{SchemaUse, string}> $pending */
        $pending = new SplQueue;
        $queued = [];

        foreach ($roots as [$use, $name]) {
            if (! isset($queued[$key = $use->key()])) {
                $pending->enqueue([$use, $name]);
                $queued[$key] = true;
            }
        }

        unset($roots);
        $resolved = [];
        $identities = [];

        while (! $pending->isEmpty()) {
            [$use, $fallback] = $pending->dequeue();
            $key = $use->key();
            unset($queued[$key]);

            $api = $model->sources[$use->source->node->location->source];
            $node = $api->schemas[$key];
            $primary = $this->primary($node, $api->registry);
            $name = $api->registry->name($primary);

            if ($name === null) {
                $identity = serialize([
                    $primary->node->location->source,
                    $primary->address->key(),
                    array_map(static fn (SourceTarget $constraint): array => [
                        $constraint->node->location->source,
                        $constraint->address->key(),
                    ], $use->constraints),
                ]);
                $owned = $use->constraints === [] ? $this->ownedName($primary, $api) : null;
                $name = $identities[$identity] ??= $this->names->normalize($owned ?? $fallback, NameKind::Schema);
            }
            $resolved[$key] = $name;

            foreach ($node->children() as $role => $child) {
                $key = $child->key();

                if (! isset($resolved[$key]) && ! isset($queued[$key])) {
                    $parent = $node->array !== null && preg_match('/^Item(?:[1-9][0-9]*)?$/', (string) $role)
                        ? Str::singular($name)
                        : $name;
                    $pending->enqueue([$child, $parent . ' ' . $role]);
                    $queued[$key] = true;
                }
            }
        }

        ksort($resolved, SORT_STRING);

        return $resolved;
    }

    /**
     * Name inline component values independently of the operation that first reaches them.
     */
    private function ownedName(SourceTarget $source, ApiModel $api): ?string
    {
        $prefix = $api->version === OpenApiVersion::Swagger20
            ? ($source->address->file === $api->entry->address->file ? '(?:definitions|parameters)' : 'definitions')
            : 'components/(?:schemas|parameters)';

        if (! preg_match('#^/' . $prefix . '/([^/]+)(.*)$#', $source->address->pointer, $matches)) {
            return null;
        }

        $parts = [strtr($matches[1], ['~1' => '/', '~0' => '~'])];
        $tokens = $matches[2] === '' ? [] : explode('/', substr($matches[2], 1));

        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];

            if (in_array($token, ['properties', '$defs', 'definitions', 'patternProperties', 'dependentSchemas'], true) && isset($tokens[$index + 1])) {
                $parts[] = strtr($tokens[++$index], ['~1' => '/', '~0' => '~']);
            } elseif ($token === 'items') {
                $parts[array_key_last($parts)] = Str::singular($parts[array_key_last($parts)]);
                $parts[] = 'Item';
            } elseif ($token === 'additionalProperties') {
                $parts[] = 'AdditionalValue';
            } elseif (in_array($token, ['oneOf', 'anyOf', 'allOf', 'prefixItems'], true) && isset($tokens[$index + 1])) {
                if ($token === 'prefixItems') {
                    $parts[array_key_last($parts)] = Str::singular($parts[array_key_last($parts)]);
                }

                $parts[] = ($token === 'prefixItems' ? 'Item' : 'Alternative') . ((int) $tokens[++$index] + 1);
            } elseif ($token !== 'schema') {
                $parts[] = strtr($token, ['~1' => '/', '~0' => '~']);
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Locate declaration metadata at the same schema that owns its semantic name.
     */
    public function primary(SchemaNode $node, SchemaRegistry $registry): SourceTarget
    {
        $primary = $node->composition->primary ?? $node->composition->use->source;

        if ($registry->name($primary) === null) {
            foreach ($node->discriminators as $discriminator) {
                if ($discriminator->root !== null && $registry->name($discriminator->root) !== null) {
                    return $discriminator->root;
                }
            }
        }

        return $primary;
    }

    /**
     * Apply a schema naming policy once before direction or artifact-role suffixes.
     *
     * @param list<SourceTarget> $constraints
     */
    public function base(string $name, SourceTarget $source, array $constraints = []): string
    {
        $key = serialize([
            $source->node->location->source,
            $source->address->key(),
            $name,
            array_map(static fn (SourceTarget $constraint): array => [
                $constraint->node->location->source,
                $constraint->address->key(),
            ], $constraints),
        ]);

        return $this->baseNames[$key] ??= $this->names->schema($name, $source->node, $constraints);
    }

    /**
     * Name retained object properties once without changing their literal wire keys.
     *
     * @return array<array-key, string>
     */
    public function properties(SchemaNode $node, string $schema): array
    {
        $key = $node->composition->use->key();

        if (isset($this->propertyNames[$key])) {
            return $this->propertyNames[$key];
        }

        $properties = [];
        $used = [];
        $declarations = [];

        foreach ($node->composition->branches as $branch) {
            foreach ($branch->properties as $wireName => $property) {
                $declarations[$wireName] ??= $property->node;
            }
        }

        foreach ($node->object->properties ?? [] as $wireName => $_) {
            $source = $declarations[$wireName];
            $name = $this->names->property($schema, (string) $wireName, $source);

            if (isset($used[$name])) {
                throw new GenerationException("Property [{$name}] on [{$schema}] collides at [{$used[$name]}] and [{$source->location}]. Configure a property naming override.");
            }

            $used[$name] = $source->location;
            $properties[$wireName] = $name;
        }

        return $this->propertyNames[$key] = $properties;
    }

    /**
     * Seed inline names from the operation and the value's role on the wire.
     *
     * @return Generator<int, array{SchemaUse, string}>
     */
    private function roots(CompiledOperation $operation): Generator
    {
        $name = $operation->variant ?? $this->names->operation($operation->source);

        foreach ($operation->parameters as $parameter) {
            if ($parameter->schema !== null) {
                yield [$parameter->schema, $name . ' ' . $parameter->source->location . ' ' . $parameter->source->name];
            }
        }

        if ($operation->body?->schema !== null) {
            yield [$operation->body->schema, $name . ' Body'];
        }

        if (($form = $operation->body?->form) !== null) {
            foreach ($form->fields as $fieldName => $field) {
                if ($field->codec !== ValueCodec::Raw && $field->schema !== null) {
                    yield [$field->schema, $name . ' Form ' . $fieldName];
                }
            }

            if ($form->additionalFields?->codec !== ValueCodec::Raw && $form->additionalFields?->schema !== null) {
                yield [$form->additionalFields->schema, $name . ' Form AdditionalValue'];
            }
        }

        $responses = array_values(array_filter($operation->responses->branches, static fn (CompiledResponse $response): bool => $response->value->path?->schema !== null));
        $successes = count(array_filter($responses, static fn (CompiledResponse $response): bool => str_starts_with($response->status->value ?? '', '2')));

        foreach ($responses as $response) {
            $status = $response->status?->value;
            $suffix = count($responses) > 1 && ! ($successes === 1 && str_starts_with($status ?? '', '2')) ? ' ' . $status : '';

            yield [$response->value->path->schema, $name . ' Response' . $suffix];
        }

        foreach ($operation->pagination->responses ?? [] as $response) {
            if ($response->items->schema !== null) {
                yield [$response->items->schema, $name . ' Page'];
            }
        }
    }
}
