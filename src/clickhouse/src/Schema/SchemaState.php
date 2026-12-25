<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Database\Connection as BaseConnection;
use Hypervel\Database\Schema\SchemaState as BaseSchemaState;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use stdClass;

use function array_column;
use function array_fill_keys;
use function count;
use function implode;
use function in_array;
use function is_string;
use function reset;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtr;
use function substr;

class SchemaState extends BaseSchemaState implements Transient
{
    protected const string SIGNATURE = "-- Hypervel ClickHouse database-neutral schema\n";

    protected const string IDENTIFIER = '__hypervel_schema_database_identifier__';

    protected const string STRING = '__hypervel_schema_database_string__';

    protected const string NESTED_IDENTIFIER = '__hypervel_schema_database_nested_identifier__';

    protected const string NESTED_STRING = '__hypervel_schema_database_nested_string__';

    /**
     * Write a complete portable schema only after all metadata and rendering succeed.
     */
    public function dump(BaseConnection $connection, string $path): void
    {
        if (! $connection instanceof Connection) {
            throw new InvalidArgumentException('ClickHouse schema state requires a ClickHouse connection.');
        }

        $schema = $connection->getSchemaBuilder();
        /** @var Grammar $grammar */
        $grammar = $connection->getSchemaGrammar();
        $options = QueryOptions::make()->retryOnConnectionLoss(false);

        foreach ([
            'display_secrets_in_show_and_select' => $grammar->compileSchemaSecretSetting(),
            'displaySecretsInShowAndSelect privilege' => $grammar->compileSchemaSecretPrivilege(),
        ] as $requirement => $sql) {
            $row = (array) $connection->selectResult($sql, [], false, $options)->rows()->first();

            if (! (bool) reset($row)) {
                throw new RuntimeException("Schema dumping requires [{$requirement}] to read complete definitions.");
            }
        }

        $snapshot = $schema->getSchemaObjects(displaySecrets: true);
        $clusters = $schema->getLocalClusters();
        $processor = $connection->getPostProcessor();
        $objects = $processor->processSchemaObjects($snapshot, preserveNumbers: true);

        foreach ($objects as $object) {
            $this->ensureNoMarkerCollision($object['create_table_query']);
        }

        [$definitions, $nestedNodes] = $this->prepareDictionarySources($connection, $processor, $objects, $clusters);

        foreach ($objects as $index => $object) {
            $objects[$index]['definition'] = $definitions[$object['name']];
        }

        $objects = $processor->orderSchemaObjects($objects, $clusters, $nestedNodes);
        $definitions = $processor->processSchemaDefinitions(
            array_column($objects, 'definition'),
            $objects,
            $connection->getDatabaseName(),
            $clusters,
            self::IDENTIFIER,
            self::STRING,
        );
        $statements = $this->formatDefinitions($connection, $definitions);
        $migrationTable = $this->migrationTable === null || $this->migrationTable === ''
            ? null : $connection->getTablePrefix() . $this->migrationTable;

        if ($migrationTable !== null && in_array($migrationTable, array_column($objects, 'name'), true)) {
            $queryGrammar = $connection->getQueryGrammar();
            $rows = $connection->query()->fromRaw($queryGrammar->wrapIdentifier($connection->getDatabaseName())
                . '.' . $queryGrammar->wrapIdentifier($migrationTable))
                ->useWritePdo()->retryOnConnectionLoss(false)->orderBy('batch')->orderBy('migration')->get()
                ->map(static fn ($row): array => (array) $row)->all();

            foreach ($rows as $row) {
                foreach ($row as $value) {
                    if (is_string($value)) {
                        $this->ensureNoMarkerCollision($value);
                    }
                }
            }

            if ($rows !== []) {
                // @phpstan-ignore argument.type (mapping preserves the keys of the buffered rows)
                $statements[] = $grammar->compileSchemaMigrationInsert(self::IDENTIFIER, $migrationTable, $rows);
            }
        }

        $contents = self::SIGNATURE . ($statements === [] ? '' : implode(";\n\n", $statements) . ";\n");
        $this->files->replace($path, $contents);
    }

    /**
     * Apply database markers once, then execute ordinary SQL on the selected connection.
     */
    public function load(string $path): void
    {
        $connection = $this->connection;

        if (! $connection instanceof Connection) {
            throw new InvalidArgumentException('ClickHouse schema state requires a ClickHouse connection.');
        }

        $sql = $this->files->get($path);

        if (str_starts_with($sql, self::SIGNATURE)) {
            $database = $connection->getDatabaseName();
            $identifier = $connection->getQueryGrammar()->wrapIdentifier($database);
            $string = substr($connection->escape($database, true), 1, -1);
            // Nested source queries are SQL strings containing another quoting context.
            $sql = strtr($sql, [
                self::IDENTIFIER => $identifier,
                self::STRING => $string,
                self::NESTED_IDENTIFIER => substr($connection->escape($identifier, true), 1, -1),
                self::NESTED_STRING => substr($connection->escape($string, true), 1, -1),
            ]);
        }

        $options = QueryOptions::make()->settings(['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]);

        foreach ((new SqlLexer)->statements($sql) as $statement) {
            $connection->unprepared($statement, $options);
        }
    }

    /**
     * Parse nested source SQL once before classifying or changing any source fields.
     *
     * @param list<array<string, mixed>> $objects
     * @param list<string> $clusters
     * @return array{array<array-key, stdClass>, array<array-key, list<stdClass>>}
     */
    protected function prepareDictionarySources(Connection $connection, Processor $processor, array $objects, array $clusters): array
    {
        $definitions = array_column($objects, 'definition', 'name');
        $queries = [];
        $fields = [];
        $macros = [];

        foreach ($objects as $object) {
            $source = $object['definition']->dictionary->source ?? null;

            if (($source->name ?? null) !== 'clickhouse') {
                continue;
            }

            foreach ($source->elements->children ?? [] as $pair) {
                if (! in_array($pair->first, ['query', 'where', 'invalidate_query'], true)) {
                    continue;
                }

                $sql = $pair->second->value->value;

                if ($sql === '') {
                    continue;
                }

                $position = count($queries);
                $fields[$object['name']][$pair->first] = $position;

                if ($pair->first === 'query' && str_contains($sql, '{condition}')) {
                    $name = '__hypervel_dictionary_condition';

                    while (str_contains($sql, $name)) {
                        $name .= '_';
                    }

                    $macros[$position] = '{' . $name . ':UInt8}';
                    $sql = str_replace('{condition}', $macros[$position], $sql);
                }

                $queries[] = ['position' => $position, 'sql' => ($pair->first === 'where' ? 'SELECT ' : '') . $sql];
            }
        }

        $parsed = [];

        if ($queries !== []) {
            /** @var Grammar $grammar */
            $grammar = $connection->getSchemaGrammar();
            $external = ExternalTable::fromRows('_schema_definitions', ['position' => 'UInt64', 'sql' => 'String'], $queries);
            $rows = $connection->selectResult(
                $grammar->compileParseSchemaDefinitions(),
                [],
                false,
                QueryOptions::make()->externalTable($external)->retryOnConnectionLoss(false)
            )->rows();
            $decoder = new BinaryJsonDecoder;

            foreach ($rows as $row) {
                $parsed[(int) $row->position] = $decoder->decode($row->definition, preserveNumbers: true);
            }
        }

        $localities = [];
        $selected = [];
        $localClusters = array_fill_keys($clusters, true);
        $nestedNodes = [];

        foreach ($objects as $object) {
            if (! isset($object['definition']->dictionary->source)) {
                continue;
            }

            $locality = $processor->getDictionarySourceLocality($object, $parsed[$fields[$object['name']]['query'] ?? -1] ?? null, $localClusters);
            $localities[$object['name']] = $locality;

            if ($locality !== 'remote') {
                foreach ($fields[$object['name']] ?? [] as $name => $position) {
                    $selected[$position] = $name === 'where'
                        ? $parsed[$position]->list_of_selects->children[0]->select->children[0] : $parsed[$position];

                    if ($locality === 'local') {
                        $nestedNodes[$object['name']][] = $selected[$position];
                    }
                }
            }
        }

        $changes = [];
        $rewritten = $processor->processSchemaDefinitions(
            $selected,
            $objects,
            $connection->getDatabaseName(),
            $clusters,
            self::NESTED_IDENTIFIER,
            self::NESTED_STRING,
            $changes,
        );
        $render = [];

        foreach ($localities as $name => $locality) {
            if ($locality === 'remote') {
                continue;
            }

            $source = $definitions[$name]->dictionary->source;

            foreach ($source->elements->children ?? [] as $pair) {
                $position = $fields[$name][$pair->first] ?? null;
                $changed = ($pair->first === 'db' && ($pair->second->value->value ?? $pair->second->name ?? null) === $connection->getDatabaseName())
                    || ($position !== null && isset($changes[$position]));

                if ($locality === 'unknown' && $changed) {
                    throw new RuntimeException("Cannot determine dictionary [{$name}] source locality for a portable dump. "
                        . 'For a same-server source, remove redundant HOST/PORT overrides; otherwise move the relevant database and query configuration into its named collection without changing its meaning.');
                }

                if ($locality === 'local' && $position !== null) {
                    $render[$position] = $rewritten[$position];
                }
            }
        }

        $rendered = $this->formatDefinitions($connection, $render);

        foreach ($localities as $name => $locality) {
            if ($locality !== 'local') {
                continue;
            }

            /** @var object{dictionary: stdClass}&stdClass $definition */
            $definition = clone $definitions[$name];
            $definition->dictionary = clone $definition->dictionary;
            /** @var stdClass $source */
            $source = clone $definition->dictionary->source;
            $source->elements = clone $source->elements;

            foreach ($source->elements->children ?? [] as $key => $pair) {
                $position = $fields[$name][$pair->first] ?? null;
                $value = $pair->second->value->value ?? $pair->second->name ?? null;

                if ($pair->first === 'db' && $value === $connection->getDatabaseName()) {
                    $value = self::STRING;
                } elseif ($position !== null) {
                    $value = isset($macros[$position]) ? str_replace($macros[$position], '{condition}', $rendered[$position]) : $rendered[$position];
                } else {
                    continue;
                }

                /** @var stdClass $pair */
                $pair = clone $pair;
                $pair->second = (object) ['type' => 'Literal', 'value' => (object) ['field_type' => 'String', 'value' => $value]];
                $source->elements->children[$key] = $pair;
            }

            $definition->dictionary->source = $source;
            $definitions[$name] = $definition;
        }

        return [$definitions, $nestedNodes];
    }

    /**
     * Stream the JSON representations through one external table, preserving caller keys.
     *
     * @param array<int, stdClass> $definitions
     * @return array<int, string>
     */
    protected function formatDefinitions(Connection $connection, array $definitions): array
    {
        if ($definitions === []) {
            return [];
        }

        $encoder = new BinaryJsonEncoder;
        $rows = static function () use ($definitions, $encoder): iterable {
            foreach ($definitions as $position => $definition) {
                yield ['position' => $position, 'definition' => $encoder->encode($definition)];
            }
        };
        $external = ExternalTable::fromRows('_schema_definitions', ['position' => 'UInt64', 'definition' => 'String'], $rows);
        /** @var Grammar $grammar */
        $grammar = $connection->getSchemaGrammar();
        $result = $connection->selectResult(
            $grammar->compileFormatSchemaDefinitions(),
            [],
            false,
            QueryOptions::make()->externalTable($external)->retryOnConnectionLoss(false)
        );
        $formatted = [];

        foreach ($result->rows() as $row) {
            $formatted[(int) $row->position] = $row->sql;
        }

        return $formatted;
    }

    /**
     * Fixed markers must never collide with application definitions or migration data.
     */
    protected function ensureNoMarkerCollision(string $value): void
    {
        foreach ([self::IDENTIFIER, self::STRING, self::NESTED_IDENTIFIER, self::NESTED_STRING] as $marker) {
            if (str_contains($value, $marker)) {
                throw new RuntimeException('Schema data contains a reserved database marker; rename or remove that value before dumping.');
            }
        }
    }

    /**
     * Schema state uses the existing HTTP connection, not an external process.
     */
    protected function baseVariables(#[SensitiveParameter] array $config): array
    {
        return [];
    }
}
