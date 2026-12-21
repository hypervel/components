<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Connection as BaseConnection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint as BaseBlueprint;
use Hypervel\Database\Schema\Grammars\Grammar as BaseGrammar;
use Hypervel\Database\Schema\IndexDefinition;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Fluent;
use InvalidArgumentException;
use LogicException;

use function array_any;
use function array_key_exists;
use function array_merge;
use function compact;
use function count;
use function in_array;
use function is_array;
use function method_exists;
use function strtolower;
use function strtoupper;
use function ucfirst;

/**
 * @extends BaseBlueprint<ColumnDefinition>
 */
class Blueprint extends BaseBlueprint implements Transient
{
    /** @var Connection */
    protected BaseConnection $connection;

    /** @var Grammar */
    protected BaseGrammar $grammar;

    public ?string $cluster;

    /**
     * Capture the default schema cluster before the definition callback runs.
     */
    public function __construct(BaseConnection $connection, string $table, ?Closure $callback = null)
    {
        $this->cluster = $connection->getConfig('cluster');

        parent::__construct($connection, $table, $callback);
    }

    /**
     * Compile replacement-style changes against one fresh writer snapshot.
     *
     * The optional timeout bounds only the change-preparation metadata read.
     */
    public function toSql(?int $timeout = null): array
    {
        if ($this->creating() || ! array_any($this->columns, static fn (Fluent $column): bool => (bool) $column['change'])) {
            return parent::toSql();
        }

        $this->addImpliedCommands();
        $this->ensureCommandsAreValid();
        $schema = $this->connection->getSchemaBuilder();
        $snapshot = $this->connection->withoutPretending(fn () => $schema->timeout($timeout)->describeColumns($this->table));
        $columns = [];

        foreach ($snapshot as $column) {
            $columns[$column->name] = [
                'defaultKind' => $column->defaultKind,
                'comment' => $column->comment !== '',
                'codec' => $column->codec !== '',
                'ttl' => $column->ttl !== '',
            ];
        }

        $statements = [];

        foreach ($this->commands as $command) {
            if ($command['shouldBeSkipped']) {
                continue;
            }

            $removals = [];

            if ($command['name'] === 'add' || $command['name'] === 'change') {
                $name = $command['column']['name'];
                $modifiers = $this->columnModifiers($command['column']);

                if ($command['name'] === 'change' && isset($columns[$name])) {
                    $previous = $columns[$name];

                    if ($previous['defaultKind'] !== '' && $modifiers['defaultKind'] === '') {
                        // ClickHouse rejects REMOVE EPHEMERAL by design; ephemeral columns must be dropped or replaced with another default kind.
                        if ($previous['defaultKind'] === 'EPHEMERAL') {
                            throw new LogicException("ClickHouse cannot remove EPHEMERAL from [{$name}]. Explicitly retain ephemeral() or replace it with default(), materialized(), or alias().");
                        }

                        $removals[] = $previous['defaultKind'];
                    }

                    foreach (['comment', 'codec', 'ttl'] as $modifier) {
                        if ($previous[$modifier] && $command['column'][$modifier] === null) {
                            $removals[] = strtoupper($modifier);
                        }
                    }
                }

                $columns[$name] = $modifiers;
            } elseif ($command['name'] === 'renameColumn' && isset($columns[$command['from']])) {
                $columns[$command['to']] = $columns[$command['from']];
                unset($columns[$command['from']]);
            } elseif ($command['name'] === 'dropColumn') {
                foreach ($command['columns'] as $name) {
                    unset($columns[$name]);
                }
            } elseif ($command['name'] === 'removeColumnAttribute' && isset($columns[$command['column']])) {
                $attribute = $command['attribute'];

                if (in_array($attribute, ['DEFAULT', 'MATERIALIZED', 'ALIAS'], true)) {
                    $columns[$command['column']]['defaultKind'] = '';
                } else {
                    $columns[$command['column']][strtolower($attribute)] = false;
                }
            }

            $method = 'compile' . ucfirst($command['name']);
            $sql = $command['name'] === 'change'
                ? $this->grammar->compileChange($this, $command, $removals)
                : $this->grammar->{$method}($this, $command);

            if ($sql !== null) {
                $statements = array_merge($statements, (array) $sql);
            }
        }

        return $statements;
    }

    /**
     * Describe only the modifier presence needed by subsequent commands.
     *
     * @param Fluent<string, *> $column
     * @return array{defaultKind: string, comment: bool, codec: bool, ttl: bool}
     */
    protected function columnModifiers(Fluent $column): array
    {
        $attributes = $column->getAttributes();

        return [
            'defaultKind' => match (true) {
                array_key_exists('default', $attributes), (bool) $column['useCurrent'] => 'DEFAULT',
                isset($attributes['storedAs']) => 'MATERIALIZED',
                isset($attributes['virtualAs']) => 'ALIAS',
                array_key_exists('ephemeral', $attributes) => 'EPHEMERAL',
                default => '',
            },
            'comment' => $column['comment'] !== null && $column['comment'] !== '',
            'codec' => $column['codec'] !== null,
            'ttl' => $column['ttl'] !== null,
        ];
    }

    /**
     * Execute schema commands on the configured or explicitly selected cluster.
     */
    public function onCluster(?string $cluster = null): static
    {
        $this->cluster = $cluster ?? $this->connection->getConfig('cluster')
            ?? throw new InvalidArgumentException('No ClickHouse cluster is configured for this connection.');

        return $this;
    }

    /**
     * Execute schema commands only on the selected server.
     */
    public function withoutCluster(): static
    {
        $this->cluster = null;

        return $this;
    }

    /**
     * Set the sorting key, with an empty list explicitly choosing tuple().
     *
     * @param array<Expression|string>|Expression|string ...$columns
     * @return Fluent<string, mixed>
     */
    public function orderBy(array|Expression|string ...$columns): Fluent
    {
        if (count($columns) === 1 && is_array($columns[0])) {
            $columns = $columns[0];
        }

        return $this->addCommand('orderBy', compact('columns'));
    }

    /**
     * Set the native partition expression for a new table.
     *
     * @return Fluent<string, mixed>
     */
    public function partitionBy(Expression|string $expression): Fluent
    {
        return $this->addCommand('partitionBy', compact('expression'));
    }

    /**
     * Reject PostgreSQL range-partition syntax on ClickHouse blueprints.
     */
    #[Unsupported('Use partitionBy() with a native ClickHouse partition expression.')]
    public function partitionByRange(array|string $columns): never
    {
        throw new LogicException('ClickHouse does not support PostgreSQL range partitioning. Use partitionBy() with a native partition expression.');
    }

    /**
     * Set the native sampling expression.
     *
     * @return Fluent<string, mixed>
     */
    public function sampleBy(Expression|string $expression): Fluent
    {
        return $this->addCommand('sampleBy', compact('expression'));
    }

    /**
     * Set the native table expiration expression.
     *
     * @return Fluent<string, mixed>
     */
    public function ttl(Expression|string $expression): Fluent
    {
        return $this->addCommand('ttl', compact('expression'));
    }

    /**
     * Set storage-engine settings without changing connection request settings.
     *
     * @param array<string, bool|float|int|string> $settings
     * @return Fluent<string, mixed>
     */
    public function settings(array $settings): Fluent
    {
        return $this->addCommand('settings', compact('settings'));
    }

    /**
     * Enable the table columns required by native lightweight updates.
     *
     * @return Fluent<string, mixed>
     */
    public function lightweightUpdates(): Fluent
    {
        return $this->settings(['enable_block_number_column' => 1, 'enable_block_offset_column' => 1]);
    }

    /**
     * Remove a column's default expression.
     *
     * @return Fluent<string, mixed>
     */
    public function removeDefault(string $column): Fluent
    {
        return $this->addCommand('removeColumnAttribute', ['column' => $column, 'attribute' => 'DEFAULT']);
    }

    /**
     * Remove a column's stored generated expression.
     *
     * @return Fluent<string, mixed>
     */
    public function removeMaterialized(string $column): Fluent
    {
        return $this->addCommand('removeColumnAttribute', ['column' => $column, 'attribute' => 'MATERIALIZED']);
    }

    /**
     * Remove a column's generated alias expression.
     *
     * @return Fluent<string, mixed>
     */
    public function removeAlias(string $column): Fluent
    {
        return $this->addCommand('removeColumnAttribute', ['column' => $column, 'attribute' => 'ALIAS']);
    }

    /**
     * Remove a column's comment.
     *
     * @return Fluent<string, mixed>
     */
    public function removeComment(string $column): Fluent
    {
        return $this->addCommand('removeColumnAttribute', ['column' => $column, 'attribute' => 'COMMENT']);
    }

    /**
     * Remove a column's explicit compression codec.
     *
     * @return Fluent<string, mixed>
     */
    public function removeCodec(string $column): Fluent
    {
        return $this->addCommand('removeColumnAttribute', ['column' => $column, 'attribute' => 'CODEC']);
    }

    /**
     * Remove a column's expiration expression.
     *
     * @return Fluent<string, mixed>
     */
    public function removeTtl(string $column): Fluent
    {
        return $this->addCommand('removeColumnAttribute', ['column' => $column, 'attribute' => 'TTL']);
    }

    /**
     * Define a native data-skipping index over a trusted SQL expression.
     */
    public function skipIndex(string $name, Expression|string $expression, string $type, int $granularity = 1): SkipIndexDefinition
    {
        $definition = (new SkipIndexDefinition([
            'name' => 'skipIndex',
            'index' => $name,
            'expression' => $expression,
            'type' => $type,
        ]))->granularity($granularity);

        return $this->addCommandDefinition($definition);
    }

    /**
     * Remove a data-skipping index and its stored data.
     *
     * @return Fluent<string, mixed>
     */
    public function dropSkipIndex(string $name): Fluent
    {
        return $this->addCommand('dropSkipIndex', ['index' => $name]);
    }

    /**
     * Capture a projection body with its values rendered as typed SQL literals.
     *
     * @param (Closure(QueryBuilder): mixed)|QueryBuilder $query
     * @return Fluent<string, mixed>
     */
    public function projection(string $name, Closure|QueryBuilder $query): Fluent
    {
        if ($query instanceof Closure) {
            $callback = $query;
            $query = $this->connection->query();
            $callback($query);
        }

        return $this->addCommand('projection', ['projection' => $name, 'query' => $this->grammar->compileProjectionQuery($query)]);
    }

    /**
     * Remove a projection and its materialized data.
     *
     * @return Fluent<string, mixed>
     */
    public function dropProjection(string $name): Fluent
    {
        return $this->addCommand('dropProjection', ['projection' => $name]);
    }

    /**
     * Define the native primary key without a constraint name or index algorithm.
     */
    public function primary(array|string $columns, ?string $name = null, ?string $algorithm = null): IndexDefinition
    {
        if ($name !== null || $algorithm !== null) {
            throw new LogicException('ClickHouse primary keys do not support constraint names or index algorithms.');
        }

        return parent::primary($columns);
    }

    /**
     * Reject relational index operations without reinterpreting their semantics.
     */
    protected function indexCommand(string $type, array|string $columns, ?string $index, ?string $algorithm = null, ?string $operatorClass = null): IndexDefinition
    {
        if ($type !== 'primary') {
            throw new LogicException('ClickHouse does not support relational indexes or constraints. Use skipIndex() or a native primary() key.');
        }

        return parent::indexCommand($type, $columns, $index, $algorithm, $operatorClass);
    }

    /**
     * Reject foreign-key constraints before adding a command.
     */
    #[Unsupported]
    public function foreign(array|string $columns, ?string $name = null): never
    {
        throw new LogicException('ClickHouse does not enforce foreign-key constraints.');
    }

    /**
     * Reject relational index renaming without a close-looking substitute.
     */
    #[Unsupported('Drop and recreate the data-skipping index instead.')]
    public function renameIndex(string $from, string $to): never
    {
        throw new LogicException('ClickHouse does not rename data-skipping indexes. Drop and recreate the skip index instead.');
    }

    /**
     * Reject commands that cannot be compiled instead of silently ignoring them.
     */
    protected function ensureCommandsAreValid(): void
    {
        foreach ($this->commands as $command) {
            $method = 'compile' . ucfirst($command['name']);

            if (! $command['shouldBeSkipped'] && ! method_exists($this->grammar, $method) && ! $this->grammar::hasMacro($method)) {
                throw new LogicException("ClickHouse does not support the [{$command['name']}] schema command.");
            }
        }
    }

    /**
     * Create a column with an explicit native type.
     */
    public function column(string $name, Type $type): ColumnDefinition
    {
        return $this->addColumn('native', $name, ['nativeType' => $type]);
    }

    /**
     * Create a Int8 column.
     */
    public function int8(string $column): ColumnDefinition
    {
        return $this->column($column, Type::int8());
    }

    /**
     * Create a Int16 column.
     */
    public function int16(string $column): ColumnDefinition
    {
        return $this->column($column, Type::int16());
    }

    /**
     * Create a Int32 column.
     */
    public function int32(string $column): ColumnDefinition
    {
        return $this->column($column, Type::int32());
    }

    /**
     * Create a Int64 column.
     */
    public function int64(string $column): ColumnDefinition
    {
        return $this->column($column, Type::int64());
    }

    /**
     * Create a Int128 column.
     */
    public function int128(string $column): ColumnDefinition
    {
        return $this->column($column, Type::int128());
    }

    /**
     * Create a Int256 column.
     */
    public function int256(string $column): ColumnDefinition
    {
        return $this->column($column, Type::int256());
    }

    /**
     * Create a UInt8 column.
     */
    public function uint8(string $column): ColumnDefinition
    {
        return $this->column($column, Type::uint8());
    }

    /**
     * Create a UInt16 column.
     */
    public function uint16(string $column): ColumnDefinition
    {
        return $this->column($column, Type::uint16());
    }

    /**
     * Create a UInt32 column.
     */
    public function uint32(string $column): ColumnDefinition
    {
        return $this->column($column, Type::uint32());
    }

    /**
     * Create a UInt64 column.
     */
    public function uint64(string $column): ColumnDefinition
    {
        return $this->column($column, Type::uint64());
    }

    /**
     * Create a UInt128 column.
     */
    public function uint128(string $column): ColumnDefinition
    {
        return $this->column($column, Type::uint128());
    }

    /**
     * Create a UInt256 column.
     */
    public function uint256(string $column): ColumnDefinition
    {
        return $this->column($column, Type::uint256());
    }

    /**
     * Create a Float32 column.
     */
    public function float32(string $column): ColumnDefinition
    {
        return $this->column($column, Type::float32());
    }

    /**
     * Create a Float64 column.
     */
    public function float64(string $column): ColumnDefinition
    {
        return $this->column($column, Type::float64());
    }

    /**
     * Create a BFloat16 column.
     */
    public function bfloat16(string $column): ColumnDefinition
    {
        return $this->column($column, Type::bfloat16());
    }

    /**
     * Create a Bool column.
     */
    public function bool(string $column): ColumnDefinition
    {
        return $this->column($column, Type::bool());
    }

    /**
     * Create a Date32 column.
     */
    public function date32(string $column): ColumnDefinition
    {
        return $this->column($column, Type::date32());
    }

    /**
     * Create a IPv4 column.
     */
    public function ipv4(string $column): ColumnDefinition
    {
        return $this->column($column, Type::ipv4());
    }

    /**
     * Create a IPv6 column.
     */
    public function ipv6(string $column): ColumnDefinition
    {
        return $this->column($column, Type::ipv6());
    }

    /**
     * Create a Nothing column.
     */
    public function nothing(string $column): ColumnDefinition
    {
        return $this->column($column, Type::nothing());
    }

    /**
     * Create a Point column.
     */
    public function point(string $column): ColumnDefinition
    {
        return $this->column($column, Type::point());
    }

    /**
     * Create a MultiPoint column.
     */
    public function multiPoint(string $column): ColumnDefinition
    {
        return $this->column($column, Type::multiPoint());
    }

    /**
     * Create a Ring column.
     */
    public function ring(string $column): ColumnDefinition
    {
        return $this->column($column, Type::ring());
    }

    /**
     * Create a LineString column.
     */
    public function lineString(string $column): ColumnDefinition
    {
        return $this->column($column, Type::lineString());
    }

    /**
     * Create a MultiLineString column.
     */
    public function multiLineString(string $column): ColumnDefinition
    {
        return $this->column($column, Type::multiLineString());
    }

    /**
     * Create a Polygon column.
     */
    public function polygon(string $column): ColumnDefinition
    {
        return $this->column($column, Type::polygon());
    }

    /**
     * Create a MultiPolygon column.
     */
    public function multiPolygon(string $column): ColumnDefinition
    {
        return $this->column($column, Type::multiPolygon());
    }

    /**
     * Create a FixedString column.
     */
    public function fixedString(string $column, int $length): ColumnDefinition
    {
        return $this->column($column, Type::fixedString($length));
    }

    /**
     * Create a Decimal32 column.
     */
    public function decimal32(string $column, int $scale): ColumnDefinition
    {
        return $this->column($column, Type::decimal32($scale));
    }

    /**
     * Create a Decimal64 column.
     */
    public function decimal64(string $column, int $scale): ColumnDefinition
    {
        return $this->column($column, Type::decimal64($scale));
    }

    /**
     * Create a Decimal128 column.
     */
    public function decimal128(string $column, int $scale): ColumnDefinition
    {
        return $this->column($column, Type::decimal128($scale));
    }

    /**
     * Create a Decimal256 column.
     */
    public function decimal256(string $column, int $scale): ColumnDefinition
    {
        return $this->column($column, Type::decimal256($scale));
    }

    /**
     * Create a DateTime64 column.
     */
    public function dateTime64(string $column, int $precision = 6, ?string $timezone = null): ColumnDefinition
    {
        return $this->column($column, Type::dateTime64($precision, $timezone));
    }

    /**
     * Create a Time64 column.
     */
    public function time64(string $column, int $precision = 6): ColumnDefinition
    {
        return $this->column($column, Type::time64($precision));
    }

    /**
     * Create a Interval column.
     */
    public function interval(string $column, string $unit): ColumnDefinition
    {
        return $this->column($column, Type::interval($unit));
    }

    /**
     * Create a Enum8 column.
     *
     * @param array<string, int> $values
     */
    public function enum8(string $column, array $values): ColumnDefinition
    {
        return $this->column($column, Type::enum8($values));
    }

    /**
     * Create a Enum16 column.
     *
     * @param array<string, int> $values
     */
    public function enum16(string $column, array $values): ColumnDefinition
    {
        return $this->column($column, Type::enum16($values));
    }

    /**
     * Create a Array column.
     */
    public function array(string $column, Type $type): ColumnDefinition
    {
        return $this->column($column, Type::array($type));
    }

    /**
     * Create a Map column.
     */
    public function map(string $column, Type $key, Type $value): ColumnDefinition
    {
        return $this->column($column, Type::map($key, $value));
    }

    /**
     * Create a Tuple column.
     *
     * @param array<array-key, Type> $types
     */
    public function tuple(string $column, array $types): ColumnDefinition
    {
        return $this->column($column, Type::tuple($types));
    }

    /**
     * Create a Nested column.
     *
     * @param array<array-key, Type> $types
     */
    public function nested(string $column, array $types): ColumnDefinition
    {
        return $this->column($column, Type::nested($types));
    }

    /**
     * Create a Nullable column.
     */
    public function nullable(string $column, Type $type): ColumnDefinition
    {
        return $this->column($column, Type::nullable($type));
    }

    /**
     * Create a LowCardinality column.
     */
    public function lowCardinality(string $column, Type $type): ColumnDefinition
    {
        return $this->column($column, Type::lowCardinality($type));
    }

    /**
     * Create a Dynamic column.
     */
    public function dynamic(string $column, ?int $maxTypes = null): ColumnDefinition
    {
        return $this->column($column, Type::dynamic($maxTypes));
    }

    /**
     * Create a Variant column.
     */
    public function variant(string $column, Type ...$types): ColumnDefinition
    {
        return $this->column($column, Type::variant(...$types));
    }

    /**
     * Create a QBit column.
     */
    public function qbit(string $column, Type $type, int $dimension): ColumnDefinition
    {
        return $this->column($column, Type::qbit($type, $dimension));
    }

    /**
     * Create a AggregateFunction column.
     *
     * @param list<Type> $types
     */
    public function aggregateFunction(string $column, string $function, array $types, ?int $version = null): ColumnDefinition
    {
        return $this->column($column, Type::aggregateFunction($function, $types, $version));
    }

    /**
     * Create a SimpleAggregateFunction column.
     *
     * @param list<Type> $types
     */
    public function simpleAggregateFunction(string $column, string $function, array $types): ColumnDefinition
    {
        return $this->column($column, Type::simpleAggregateFunction($function, $types));
    }

    /**
     * Create ordinary columns through the driver-specific definition factory.
     */
    protected function newColumnDefinition(array $attributes): ColumnDefinition
    {
        if ($attributes['autoIncrement'] ?? false) {
            throw new LogicException('ClickHouse does not support auto-incrementing columns. Supply application-generated keys.');
        }

        if (in_array($attributes['type'], ['set', 'geometry', 'geography', 'vector', 'tsvector', 'timeTz'], true)) {
            throw new LogicException(
                "ClickHouse does not support the Laravel [{$attributes['type']}] column contract. Use column() with an explicit native Type.",
            );
        }

        return new ColumnDefinition($attributes);
    }

    /**
     * Reject foreign-key columns before constructing a partial definition.
     */
    #[Unsupported('Declare the native key column explicitly.')]
    public function foreignId(string $column): never
    {
        throw new LogicException('ClickHouse does not enforce foreign keys. Declare the native key column explicitly.');
    }

    /**
     * Reject foreign-key columns before constructing a partial definition.
     */
    #[Unsupported('Declare the native key column explicitly.')]
    public function foreignIdFor(Model|string $model, ?string $column = null): never
    {
        throw new LogicException('ClickHouse does not enforce foreign keys. Declare the native key column explicitly.');
    }

    /**
     * Reject foreign-key columns before constructing a partial definition.
     */
    #[Unsupported('Declare the native key column explicitly.')]
    public function foreignUuidFor(Model|string $model, ?string $column = null): never
    {
        throw new LogicException('ClickHouse does not enforce foreign keys. Declare the native key column explicitly.');
    }

    /**
     * Reject foreign-key columns before constructing a partial definition.
     */
    #[Unsupported('Declare the native key column explicitly.')]
    public function foreignUlidFor(Model|string $model, ?string $column = null): never
    {
        throw new LogicException('ClickHouse does not enforce foreign keys. Declare the native key column explicitly.');
    }

    /**
     * Reject foreign-key columns before constructing a partial definition.
     */
    #[Unsupported('Declare the native key column explicitly.')]
    public function foreignUuid(string $column): never
    {
        throw new LogicException('ClickHouse does not enforce foreign keys. Declare the native key column explicitly.');
    }

    /**
     * Reject foreign-key columns before constructing a partial definition.
     */
    #[Unsupported('Declare the native key column explicitly.')]
    public function foreignUlid(string $column, ?int $length = 26): never
    {
        throw new LogicException('ClickHouse does not enforce foreign keys. Declare the native key column explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function morphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function nullableMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function numericMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function nullableNumericMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function uuidMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function nullableUuidMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function ulidMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }

    /**
     * Reject indexed morph columns before adding either column.
     */
    #[Unsupported('Declare the type and key columns explicitly.')]
    public function nullableUlidMorphs(string $name, ?string $indexName = null, ?string $after = null): never
    {
        throw new LogicException('ClickHouse does not support relational morph indexes. Declare the type and key columns explicitly.');
    }
}
