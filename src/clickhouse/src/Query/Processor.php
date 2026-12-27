<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Generator;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Processors\Processor as BaseProcessor;
use RuntimeException;
use stdClass;

use function array_column;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_push;
use function count;
use function explode;
use function filter_var;
use function implode;
use function in_array;
use function is_array;
use function ksort;
use function sort;
use function str_contains;
use function str_starts_with;
use function strtolower;

class Processor extends BaseProcessor
{
    /**
     * Reuse the binary-safe decoder for native definition metadata.
     */
    public function __construct(protected readonly BinaryJsonDecoder $json)
    {
    }

    /**
     * Keep framework sizes nullable instead of overflowing their native integer type.
     */
    public function processTables(array $results): array
    {
        return parent::processTables(array_map(static function ($result): array {
            $result = (array) $result;

            if (isset($result['size'])) {
                $size = filter_var($result['size'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $result['size'] = $size === false ? null : $size;
            }

            return $result;
        }, $results));
    }

    /**
     * Map native column declarations to the framework's schema inspection shape.
     */
    public function processColumns(array $results, string $sql = ''): array
    {
        return array_map(static function ($result): array {
            $result = (object) $result;
            $type = Type::parse($result->type);
            $nullable = false;

            while (in_array($type->name, ['Nullable', 'LowCardinality'], true)) {
                $nullable = $nullable || $type->name === 'Nullable';
                /** @var Type $type */
                $type = $type->arguments[0];
            }

            $generation = match ($result->default_kind) {
                'MATERIALIZED' => 'stored',
                'ALIAS' => 'virtual',
                'EPHEMERAL' => 'ephemeral',
                default => null,
            };

            return [
                'name' => $result->name,
                'type' => $result->type,
                'type_name' => strtolower($type->name),
                'collation' => null,
                'nullable' => $nullable,
                'default' => $result->default_kind === 'DEFAULT' ? $result->default_expression : null,
                // A ClickHouse default is an expression in its own syntax, which is not read for a literal.
                'default_literal' => null,
                'auto_increment' => false,
                'comment' => $result->comment,
                'generation' => $generation === null ? null : ['type' => $generation, 'expression' => $result->default_expression],
            ];
        }, $results);
    }

    /**
     * Report primary and skipping indexes without claiming relational uniqueness.
     */
    public function processIndexes(array $results): array
    {
        return array_map(static function ($result): array {
            /** @var object{key_columns: list<null|string>}&stdClass $result */
            $result = (object) $result;

            return [
                'name' => $result->name,
                'columns' => in_array(null, $result->key_columns, true) ? [] : $result->key_columns,
                'key_columns' => $result->key_columns,
                'type' => $result->type,
                'unique' => false,
                'primary' => (bool) $result->primary,
                'partial' => false,
            ];
        }, $results);
    }

    /**
     * Decode persisted setting values while preserving the server's float tags.
     *
     * @return array<string, bool|float|int|string>
     */
    public function processTableSettings(?string $settings): array
    {
        $values = [];

        foreach ($settings === null ? [] : $this->json->decode($settings) as $setting) {
            $value = $setting->value->value;
            $values[$setting->name] = $setting->value->field_type === 'Float64' ? match ($value) {
                'nan' => NAN,
                '+Inf' => INF,
                '-Inf' => -INF,
                default => (float) $value,
            } : $value;
        }

        return $values;
    }

    /**
     * Decode native definitions without changing snapshot order or ownership.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    public function processSchemaObjects(array $results, bool $preserveNumbers = false): array
    {
        foreach ($results as $index => $row) {
            $results[$index]['definition'] = $this->json->decode($row['definition'], $preserveNumbers);
        }

        return $results;
    }

    /**
     * Order native definitions and prepared local source queries without owning storage twice.
     *
     * @param list<array<string, mixed>> $results
     * @param list<string> $localClusters
     * @param array<array-key, list<stdClass>> $nestedNodes
     * @return list<array<string, mixed>>
     */
    public function orderSchemaObjects(array $results, array $localClusters, array $nestedNodes = []): array
    {
        $objects = [];
        $owners = [];
        $localClusters = array_fill_keys($localClusters, true);

        foreach ($results as $row) {
            $objects[':' . $row['name']] = $row;

            if ($row['engine'] === 'MaterializedView') {
                foreach ($row['definition']->targets->targets ?? [] as $target) {
                    if (isset($target->inner_engine) && $row['target_database'] === $row['database']) {
                        $owners[':' . $row['target_table']] = ':' . $row['name'];
                    }
                }
            }
        }

        foreach ($owners as $inner => $owner) {
            unset($objects[$inner]);
        }

        ksort($objects, SORT_STRING);
        $dependencies = array_fill_keys(array_keys($objects), []);

        foreach ($objects as $key => $row) {
            $references = [...$this->schemaReferences($row['definition'], $row['database'], $localClusters)];

            foreach ($nestedNodes[$row['name']] ?? [] as $node) {
                // Source SQL runs in its own authenticated session, not the dictionary's database.
                array_push($references, ...$this->schemaReferences($node, '', $localClusters));
            }

            foreach ($row['loading_dependencies_table'] as $index => $table) {
                $references[] = [$row['loading_dependencies_database'][$index], $table];
            }

            foreach ($references as [$database, $table]) {
                $dependency = $owners[':' . $table] ?? ':' . $table;

                if ($database === $row['database'] && $dependency !== $key && isset($objects[$dependency])) {
                    $dependencies[$key][$dependency] = true;
                }
            }

            // These are reverse subscription edges, unlike the loading-dependency arrays.
            foreach ($row['dependencies_table'] as $index => $table) {
                $dependent = $owners[':' . $table] ?? ':' . $table;

                if ($row['dependencies_database'][$index] === $row['database']
                    && $dependent !== $key && isset($objects[$dependent])
                ) {
                    $dependencies[$dependent][$key] = true;
                }
            }
        }

        $ordered = [];
        $visited = [];
        $visiting = [];

        foreach (array_keys($objects) as $key) {
            $this->orderSchemaObject($key, $objects, $dependencies, $visited, $visiting, $ordered);
        }

        return $ordered;
    }

    /**
     * Visit each dependency once, failing before callers execute or save any DDL.
     *
     * @param array<string, array<string, mixed>> $objects
     * @param array<string, array<string, true>> $dependencies
     * @param array<string, true> $visited
     * @param array<string, true> $visiting
     * @param list<array<string, mixed>> $ordered
     */
    protected function orderSchemaObject(
        string $key,
        array $objects,
        array $dependencies,
        array &$visited,
        array &$visiting,
        array &$ordered,
    ): void {
        if (isset($visited[$key])) {
            return;
        }

        if (isset($visiting[$key])) {
            $object = $objects[$key];

            throw new RuntimeException("Cyclic schema dependencies include [{$object['database']}.{$object['name']}].");
        }

        $visiting[$key] = true;
        $required = array_keys($dependencies[$key]);
        sort($required, SORT_STRING);

        foreach ($required as $dependency) {
            $this->orderSchemaObject($dependency, $objects, $dependencies, $visited, $visiting, $ordered);
        }

        unset($visiting[$key]);
        $visited[$key] = true;
        $ordered[] = $objects[$key];
    }

    /**
     * Collect static references from server-parsed SQL, not application expressions.
     *
     * @param array<string, true> $localClusters
     * @return Generator<int, array{string, string}>
     */
    protected function schemaReferences(mixed $node, string $database, array $localClusters, bool $tablesOnly = false): Generator
    {
        if (! is_array($node) && ! $node instanceof stdClass) {
            return;
        }

        if ($node instanceof stdClass) {
            if ($this->isRemoteSchemaFunction($node, $localClusters)) {
                return;
            }

            if (($node->type ?? null) === 'TableIdentifier' && count($node->name_parts ?? []) === 2) {
                yield $node->name_parts;
            } elseif (! $tablesOnly && ($node->type ?? null) === 'CreateQuery') {
                foreach ($node->targets->targets ?? [] as $target) {
                    if (isset($target->table_name)) {
                        yield [($target->table_database ?? '') ?: $database, $target->table_name];
                    }
                }
            } elseif (! $tablesOnly && ($node->type ?? null) === 'Function') {
                $reference = $this->schemaFunctionReference($node, $database, $localClusters);

                if ($reference !== null) {
                    yield $reference;
                }
            }
        }

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($node as $child) {
            yield from $this->schemaReferences($child, $database, $localClusters, $tablesOnly);
        }
    }

    /**
     * Classify a dictionary source without confusing attribute dependencies with locality.
     *
     * @param array<string, mixed> $object
     * @param array<string, true> $localClusters
     * @return 'local'|'remote'|'unknown'
     */
    public function getDictionarySourceLocality(array $object, ?stdClass $query, array $localClusters): string
    {
        $source = $object['definition']->dictionary->source;

        if ($source->name !== 'clickhouse') {
            return 'remote';
        }

        $fields = [];

        foreach ($source->elements->children ?? [] as $field) {
            $fields[$field->first] = $field->second;
        }

        // Loading metadata does not expand named collections, unlike the actual source.
        if (isset($fields['name'])) {
            return 'unknown';
        }

        $defaultEndpoint = ! isset($fields['host']) && ! isset($fields['port']);
        $table = $this->schemaStringArgument($fields['table'] ?? null);
        $candidates = $table !== null && $table !== ''
            ? [[($this->schemaStringArgument($fields['db'] ?? null) ?? '') ?: $object['database'], $table]]
            : $this->schemaReferences($query, $object['database'], $localClusters, tablesOnly: true);
        $edges = [];

        foreach ($object['loading_dependencies_table'] as $index => $dependency) {
            $edges[$object['loading_dependencies_database'][$index]][$dependency] = true;
        }

        foreach ($candidates as [$database, $name]) {
            // The server removes self-references, so their absence proves nothing.
            if ($database === $object['database'] && $name === $object['name']) {
                continue;
            }

            if (! isset($edges[$database][$name])) {
                return $defaultEndpoint ? 'unknown' : 'remote';
            }
        }

        // Attribute expressions can add an edge even when the source is remote.
        return $defaultEndpoint ? 'local' : 'unknown';
    }

    /**
     * Retarget one batch of native definitions without parsing SQL or mutating the snapshot.
     *
     * Dictionary source SQL is parsed separately by SchemaState and passed through here
     * with its nested-string markers; source configuration is never walked implicitly.
     *
     * @param array<array-key, stdClass> $definitions
     * @param list<array<string, mixed>> $objects
     * @param list<string> $localClusters
     * @param array<array-key, true> $changes
     * @return array<array-key, stdClass>
     */
    public function processSchemaDefinitions(
        array $definitions,
        array $objects,
        string $database,
        array $localClusters,
        string $identifierMarker,
        string $stringMarker,
        array &$changes = [],
    ): array {
        $tables = array_fill_keys(array_column($objects, 'name'), true);
        $owners = [];
        $shadowed = false;

        foreach ($objects as $object) {
            $shadowed = $shadowed || $this->schemaHasNamedColumn($object['definition'], $database);

            if ($object['engine'] === 'MaterializedView' && $object['target_database'] === $database) {
                foreach ($object['definition']->targets->targets ?? [] as $target) {
                    if (isset($target->inner_engine)) {
                        $owners[$object['target_table']] = $object['name'];
                    }
                }
            }
        }

        $context = [
            'database' => $database,
            'tables' => $tables,
            'owners' => $owners,
            'clusters' => array_fill_keys($localClusters, true),
            'identifier' => $identifierMarker,
            'string' => $stringMarker,
        ];

        $changes = [];

        foreach ($definitions as $key => $definition) {
            $safeColumns = ! $shadowed && ! $this->schemaHasAmbiguousSources($definition, $database, $tables);
            $changed = false;
            $definitions[$key] = $this->retargetSchemaNode($definition, $context, $safeColumns, $changed);

            if ($changed) {
                $changes[$key] = true;
            }
        }

        return $definitions;
    }

    /**
     * Conservatively exclude nested fields whose root has the database's name.
     */
    protected function schemaHasNamedColumn(mixed $node, string $database): bool
    {
        if (! is_array($node) && ! $node instanceof stdClass) {
            return false;
        }

        if (in_array($node->type ?? null, ['ColumnDeclaration', 'DictionaryAttributeDeclaration'], true)
            && ($node->name ?? null) === $database
        ) {
            return true;
        }

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($node as $child) {
            if ($this->schemaHasNamedColumn($child, $database)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check statement-wide shadowing and unknown row shapes without resolving SQL scopes.
     *
     * @param array<string, true> $tables
     */
    protected function schemaHasAmbiguousSources(mixed $node, string $database, array $tables): bool
    {
        if (! is_array($node) && ! $node instanceof stdClass) {
            return false;
        }

        if ($node instanceof stdClass) {
            if (($node->alias ?? null) === $database
                || (($node->type ?? null) === 'WithElement' && ($node->name ?? null) === $database)
            ) {
                return true;
            }

            if (($node->type ?? null) === 'TableExpression' && (isset($node->subquery) || isset($node->table_function))) {
                return true;
            }

            if (($node->type ?? null) === 'TableIdentifier') {
                $parts = $node->name_parts ?? [$node->name];

                if (count($parts) !== 2 || $parts[0] !== $database || ! isset($tables[$parts[1]])) {
                    return true;
                }
            }

            if (($node->type ?? null) === 'Function' && $node->name === 'lambda') {
                foreach ($node->arguments->children[0]->arguments->children ?? [] as $parameter) {
                    if (($parameter->name ?? null) === $database) {
                        return true;
                    }
                }
            }
        }

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($node as $child) {
            if ($this->schemaHasAmbiguousSources($child, $database, $tables)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copy native nodes and replace only their structural reference positions.
     *
     * @param array{database: string, tables: array<string, true>, owners: array<string, string>, clusters: array<string, true>, identifier: string, string: string} $context
     */
    protected function retargetSchemaNode(mixed $node, array $context, bool $safeColumns, bool &$changed): mixed
    {
        if (! is_array($node) && ! $node instanceof stdClass) {
            return $node;
        }

        if ($node instanceof stdClass) {
            if ($this->isRemoteSchemaFunction($node, $context['clusters'])) {
                return $node;
            }

            $node = clone $node;
        }

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($node as $key => $child) {
            if (($node->type ?? null) === 'Dictionary' && $key === 'source') {
                continue;
            }

            $child = $this->retargetSchemaNode($child, $context, $safeColumns, $changed);

            if (is_array($node)) {
                $node[$key] = $child;
            } else {
                $node->{$key} = $child;
            }
        }

        if (! $node instanceof stdClass) {
            return $node;
        }

        $database = $context['database'];
        $type = $node->type ?? null;

        if ($type === 'CreateQuery') {
            if (($node->database ?? '') === '' || $node->database === $database) {
                $node->database = $context['identifier'];
                $node->database_ast = (object) ['type' => 'Identifier', 'name' => $context['identifier']];
                $changed = true;
            }

            /** @var stdClass $target */
            foreach ($node->targets->targets ?? [] as $target) {
                if (isset($target->table_name) && (($target->table_database ?? '') === '' || $target->table_database === $database)) {
                    $this->ensurePublicSchemaReference($target->table_name, $context['owners']);
                    $target->table_database = $context['identifier'];
                    $changed = true;
                }
            }

            if (($node->as_database ?? null) === $database) {
                $this->ensurePublicSchemaReference($node->as_table, $context['owners']);
                $node->as_database = $context['identifier'];
                $changed = true;
            }
        } elseif (in_array($type, ['Identifier', 'TableIdentifier'], true)) {
            $parts = $node->name_parts ?? [];

            if (count($parts) >= 2 && $parts[0] === $database && ($type === 'TableIdentifier' || count($parts) >= 3)) {
                if ($type === 'Identifier' && (! $safeColumns || ! isset($context['tables'][$parts[1]]))) {
                    throw new RuntimeException("Cannot retarget ambiguous column [{$node->name}]. Use table.column or an explicit table alias.");
                }

                $this->ensurePublicSchemaReference($parts[1], $context['owners']);
                $parts[0] = $context['identifier'];
                $node->name_parts = $parts;
                $node->name = implode('.', $parts);
                $changed = true;
            }
        } elseif ($type === 'Function') {
            $this->retargetSchemaFunction($node, $context, $changed);
        }

        return $node;
    }

    /**
     * Keep table-name Strings distinct from identifiers and separate database arguments.
     *
     * @param array{database: string, tables: array<string, true>, owners: array<string, string>, clusters: array<string, true>, identifier: string, string: string} $context
     */
    protected function retargetSchemaFunction(stdClass $node, array $context, bool &$changed): void
    {
        $arguments = $node->arguments->children ?? [];
        $reference = $this->schemaFunctionReference($node, $context['database'], $context['clusters']);
        $engine = ($node->kind ?? null) === 'TABLE_ENGINE';

        if ($reference !== null && $reference[0] === $context['database']) {
            $this->ensurePublicSchemaReference($reference[1], $context['owners']);
            $offset = $this->isSchemaInFunction($node->name) || in_array($node->name, ['cluster', 'clusterAllReplicas', 'Distributed'], true) ? 1 : 0;
            $separate = $engine && in_array($node->name, ['Buffer', 'Distributed'], true)
                || ($engine && $node->name === 'Alias' && count($arguments) > 1)
                || (in_array($node->name, ['cluster', 'clusterAllReplicas'], true)
                    && ($this->schemaTableArgument($arguments[1] ?? null, '')[0] ?? '') === '');
            $argument = $arguments[$offset];

            if ($separate) {
                $this->replaceSchemaDatabaseArgument($argument, $context);
                $changed = true;
            } elseif (($argument->type ?? null) === 'Literal') {
                if (str_contains($argument->value->value, '.')) {
                    $argument->value->value = $context['string'] . '.' . $reference[1];
                    $changed = true;
                }
            } elseif (count($argument->name_parts ?? []) === 2) {
                $argument->name_parts[0] = $context['identifier'];
                $argument->name = implode('.', $argument->name_parts);
                $changed = true;
            }
        }

        if (($engine && $node->name === 'Merge') || ($node->name === 'merge' && count($arguments) >= 2)) {
            if ($this->schemaStringArgument($arguments[0] ?? null) === $context['database']) {
                $this->replaceSchemaDatabaseArgument($arguments[0], $context);
                $changed = true;
            }
        }
    }

    /**
     * Replace a database-only argument with the marker for its quoting context.
     *
     * @param array{identifier: string, string: string, ...} $context
     */
    protected function replaceSchemaDatabaseArgument(stdClass $argument, array $context): void
    {
        if ($argument->type === 'Literal') {
            $argument->value->value = $context['string'];
        } else {
            $argument->name = $context['identifier'];
            unset($argument->name_parts);
        }
    }

    /**
     * Owned storage receives a new identity when its materialized view is restored.
     *
     * @param array<string, string> $owners
     */
    protected function ensurePublicSchemaReference(string $table, array $owners): void
    {
        if (isset($owners[$table])) {
            throw new RuntimeException("Cannot dump a direct reference to owned storage [{$table}]. Reference materialized view [{$owners[$table]}] instead.");
        }
    }

    /**
     * Do not mistake a remote server's same-named tables for local objects.
     *
     * @param array<string, true> $localClusters
     */
    protected function isRemoteSchemaFunction(stdClass $node, array $localClusters): bool
    {
        if (($node->type ?? null) !== 'Function') {
            return false;
        }

        return in_array($node->name, ['remote', 'remoteSecure'], true)
            || (in_array($node->name, ['cluster', 'clusterAllReplicas'], true)
                && ! isset($localClusters[$this->schemaStringArgument($node->arguments->children[0] ?? null) ?? '']));
    }

    /**
     * Recognize the server's reference-bearing argument positions without evaluating SQL.
     *
     * @param array<string, true> $localClusters
     * @return null|array{string, string}
     */
    protected function schemaFunctionReference(stdClass $node, string $database, array $localClusters): ?array
    {
        $arguments = $node->arguments->children ?? [];
        $name = $node->name;

        if (($node->kind ?? null) === 'TABLE_ENGINE') {
            return match ($name) {
                'Dictionary' => $this->schemaTableArgument($arguments[0] ?? null, $database),
                'Buffer' => $this->schemaTableArguments($arguments, 0),
                'Alias' => count($arguments) === 1
                    ? $this->schemaTableArgument($arguments[0], $database)
                    : $this->schemaTableArguments($arguments, 0),
                'Distributed' => isset($localClusters[$this->schemaStringArgument($arguments[0] ?? null) ?? ''])
                    ? $this->schemaTableArguments($arguments, 1)
                    : null,
                default => null,
            };
        }

        if ($this->isSchemaLookupFunction($name)) {
            return $this->schemaTableArgument($arguments[0] ?? null, $database);
        }

        if ($this->isSchemaInFunction($name)) {
            $argument = $arguments[1] ?? null;

            return ($argument->type ?? null) === 'Identifier' && count($argument->name_parts ?? []) === 2
                ? $argument->name_parts
                : null;
        }

        if (in_array($name, ['cluster', 'clusterAllReplicas'], true)) {
            $table = $this->schemaTableArgument($arguments[1] ?? null, '');

            return $table !== null && $table[0] !== '' ? $table : $this->schemaTableArguments($arguments, 1);
        }

        return null;
    }

    /**
     * Identify functions whose first argument names a dictionary or Join table.
     */
    protected function isSchemaLookupFunction(string $name): bool
    {
        return str_starts_with($name, 'dictGet') || str_starts_with($name, 'joinGet')
            || str_starts_with($name, 'naiveBayesClassifier')
            || in_array($name, ['dictHas', 'dictIsIn', 'dictionary'], true);
    }

    /**
     * Include the nullable and distributed variants of native IN predicates.
     */
    protected function isSchemaInFunction(string $name): bool
    {
        return in_array($name, ['in', 'notIn', 'nullIn', 'notNullIn', 'globalIn', 'globalNotIn', 'globalNullIn', 'globalNotNullIn'], true);
    }

    /**
     * Distinguish identifier components from the server's single-dot String-name syntax.
     *
     * @return null|array{string, string}
     */
    protected function schemaTableArgument(mixed $argument, string $database): ?array
    {
        if (! $argument instanceof stdClass) {
            return null;
        }

        if (in_array($argument->type ?? null, ['Identifier', 'TableIdentifier'], true)) {
            $parts = $argument->name_parts ?? [$argument->name];
        } elseif (($argument->type ?? null) === 'Literal' && ($argument->value->field_type ?? null) === 'String') {
            $parts = explode('.', $argument->value->value);
        } else {
            return null;
        }

        return match (count($parts)) {
            1 => $parts[0] === '' ? null : [$database, $parts[0]],
            2 => $parts[0] === '' || $parts[1] === '' ? null : $parts,
            default => null,
        };
    }

    /**
     * Read an engine's separate database/table arguments.
     *
     * @param list<stdClass> $arguments
     * @return null|array{string, string}
     */
    protected function schemaTableArguments(array $arguments, int $offset): ?array
    {
        $database = $this->schemaStringArgument($arguments[$offset] ?? null);
        $table = $this->schemaStringArgument($arguments[$offset + 1] ?? null);

        return $database === null || $database === '' || $table === null || $table === '' ? null : [$database, $table];
    }

    /**
     * Read only literal names without evaluating developer-authored expressions.
     */
    protected function schemaStringArgument(mixed $argument): ?string
    {
        if (($argument->type ?? null) === 'Literal' && ($argument->value->field_type ?? null) === 'String') {
            return $argument->value->value;
        }

        return in_array($argument->type ?? null, ['Identifier', 'TableIdentifier'], true) ? $argument->name : null;
    }
}
