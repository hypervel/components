<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\PaginationConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidSchemaPathException;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledPagination;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\PaginationResponse;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaComposition;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;

use function array_any;
use function array_diff;
use function array_fill_keys;
use function array_intersect;
use function array_values;
use function implode;
use function in_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function str_starts_with;

class PaginationCompiler
{
    /**
     * Share source-path compilation without consuming candidate type policies.
     */
    public function __construct(
        private readonly SchemaPathCompiler $paths,
        private readonly SchemaResolver $schemas,
        private readonly SchemaCompositionResolver $compositions,
        private readonly ArrayNormalizer $arrays,
    ) {
    }

    /**
     * Bind a source-compatible protocol or return its applicability failure.
     */
    public function probe(CompiledOperation $operation, PaginationConfiguration $configuration): CompiledPagination|string
    {
        $parameters = [];

        foreach ($configuration->parameters as $role => $name) {
            foreach ($operation->parameters as $parameter) {
                if ($parameter->source->location === 'query' && $parameter->source->name === $name) {
                    $parameters[$role] = $parameter;
                    break;
                }
            }

            if (! isset($parameters[$role])) {
                return "Query parameter [{$name}] for [{$role}] is not declared.";
            }

            $use = $parameters[$role]->schema;

            if ($use !== null && array_intersect($this->sourceTypes($use) ?? [], ['array', 'object']) !== []) {
                return "Query parameter [{$name}] for [{$role}] requires a scalar value, not a container.";
            }

            foreach ($operation->fixedParameters as $fixed) {
                if ($fixed['parameter'] === $parameters[$role]) {
                    return "Query parameter [{$name}] for [{$role}] has a fixed value.";
                }
            }
        }

        foreach ($configuration->emptyStatuses as $status) {
            if (! array_any($operation->responses->branches, static fn (CompiledResponse $response): bool => $response->status?->matches($status) === true)) {
                return "Empty pagination status [{$status}] does not match a selected response.";
            }
        }

        $emptyStatuses = array_fill_keys($configuration->emptyStatuses, true);
        $responses = [];

        foreach ($operation->responses->branches as $response) {
            $status = $response->status?->value;

            if ($status === null || isset($emptyStatuses[$status]) || ($status !== 'default' && ! str_starts_with($status, '2'))) {
                continue;
            }

            try {
                $candidate = $this->response($response, $configuration);
            } catch (InvalidSchemaPathException $exception) {
                $candidate = $exception->getMessage();
            }

            if (is_string($candidate)) {
                if ($status !== 'default') {
                    return "Response [{$status}] does not support pagination: {$candidate}";
                }

                continue;
            }

            $responses[] = $candidate;
        }

        return $responses === []
            ? 'No selected success or default response provides the configured item collection.'
            : new CompiledPagination($configuration, $parameters, $responses);
    }

    /**
     * Compile item and control paths against the original decoded body.
     */
    private function response(CompiledResponse $response, PaginationConfiguration $configuration): PaginationResponse|string
    {
        $schema = $response->value->decoder === ResponseDecoder::Json ? ($response->media[0] ?? null)?->content?->schema : null;

        if ($schema === null) {
            return 'A declared JSON body is required; streams and no-content responses have no pagination item collection.';
        }

        $root = new SchemaUse($schema, SchemaDirection::Output);
        $items = $this->paths->compile($root, $configuration->items);
        // @phpstan-ignore argument.type (a path compiled from a root without a mapped type has a schema)
        $types = $this->sourceTypes($items->schema);

        if ($types !== ['array'] && $types !== ['object']) {
            return 'The items path must identify a non-nullable source list or map.';
        }

        if ($types === ['object']) {
            $use = $items->schema;
            // @phpstan-ignore property.nonObject (a path compiled from a root without a mapped type has a schema), property.nonObject (a path compiled from a root without a mapped type has a schema), property.nonObject (a path compiled from a root without a mapped type has a schema)
            [$branches, , $groups] = $this->schemas->probe([$use->source, ...$use->constraints], $use->inline);

            foreach ($branches as $key => $branch) {
                if ($branch->properties !== [] || Schema::booleanValue($branch->additionalProperties) === false
                    || $branch->discriminator !== null || $branch->structuralKeywords !== [] || $groups[$key] === null) {
                    return 'The items path must identify a pure map without fixed fields or unresolved choices.';
                }
            }
        }

        $fields = [];

        foreach ($configuration->fields as $role => $field) {
            if (isset($field['header'])) {
                $fields[$role] = $field['header'];

                continue;
            }

            $fields[$role] = $path = $this->paths->compile($root, $field['path']);

            if (in_array($role, ['links', 'hasNextLink'], true)
                // @phpstan-ignore argument.type (a path compiled from a root without a mapped type has a schema)
                && ($failure = $this->links($path->schema, $role === 'links')) !== null) {
                return $failure;
            }
        }

        return new PaginationResponse($response, $items, $fields);
    }

    /**
     * Check every link record's source shape without consuming application type policies.
     */
    private function links(SchemaUse $use, bool $targets): ?string
    {
        if ($this->sourceTypes($use) !== ['array']) {
            return 'The links path must identify a non-nullable list of objects.';
        }

        [$branches, , $groups] = $this->schemas->probe([$use->source, ...$use->constraints], $use->inline);

        foreach ($branches as $key => $branch) {
            if ($branch->structuralKeywords !== [] || $groups[$key] === null) {
                return 'The links collection requires a known list without unresolved choices.';
            }
        }

        $shape = $this->arrays->normalize(array_values($branches));
        $members = $shape->prefixItems;

        if ($shape->items !== false) {
            $members[] = $shape->items;
        }

        foreach ($members as $constraints) {
            $item = SchemaUse::fromConstraints($constraints, SchemaDirection::Output);

            if ($item === null || $this->sourceTypes($item) !== ['object']) {
                return 'Each link must declare an object.';
            }

            foreach ($targets ? ['rel', 'href'] : ['rel'] as $field) {
                $path = $this->paths->compile($item, [$field]);

                // @phpstan-ignore argument.type (a path compiled from a root without a mapped type has a schema)
                if ($this->sourceTypes($path->schema) !== ['string']) {
                    return "The link [{$field}] field must declare a non-nullable string.";
                }
            }
        }

        return null;
    }

    /**
     * Inspect source kinds without marking a candidate's type mappings as used.
     *
     * @return null|list<string>
     */
    private function sourceTypes(SchemaUse $use): ?array
    {
        [, $types] = $this->schemas->probe([$use->source, ...$use->constraints], $use->inline, outer: true);

        return $types;
    }

    /**
     * Validate effective role kinds only after a protocol has been selected.
     */
    public function validate(CompiledOperation $operation, CompiledPagination $pagination): void
    {
        foreach ($pagination->parameters as $role => $parameter) {
            $allowed = $role === 'cursor' ? ['integer', 'number', 'string', 'boolean', 'null'] : ['integer', 'number', 'null'];
            $this->resolveRole($operation, $role, $parameter->schema, $allowed);
        }

        foreach ($pagination->responses as $response) {
            $items = $this->resolveRole($operation, 'items', $response->items->schema, ['array', 'object']);

            foreach ($items->mapped as $mapping) {
                if ($mapping['rule']->type instanceof ExternalTypeMapping) {
                    throw new InvalidDefinitionException("Pagination items at [{$mapping['source']->node->location}] use external mapping {$mapping['rule']->describe()}, which produces an object instead of an item array. Map individual items instead of the whole collection.");
                }
            }

            foreach ($response->fields as $role => $field) {
                if (is_string($field) || in_array($role, ['links', 'hasNextLink'], true)) {
                    continue;
                }

                $allowed = match ($role) {
                    'nextCursor' => ['integer', 'string', 'null', 'boolean', 'number'],
                    'hasMore' => ['boolean'],
                    'nextLink', 'lastLink' => ['string', 'null'],
                    default => ['integer'],
                };

                if ($role === 'nextLink') {
                    foreach ($pagination->configuration->terminalValues as $terminal) {
                        $allowed[] = match (true) {
                            is_bool($terminal) => 'boolean',
                            is_int($terminal) => 'integer',
                            is_float($terminal) => 'number',
                            is_string($terminal) => 'string',
                            default => 'null',
                        };
                    }
                }

                $this->resolveRole($operation, $role, $field->schema, $allowed);
            }
        }
    }

    /**
     * Resolve effective role kinds without substituting a different protocol on failure.
     *
     * @param list<string> $allowed
     */
    private function resolveRole(CompiledOperation $operation, string $role, ?SchemaUse $use, array $allowed): SchemaComposition
    {
        $composition = $use === null ? null : $this->compositions->resolve($use);
        $types = $composition?->types;

        if ($composition !== null && $types === null && $composition->groups === []) {
            $types = $this->schemas->impliedTypes($composition->branches);
        }

        if ($types === null || $types === [] || array_diff($types, $allowed) !== []) {
            $identifier = $operation->source->id() . ($operation->variant === null ? '' : ':' . $operation->variant);
            $location = $use?->source->node->location ?? $operation->source->rawSource->node->location;
            $actual = $types === null ? 'unknown' : implode('|', $types);

            throw new InvalidDefinitionException("Pagination [{$role}] for [{$identifier}] at [{$location}] requires [" . implode('|', $allowed) . "], but its effective schema provides [{$actual}]. Correct its type policy or pagination mapping.");
        }

        return $composition;
    }
}
