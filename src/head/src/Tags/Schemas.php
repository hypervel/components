<?php

declare(strict_types=1);

namespace Hypervel\Head\Tags;

use Hypervel\Head\Rendering\ResolvedHead;
use Hypervel\Head\Rendering\TagRenderer;
use Hypervel\Head\Schema\SchemaObject;

use function array_any;
use function array_filter;
use function array_is_list;
use function array_map;
use function array_push;
use function array_replace;
use function array_values;
use function array_walk_recursive;
use function count;
use function hash;
use function is_array;
use function is_string;
use function json_encode;
use function spl_object_id;

/**
 * @phpstan-consistent-constructor
 *
 * @phpstan-type SchemaData array<string, mixed>
 */
class Schemas extends GroupedTagBuilder
{
    /**
     * Create the schema collection.
     *
     * @param array<array-key, SchemaData|SchemaObject> $schemas
     */
    public function __construct(protected array $schemas = [])
    {
    }

    /**
     * Get the builder key.
     */
    public static function key(): string
    {
        return 'schemas';
    }

    /**
     * Get the supported route attribute names.
     *
     * @return array<int, string>
     */
    public static function routeAttributeKeys(): array
    {
        return ['schema'];
    }

    /**
     * Build schemas from a route attribute.
     */
    public static function fromRouteAttribute(string $key, mixed $value): ?self
    {
        if ($key !== 'schema' || (! $value instanceof SchemaObject && ! is_array($value))) {
            return null;
        }

        $builder = new self;

        if ($value instanceof SchemaObject || ! array_is_list($value)) {
            return $builder->schema($value instanceof SchemaObject ? $value : self::named($value));
        }

        foreach ($value as $schema) {
            if ($schema instanceof SchemaObject || is_array($schema)) {
                $builder->schema($schema instanceof SchemaObject ? $schema : self::named($schema));
            }
        }

        return $builder;
    }

    /**
     * Add a schema, deduplicating objects by identity and arrays by content.
     *
     * @param SchemaData|SchemaObject $schema
     */
    public function schema(SchemaObject|array $schema): static
    {
        $this->schemas[$schema instanceof SchemaObject ? 'object:' . spl_object_id($schema) : hash('xxh128', json_encode($schema, JSON_THROW_ON_ERROR))] = $schema;

        return $this;
    }

    /**
     * Overlay these schemas onto the lower layer.
     */
    public function overlayOn(?TagBuilder $base): static
    {
        if (! $base instanceof self) {
            return $this;
        }

        return new static(array_replace($base->schemas, $this->schemas));
    }

    /**
     * Determine whether no schemas are defined.
     */
    public function isEmpty(): bool
    {
        return $this->schemas === [];
    }

    /**
     * Validate and resolve all schemas for the head array.
     *
     * @return array<int, SchemaData>
     */
    public function toHeadArray(ResolvedHead $head): array
    {
        $schemas = array_map(function (SchemaObject|array $schema) use ($head): array {
            $schemaData = $schema instanceof SchemaObject ? $schema->toJsonLd() : $schema;

            $head->validateSchema($schemaData);

            return $schemaData;
        }, $this->headArray());

        if (count($schemas) < 2) {
            return $schemas;
        }

        $nodes = $this->nodes($schemas);

        return $this->hasIdentifiedNode($nodes) ? [$this->graph($nodes)] : $schemas;
    }

    /**
     * Render the schemas as JSON-LD.
     *
     * @return array<int, string>
     */
    public function toTags(ResolvedHead $head, TagRenderer $tags): array
    {
        return array_map(
            fn (array $schema): string => $tags->jsonLd($schema),
            $this->toHeadArray($head),
        );
    }

    /**
     * List the nodes of every schema, unpacking @graph documents.
     *
     * @param array<int, SchemaData> $schemas
     * @return array<int, SchemaData>
     */
    protected function nodes(array $schemas): array
    {
        $nodes = [];

        foreach ($schemas as $schema) {
            // Production only logs invalid schemas, so a malformed @graph can still reach this point.
            array_push($nodes, ...is_array($schema['@graph'] ?? null)
                ? array_values(array_filter($schema['@graph'], is_array(...)))
                : [$schema]);
        }

        return $nodes;
    }

    /**
     * Determine whether any node has an identifier.
     *
     * @param array<int, SchemaData> $nodes
     */
    protected function hasIdentifiedNode(array $nodes): bool
    {
        return array_any($nodes, static fn (array $node): bool => isset($node['@id']));
    }

    /**
     * Combine the nodes into one @graph, merging those that share an @id.
     *
     * @param array<int, SchemaData> $nodes
     * @return SchemaData
     */
    protected function graph(array $nodes): array
    {
        $graph = [];

        foreach ($nodes as $node) {
            if (($node['@context'] ?? null) === 'https://schema.org') {
                unset($node['@context']);
            }

            if (is_string($node['@id'] ?? null)) {
                $key = 'id:' . $node['@id'];
                $graph[$key] = array_replace($graph[$key] ?? [], $node);
            } else {
                $graph[] = $node;
            }
        }

        return ['@context' => 'https://schema.org', '@graph' => array_values($graph)];
    }

    /**
     * Get the ordered schema definitions.
     *
     * @return array<int, SchemaData|SchemaObject>
     */
    protected function headArray(): array
    {
        return array_values($this->schemas);
    }

    /**
     * Copy mutable schema objects for independent coroutine state.
     */
    public function __clone(): void
    {
        $schemas = [];

        foreach ($this->schemas as $key => $schema) {
            if ($schema instanceof SchemaObject) {
                $schema = clone $schema;
                // Original identities can be reused after their objects are released.
                $key = 'object:' . spl_object_id($schema);
            } else {
                array_walk_recursive($schema, static function (mixed &$value): void {
                    if ($value instanceof SchemaObject) {
                        $value = clone $value;
                    }
                });
            }

            $schemas[$key] = $schema;
        }

        $this->schemas = $schemas;
    }
}
