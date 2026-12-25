<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Concerns\CompilesPartitions;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Connection as BaseConnection;
use Hypervel\Database\Schema\Blueprint as BaseBlueprint;
use Hypervel\Database\Schema\Grammars\Grammar as BaseGrammar;
use Hypervel\Support\Fluent;
use InvalidArgumentException;
use LogicException;

use function array_combine;
use function array_first;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_last;
use function array_map;
use function array_replace;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function range;
use function str_replace;
use function strtolower;
use function trim;

/**
 * @phpstan-import-type DictionaryDefault from DictionaryAttributeDefinition
 */
class Grammar extends BaseGrammar
{
    use CompilesPartitions;

    public const string DEFAULT_ENGINE = 'MergeTree';

    /** @var Connection */
    protected BaseConnection $connection;

    /**
     * Resolve a configured storage engine without validating server-owned syntax.
     */
    public function configuredEngine(string $option = 'engine'): string
    {
        $engine = $this->connection->getConfig($option) ?? self::DEFAULT_ENGINE;

        if (! is_string($engine) || trim($engine) === '') {
            throw new InvalidArgumentException("The ClickHouse {$option} must be a nonempty engine expression.");
        }

        return $engine;
    }

    /**
     * Compile a native table definition and its inline keys and indexes.
     *
     * @param Fluent<string, *> $command
     */
    public function compileCreate(Blueprint $blueprint, Fluent $command): string
    {
        if ($blueprint->charset !== null || $blueprint->collation !== null) {
            throw new LogicException('ClickHouse tables do not support charset or collation options.');
        }

        if ($blueprint->temporary && ! $this->connection->inSession()) {
            throw new LogicException('Create ClickHouse temporary tables inside Connection::session().');
        }

        $engine = $blueprint->engine ?? $this->configuredEngine();
        $orders = $this->getCommandsByName($blueprint, 'orderBy');
        $order = $orders === [] ? null : array_last($orders);

        $this->ensureSortingKey($engine, $order !== null);

        $columns = $this->getColumns($blueprint);

        foreach ($this->getCommandsByName($blueprint, 'skipIndex') as $index) {
            $columns[] = $this->skipIndexDefinition($index);
        }

        foreach ($this->getCommandsByName($blueprint, 'projection') as $projection) {
            $columns[] = $this->projectionDefinition($projection);
        }

        $sql = ($blueprint->temporary ? 'create temporary table ' : 'create table ')
            . $this->tableWithCluster($blueprint) . ' (' . implode(', ', $columns) . ') engine = ' . $engine;

        foreach (['partitionBy' => ' partition by ', 'sampleBy' => ' sample by '] as $name => $clause) {
            $commands = $this->getCommandsByName($blueprint, $name);

            if ($commands !== []) {
                $sql .= $clause . $this->getValue(array_last($commands)['expression']);
            }
        }

        $primary = $this->getCommandsByName($blueprint, 'primary');

        if (count($primary) > 1) {
            throw new InvalidArgumentException('A ClickHouse table may declare only one primary key.');
        }

        if ($primary !== []) {
            $keys = $this->keyColumns(array_first($primary)['columns']);
            $sql .= ' primary key ' . ($keys === [] ? 'tuple()' : '(' . implode(', ', $keys) . ')');
        }

        if ($order !== null) {
            $keys = $this->keyColumns($order['columns']);
            $sql .= ' order by ' . ($keys === [] ? 'tuple()' : '(' . implode(', ', $keys) . ')');
        }

        $ttls = $this->getCommandsByName($blueprint, 'ttl');

        if ($ttls !== []) {
            $sql .= ' ttl ' . $this->getValue(array_last($ttls)['expression']);
        }

        $settings = [];

        foreach ($this->getCommandsByName($blueprint, 'settings') as $setting) {
            $settings = array_replace($settings, $setting['settings']);
        }

        if ($settings !== []) {
            $sql .= ' settings ' . $this->settingAssignments($settings);
        }

        $comments = $this->getCommandsByName($blueprint, 'tableComment');

        if ($comments !== []) {
            $sql .= ' comment ' . $this->escape(array_last($comments)['comment']);
        }

        return $sql;
    }

    /**
     * Compile a materialized view while retaining its SELECT placeholders.
     */
    public function compileCreateMaterializedView(MaterializedViewDefinition $view, bool $replace = false): string
    {
        if ($view->query === null) {
            throw new LogicException('A materialized view requires a SELECT body supplied through as().');
        }

        if ($view->populate && $view->empty) {
            throw new LogicException('A materialized view cannot use both populate() and empty().');
        }

        $sql = ($replace ? 'create or replace materialized view ' : 'create materialized view ')
            . $this->wrapTable($view->name) . $this->compileCluster($view->cluster)
            . $this->compileViewRefresh($view) . $this->compileViewStorage($view)
            . ($view->populate ? ' populate' : ($view->empty ? ' empty' : ''));

        if ($view->definer !== null) {
            $sql .= ' definer = ' . $this->wrapValue($view->definer);
        }

        if ($view->sqlSecurity !== null) {
            $sql .= ' sql security ' . $view->sqlSecurity->value;
        }

        if ($view->comment !== null) {
            $sql .= ' comment ' . $this->escape($view->comment);
        }

        return $sql . ' as ' . $view->query
            . ($view->querySettings === [] ? '' : ' settings ' . $this->settingAssignments($view->querySettings));
    }

    /**
     * Compile dictionary literals separately from bound source expressions.
     */
    public function compileCreateDictionary(DictionaryDefinition $dictionary, bool $replace = false): string
    {
        if ($dictionary->columns === [] || $dictionary->source === null || $dictionary->layout === null) {
            throw new LogicException('A dictionary requires attributes, source(), and layout().');
        }

        $columns = [];
        $primary = [];

        foreach ($dictionary->columns as $column) {
            $columns[] = $this->dictionaryAttributeDefinition($column);

            if ($column['primary']) {
                $primary[] = $this->wrapValue($column['name']);
            }
        }

        $sql = ($replace ? 'create or replace dictionary ' : 'create dictionary ')
            . $this->wrapTable($dictionary->name) . $this->compileCluster($dictionary->cluster)
            . ' (' . implode(', ', $columns) . ')'
            . ($primary === [] ? '' : ' primary key ' . implode(', ', $primary))
            . ' source(' . $dictionary->source . ')';

        if ($dictionary->lifetime !== null) {
            $sql .= ' lifetime(' . ($dictionary->lifetime['max'] === null
                ? $dictionary->lifetime['min']
                : 'min ' . $dictionary->lifetime['min'] . ' max ' . $dictionary->lifetime['max']) . ')';
        }

        $sql .= ' layout(' . $dictionary->layout . ')';

        if ($dictionary->range !== null) {
            $sql .= ' range(min ' . $this->wrapValue($dictionary->range['min'])
                . ' max ' . $this->wrapValue($dictionary->range['max']) . ')';
        }

        if ($dictionary->settings !== []) {
            $sql .= ' settings(' . $this->settingAssignments($dictionary->settings) . ')';
        }

        return $sql . ($dictionary->comment === null ? '' : ' comment ' . $this->escape($dictionary->comment));
    }

    /**
     * Compile independently declared defaults, source expressions, and native flags.
     */
    protected function dictionaryAttributeDefinition(DictionaryAttributeDefinition $column): string
    {
        $sql = $this->wrapValue($column['name']) . ' ' . $column['type'];

        if (array_key_exists('default', $column->getAttributes())) {
            $sql .= ' default ' . $this->dictionaryDefault($column['default']);
        }

        if ($column['expression'] !== null) {
            $sql .= ' expression ' . $this->getValue($column['expression']);
        }

        foreach (['hierarchical' => 'hierarchical', 'bidirectional' => 'bidirectional', 'injective' => 'injective', 'isObjectId' => 'is_object_id'] as $attribute => $keyword) {
            if ($column[$attribute]) {
                $sql .= ' ' . $keyword;
            }
        }

        return $sql;
    }

    /**
     * Render literals without the casts or placeholders dictionary DEFAULT rejects.
     *
     * @param DictionaryDefault $value
     */
    protected function dictionaryDefault(array|Expression|bool|float|int|string|null $value): string
    {
        return match (true) {
            $value instanceof Expression => $this->getValue($value),
            is_array($value) => '[' . implode(', ', array_map($this->dictionaryDefault(...), $value)) . ']',
            is_float($value) => RequestCompiler::formatFloat($value),
            default => $this->escape($value, is_string($value)),
        };
    }

    /**
     * Drop a dictionary using its distinct native object command.
     */
    public function compileDropDictionary(string $name, bool $ifExists = false, ?string $cluster = null): string
    {
        return 'drop dictionary ' . ($ifExists ? 'if exists ' : '') . $this->wrapTable($name) . $this->compileCluster($cluster);
    }

    /**
     * Keep target tables and owned storage as distinct native forms.
     */
    protected function compileViewStorage(MaterializedViewDefinition $view): string
    {
        if ($view->target !== null) {
            if ($view->engine !== null || $view->orders !== null || $view->primaryKey !== null
                || $view->partition !== null || $view->sample !== null || $view->ttl !== null || $view->settings !== []) {
                throw new LogicException('A materialized view using to() cannot also declare owned storage. Configure the target table separately.');
            }

            return ' to ' . $this->wrapTable($view->target);
        }

        $engine = $view->engine ?? $this->configuredEngine();
        $this->ensureSortingKey($engine, $view->orders !== null);
        $sql = ' engine = ' . $engine;

        if ($view->partition !== null) {
            $sql .= ' partition by ' . $this->getValue($view->partition);
        }

        if ($view->primaryKey !== null) {
            $keys = $this->keyColumns($view->primaryKey);
            $sql .= ' primary key ' . ($keys === [] ? 'tuple()' : '(' . implode(', ', $keys) . ')');
        }

        if ($view->orders !== null) {
            $keys = $this->keyColumns($view->orders);
            $sql .= ' order by ' . ($keys === [] ? 'tuple()' : '(' . implode(', ', $keys) . ')');
        }

        if ($view->sample !== null) {
            $sql .= ' sample by ' . $this->getValue($view->sample);
        }

        if ($view->ttl !== null) {
            $sql .= ' ttl ' . $this->getValue($view->ttl);
        }

        return $sql . ($view->settings === [] ? '' : ' settings ' . $this->settingAssignments($view->settings));
    }

    /**
     * Compile native scheduling without interpreting interval expressions.
     */
    protected function compileViewRefresh(MaterializedViewDefinition $view): string
    {
        if ($view->offset !== null && $view->refreshMode !== 'every') {
            throw new LogicException('A refresh offset requires refreshEvery().');
        }

        if ($view->refreshMode === null && $view->dependencies === []) {
            if ($view->randomize !== null || $view->refreshSettings !== [] || $view->append) {
                throw new LogicException('Refresh options require a schedule or dependencies.');
            }

            return '';
        }

        $sql = ' refresh';

        if ($view->refreshMode !== null) {
            $sql .= ' ' . $view->refreshMode . ' ' . $view->interval;
        }

        if ($view->offset !== null) {
            $sql .= ' offset ' . $view->offset;
        }

        if ($view->randomize !== null) {
            $sql .= ' randomize for ' . $view->randomize;
        }

        if ($view->dependencies !== []) {
            $sql .= ' depends on ' . implode(', ', array_map($this->wrapTable(...), $view->dependencies));
        }

        if ($view->refreshSettings !== []) {
            $sql .= ' settings ' . $this->settingAssignments($view->refreshSettings);
        }

        return $sql . ($view->append ? ' append' : '');
    }

    /**
     * Require an explicit choice instead of the server's silent tuple() default.
     */
    protected function ensureSortingKey(string $engine, bool $hasSortingKey): void
    {
        if (! $hasSortingKey && preg_match('/^\s*[`"]?\w*MergeTree\b/i', $engine)) {
            throw new LogicException('A MergeTree table requires an explicit orderBy(). Use orderBy() without columns to choose tuple().');
        }
    }

    /**
     * Compile an added column.
     *
     * @param Fluent<string, *> $command
     */
    public function compileAdd(Blueprint $blueprint, Fluent $command): string
    {
        return 'alter table ' . $this->tableWithCluster($blueprint) . ' add column ' . $this->getColumn($blueprint, $command['column']);
    }

    /**
     * Remove omitted expressions before the server validates the new definition.
     *
     * @param list<string> $removals
     * @return list<string>
     */
    public function compileChange(BaseBlueprint $blueprint, Fluent $command, array $removals = []): array
    {
        $column = $command['column'];
        $definition = $this->getColumn($blueprint, $column);
        $clauses = array_map(
            fn (string $attribute): string => 'modify column ' . $this->wrapValue($column['name']) . ' remove ' . strtolower($attribute),
            $removals,
        );
        $alter = 'alter table ' . $this->tableWithCluster($blueprint) . ' ';
        $definition = 'modify column ' . $definition;

        // A combined ALTER validates against the old default and restores it on a type change.
        if (array_intersect($removals, ['DEFAULT', 'MATERIALIZED', 'ALIAS']) !== []) {
            return [$alter . implode(', ', $clauses), $alter . $definition];
        }

        return [$alter . implode(', ', [$definition, ...$clauses])];
    }

    /**
     * Remove an explicitly named native column attribute.
     *
     * @param Fluent<string, *> $command
     */
    public function compileRemoveColumnAttribute(Blueprint $blueprint, Fluent $command): string
    {
        return 'alter table ' . $this->tableWithCluster($blueprint) . ' modify column '
            . $this->wrapValue($command['column']) . ' remove ' . strtolower($command['attribute']);
    }

    /**
     * Drop a table and wait until its data has been removed.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDrop(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table ' . $this->tableWithCluster($blueprint) . ' sync';
    }

    /**
     * Drop a table if it exists and wait for removal.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropIfExists(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table if exists ' . $this->tableWithCluster($blueprint) . ' sync';
    }

    /**
     * Drop the selected columns in their declared order.
     *
     * @param Fluent<string, *> $command
     * @return list<string>
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): array
    {
        // @phpstan-ignore return.type (the blueprint normalizes the column keys)
        return array_map(
            fn (string $column): string => 'alter table ' . $this->tableWithCluster($blueprint) . ' drop column ' . $this->wrapValue($column),
            $command['columns'],
        );
    }

    /**
     * Rename a column without treating its name as table qualification.
     */
    public function compileRenameColumn(BaseBlueprint $blueprint, Fluent $command): string
    {
        return 'alter table ' . $this->tableWithCluster($blueprint)
            . ' rename column ' . $this->wrapValue($command['from']) . ' to ' . $this->wrapValue($command['to']);
    }

    /**
     * Rename a table using the existing schema and prefix conventions.
     *
     * @param Fluent<string, *> $command
     */
    public function compileRename(Blueprint $blueprint, Fluent $command): string
    {
        return 'rename table ' . $this->wrapTable($blueprint) . ' to ' . $this->wrapTable($command['to']) . $this->clusterClause($blueprint);
    }

    /**
     * Reattach a table using its retained native definition.
     */
    public function compileAttach(string $table, ?string $cluster = null): string
    {
        return 'attach table ' . $this->wrapTable($table) . $this->compileCluster($cluster);
    }

    /**
     * Detach a table without deleting its data or definition.
     */
    public function compileDetach(string $table, bool $permanently = false, ?string $cluster = null): string
    {
        return 'detach table ' . $this->wrapTable($table) . $this->compileCluster($cluster)
            . ($permanently ? ' permanently' : '') . ' sync';
    }

    /**
     * Exchange two table names atomically on each target server.
     */
    public function compileExchange(string $first, string $second, ?string $cluster = null): string
    {
        return 'exchange tables ' . $this->wrapTable($first) . ' and ' . $this->wrapTable($second) . $this->compileCluster($cluster);
    }

    /**
     * Empty an entire table without changing its definition.
     */
    public function compileTruncate(Expression|string $table, ?string $cluster = null): string
    {
        return 'truncate table ' . $this->wrapTable($table) . $this->compileCluster($cluster);
    }

    /**
     * Compile explicit merge options while retaining bound partition values.
     *
     * @param array<Expression|string>|bool|Expression $deduplicate
     */
    public function compileOptimize(string $table, mixed $partition = null, bool $final = false, bool|array|Expression $deduplicate = false, bool $cleanup = false, ?string $cluster = null): string
    {
        $sql = 'optimize table ' . $this->wrapTable($table) . $this->compileCluster($cluster)
            . ($partition === null ? '' : ' partition ' . $this->compilePartition($partition))
            . ($final ? ' final' : '');

        if ($deduplicate !== false) {
            $sql .= ' deduplicate';

            if ($deduplicate !== true) {
                if ($deduplicate === []) {
                    throw new InvalidArgumentException('Deduplication requires at least one column. Use true to compare all columns.');
                }

                $sql .= ' by ' . ($deduplicate instanceof Expression
                    ? $this->getValue($deduplicate)
                    : implode(', ', $this->keyColumns($deduplicate)));
            }
        }

        return $sql . ($cleanup ? ' cleanup' : '');
    }

    /**
     * Create a named collection without treating its name as a qualified table.
     *
     * @param array<string, bool|float|int|string> $values
     */
    public function compileCreateNamedCollection(string $name, array $values, ?string $cluster = null): string
    {
        if ($values === []) {
            throw new InvalidArgumentException('A named collection requires at least one value.');
        }

        return 'create named collection ' . $this->wrapValue($name) . $this->compileCluster($cluster)
            . ' as ' . $this->settingAssignments($values);
    }

    /**
     * Set and remove collection keys without changing the meaning of dotted names.
     *
     * @param array<string, bool|float|int|string> $changes
     * @param list<string> $deletes
     */
    public function compileAlterNamedCollection(string $name, array $changes, array $deletes = [], ?string $cluster = null): string
    {
        if ($changes === [] && $deletes === []) {
            throw new InvalidArgumentException('A named collection alteration requires changes or deleted keys.');
        }

        return 'alter named collection ' . $this->wrapValue($name) . $this->compileCluster($cluster)
            . ($changes === [] ? '' : ' set ' . $this->settingAssignments($changes))
            . ($deletes === [] ? '' : ' delete ' . implode(', ', array_map($this->wrapValue(...), $deletes)));
    }

    /**
     * Drop a named collection on the selected cluster.
     */
    public function compileDropNamedCollection(string $name, ?string $cluster = null): string
    {
        return 'drop named collection ' . $this->wrapValue($name) . $this->compileCluster($cluster);
    }

    /**
     * Attach detached data or copy a partition from another table.
     */
    public function compileAttachPartition(string $table, mixed $partition, ?string $from = null, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'attach', $partition, $cluster)
            . ($from === null ? '' : ' from ' . $this->wrapTable($from));
    }

    /**
     * Detach a partition without deleting its files.
     */
    public function compileDetachPartition(string $table, mixed $partition, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'detach', $partition, $cluster);
    }

    /**
     * Remove a partition from a table.
     */
    public function compileDropPartition(string $table, mixed $partition, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'drop', $partition, $cluster);
    }

    /**
     * Replace a partition with the corresponding data from another table.
     */
    public function compileReplacePartition(string $table, mixed $partition, string $from, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'replace', $partition, $cluster) . ' from ' . $this->wrapTable($from);
    }

    /**
     * Move a partition to another table without copying it.
     */
    public function compileMovePartitionToTable(string $table, mixed $partition, string $to, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'move', $partition, $cluster) . ' to table ' . $this->wrapTable($to);
    }

    /**
     * Move a partition to a configured disk or volume.
     *
     * @param 'disk'|'volume' $kind
     */
    public function compileMovePartitionToStorage(string $table, mixed $partition, string $kind, string $name, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'move', $partition, $cluster) . ' to ' . $kind . ' ' . $this->escape($name);
    }

    /**
     * Fetch a replicated partition into the detached directory.
     */
    public function compileFetchPartition(string $table, mixed $partition, string $from, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'fetch', $partition, $cluster) . ' from ' . $this->escape($from);
    }

    /**
     * Create a native partition backup with an optional caller-supplied name.
     */
    public function compileFreezePartition(string $table, mixed $partition, ?string $name = null, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'freeze', $partition, $cluster)
            . ($name === null ? '' : ' with name ' . $this->escape($name));
    }

    /**
     * Remove a partition from a named native backup.
     */
    public function compileUnfreezePartition(string $table, mixed $partition, string $name, ?string $cluster = null): string
    {
        return $this->compilePartitionCommand($table, 'unfreeze', $partition, $cluster) . ' with name ' . $this->escape($name);
    }

    /**
     * Compile the shared ALTER prefix without interpolating partition values.
     */
    protected function compilePartitionCommand(string $table, string $command, mixed $partition, ?string $cluster): string
    {
        return 'alter table ' . $this->wrapTable($table) . $this->compileCluster($cluster)
            . ' ' . $command . ' partition ' . $this->compilePartition($partition);
    }

    /**
     * Change a table's sorting key or leave its inline create clause to compileCreate().
     *
     * @param Fluent<string, *> $command
     */
    public function compileOrderBy(Blueprint $blueprint, Fluent $command): ?string
    {
        if ($blueprint->creating()) {
            return null;
        }

        $keys = $this->keyColumns($command['columns']);

        return 'alter table ' . $this->tableWithCluster($blueprint) . ' modify order by '
            . ($keys === [] ? 'tuple()' : '(' . implode(', ', $keys) . ')');
    }

    /**
     * Keep partition keys within a new table definition.
     *
     * @param Fluent<string, *> $command
     */
    public function compilePartitionBy(Blueprint $blueprint, Fluent $command): null
    {
        if (! $blueprint->creating()) {
            throw new LogicException('ClickHouse does not change an existing table partition key.');
        }

        return null;
    }

    /**
     * Change the sampling key or leave its inline clause to compileCreate().
     *
     * @param Fluent<string, *> $command
     */
    public function compileSampleBy(Blueprint $blueprint, Fluent $command): ?string
    {
        return $blueprint->creating() ? null : 'alter table ' . $this->tableWithCluster($blueprint) . ' modify sample by ' . $this->getValue($command['expression']);
    }

    /**
     * Keep the primary key within the create statement.
     *
     * @param Fluent<string, *> $command
     */
    public function compilePrimary(Blueprint $blueprint, Fluent $command): null
    {
        if (! $blueprint->creating()) {
            throw new LogicException('ClickHouse does not alter an existing primary key.');
        }

        return null;
    }

    /**
     * Add an index separately only when the table already exists.
     *
     * @param Fluent<string, *> $command
     */
    public function compileSkipIndex(Blueprint $blueprint, Fluent $command): ?string
    {
        return $blueprint->creating() ? null : 'alter table ' . $this->tableWithCluster($blueprint) . ' add ' . $this->skipIndexDefinition($command);
    }

    /**
     * Remove a data-skipping index and its stored data.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropSkipIndex(Blueprint $blueprint, Fluent $command): string
    {
        return 'alter table ' . $this->tableWithCluster($blueprint) . ' drop index ' . $this->wrapValue($command['index']);
    }

    /**
     * Compile a projection's storage ordering without changing its source query.
     */
    public function compileProjectionQuery(QueryBuilder $query): string
    {
        $query = clone $query;
        $query->applyBeforeQueryCallbacks();

        if (! $query->getQueryOptions()->isEmpty()) {
            throw new InvalidArgumentException('Request options belong to the schema operation, not a projection query.');
        }

        if ($query->interpolations !== null || $query->unionInterpolations !== null) {
            throw new LogicException('ClickHouse projections do not support ordering with fill or interpolation.');
        }

        foreach ($query->orders ?? [] as $index => $order) {
            if (array_key_exists('fill', $order)) {
                throw new LogicException('ClickHouse projections do not support ordering with fill or interpolation.');
            }

            if (($order['direction'] ?? null) === 'desc') {
                throw new LogicException('ClickHouse projections do not support descending sorting keys.');
            }

            // Projection keys are storage expressions: the ordinary query's ASC is not valid syntax.
            if (($order['direction'] ?? null) === 'asc') {
                $query->orders[$index] = ['sql' => $query->getGrammar()->wrap($order['column'])];
            }
        }

        return $query->toRawSql();
    }

    /**
     * Add a projection separately only when the table already exists.
     *
     * @param Fluent<string, *> $command
     */
    public function compileProjection(Blueprint $blueprint, Fluent $command): ?string
    {
        return $blueprint->creating() ? null : 'alter table ' . $this->tableWithCluster($blueprint) . ' add ' . $this->projectionDefinition($command);
    }

    /**
     * Remove a projection and its stored data.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropProjection(Blueprint $blueprint, Fluent $command): string
    {
        return 'alter table ' . $this->tableWithCluster($blueprint) . ' drop projection ' . $this->wrapValue($command['projection']);
    }

    /**
     * Compile the body captured when a projection was attached to its Blueprint.
     *
     * @param Fluent<string, *> $command
     */
    protected function projectionDefinition(Fluent $command): string
    {
        return 'projection ' . $this->wrapValue($command['projection']) . ' (' . $command['query'] . ')';
    }

    /**
     * Compile an index or projection rewrite while keeping partition values bound.
     *
     * @param 'clear index'|'clear projection'|'materialize index'|'materialize projection' $operation
     */
    public function compileMaintenance(string $table, string $operation, string $name, mixed $partition = null, ?string $cluster = null): string
    {
        return 'alter table ' . $this->wrapTable($table) . $this->compileCluster($cluster)
            . ' ' . $operation . ' ' . $this->wrapValue($name)
            . ($partition === null ? '' : ' in partition ' . $this->compilePartition($partition));
    }

    /**
     * Set a table TTL separately only when the table already exists.
     *
     * @param Fluent<string, *> $command
     */
    public function compileTtl(Blueprint $blueprint, Fluent $command): ?string
    {
        return $blueprint->creating() ? null : 'alter table ' . $this->tableWithCluster($blueprint) . ' modify ttl ' . $this->getValue($command['expression']);
    }

    /**
     * Set engine settings separately only when the table already exists.
     *
     * @param Fluent<string, *> $command
     */
    public function compileSettings(Blueprint $blueprint, Fluent $command): ?string
    {
        return $blueprint->creating() || $command['settings'] === [] ? null
            : 'alter table ' . $this->tableWithCluster($blueprint) . ' modify setting ' . $this->settingAssignments($command['settings']);
    }

    /**
     * Set a table comment separately only when the table already exists.
     *
     * @param Fluent<string, *> $command
     */
    public function compileTableComment(Blueprint $blueprint, Fluent $command): ?string
    {
        return $blueprint->creating() ? null : 'alter table ' . $this->tableWithCluster($blueprint) . ' modify comment ' . $this->escape($command['comment']);
    }

    /**
     * Compile a trusted skip-index expression and its explicit granularity.
     *
     * @param Fluent<string, *> $index
     */
    protected function skipIndexDefinition(Fluent $index): string
    {
        if (! is_int($index['granularity']) || $index['granularity'] < 1) {
            throw new InvalidArgumentException('A data-skipping index granularity must be greater than zero.');
        }

        return 'index ' . $this->wrapValue($index['index']) . ' ' . $this->getValue($index['expression'])
            . ' type ' . $index['type'] . ' granularity ' . $index['granularity'];
    }

    /**
     * Quote sorting columns while preserving explicitly supplied SQL expressions.
     *
     * @param array<Expression|string> $columns
     * @return list<string>
     */
    protected function keyColumns(array $columns): array
    {
        return array_values(array_map(
            fn ($column): string => $this->isExpression($column) ? $this->getValue($column) : $this->wrapValue($column),
            $columns,
        ));
    }

    /**
     * Compile named storage settings with native scalar literals.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    protected function settingAssignments(array $settings): string
    {
        $assignments = [];

        foreach ($settings as $name => $value) {
            $assignments[] = $this->wrapValue($name) . ' = '
                . (is_float($value) ? RequestCompiler::formatFloat($value) : $this->escape($value));
        }

        return implode(', ', $assignments);
    }

    /**
     * Quote a table followed by its schema cluster clause.
     */
    protected function tableWithCluster(BaseBlueprint $blueprint): string
    {
        return $this->wrapTable($blueprint) . $this->clusterClause($blueprint);
    }

    /**
     * Compile only the cluster captured by a native Blueprint.
     */
    protected function clusterClause(BaseBlueprint $blueprint): string
    {
        if (! $blueprint instanceof Blueprint) {
            throw new InvalidArgumentException('ClickHouse schema compilation requires a ClickHouse Blueprint.');
        }

        return $this->compileCluster($blueprint->cluster);
    }

    /**
     * Compile an optional schema cluster as one identifier.
     */
    public function compileCluster(?string $cluster): string
    {
        return $cluster === null ? '' : ' on cluster ' . $this->wrapValue($cluster);
    }

    /**
     * Create a database on the selected schema cluster.
     */
    public function compileCreateDatabase(string $name, ?string $cluster = null): string
    {
        return parent::compileCreateDatabase($name) . $this->compileCluster($cluster);
    }

    /**
     * Compile a database drop that waits for its objects to be removed.
     */
    public function compileDropDatabaseIfExists(string $name, ?string $cluster = null): string
    {
        return parent::compileDropDatabaseIfExists($name) . $this->compileCluster($cluster) . ' sync';
    }

    /**
     * Determine whether a table exists without including views or dictionaries.
     */
    public function compileTableExists(?string $schema, string $table): string
    {
        return 'select count() > 0 as `exists` from system.tables where database = '
            . ($schema === null ? 'currentDatabase()' : $this->escape($schema))
            . ' and name = ' . $this->escape($table)
            . " and engine not in ('View', 'MaterializedView', 'Dictionary')";
    }

    /**
     * List user databases through the framework's schema surface.
     */
    public function compileSchemas(): string
    {
        return 'select name, name = currentDatabase() as `default` from system.databases where '
            . $this->compileSchemaWhereClause(null, 'name') . ' order by name';
    }

    /**
     * List native tables without parsing their stored definitions.
     */
    public function compileTables(string|array|null $schema): string
    {
        return 'select name, database as schema, total_bytes as size, comment, engine from system.tables where '
            . $this->compileSchemaWhereClause($schema, 'database')
            . " and not is_temporary and engine not in ('View', 'MaterializedView', 'Dictionary') order by database, name";
    }

    /**
     * Read exact selected identities and their storage ownership for a bulk reset.
     */
    public function compileTruncationTables(): string
    {
        return 'select database, name, engine, has_own_data, total_rows from system.tables '
            . "where not is_temporary and concat(database, '.', name) in ?";
    }

    /**
     * List ordinary and materialized view bodies.
     */
    public function compileViews(string|array|null $schema): string
    {
        return 'select name, database as schema, as_select as definition from system.tables where '
            . $this->compileSchemaWhereClause($schema, 'database')
            . " and not is_temporary and engine in ('View', 'MaterializedView') order by database, name";
    }

    /**
     * Read the configured database's canonical definitions and native dependencies together.
     */
    public function compileSchemaObjects(string $database): string
    {
        return 'select database, name, engine, create_table_query, parseQueryToJSON(create_table_query) as definition, '
            . 'loading_dependencies_database, loading_dependencies_table, dependencies_database, dependencies_table, '
            . 'target_database, target_table from system.tables where database = ' . $this->escape($database)
            . ' and not is_temporary order by name';
    }

    /**
     * Find clusters with a replica on the selected server.
     */
    public function compileLocalClusters(): string
    {
        return 'select distinct cluster from system.clusters where is_local order by cluster';
    }

    /**
     * Require the server-wide prerequisite before reading potentially redacted DDL.
     */
    public function compileSchemaSecretSetting(): string
    {
        return "select getServerSetting('display_secrets_in_show_and_select')";
    }

    /**
     * Check the effective privilege without expanding roles in application code.
     */
    public function compileSchemaSecretPrivilege(): string
    {
        return 'check grant displaySecretsInShowAndSelect on *.*';
    }

    /**
     * Parse uploaded dictionary source SQL in one ordered request.
     */
    public function compileParseSchemaDefinitions(): string
    {
        return 'select position, parseQueryToJSON(sql) as definition from _schema_definitions order by position';
    }

    /**
     * Render uploaded AST definitions without placing their JSON in the request URL.
     */
    public function compileFormatSchemaDefinitions(): string
    {
        return 'select position, formatQueryFromJSON(definition) as sql from _schema_definitions order by position';
    }

    /**
     * Serialize migration records into the database-neutral schema file.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function compileSchemaMigrationInsert(string $databaseMarker, string $table, array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $columns = array_keys($rows[0]);
        $values = array_map(fn (array $row): string => '(' . implode(', ', array_map(
            fn (string $column): string => $this->getDefaultValue($row[$column]),
            $columns,
        )) . ')', $rows);

        return 'insert into ' . $databaseMarker . '.' . $this->wrapValue($table)
            . ' (' . implode(', ', array_map($this->wrapValue(...), $columns)) . ') values ' . implode(', ', $values);
    }

    /**
     * Drop an exact metadata identity without applying application table prefixes.
     */
    public function compileDropSchemaObject(string $database, string $name, string $engine, ?string $cluster): string
    {
        return 'drop ' . ($engine === 'Dictionary' ? 'dictionary' : 'table') . ' if exists '
            . $this->wrapValue($database) . '.' . $this->wrapValue($name)
            . $this->compileCluster($cluster) . ($engine === 'Dictionary' ? '' : ' sync');
    }

    /**
     * Preserve explicit schema filters while excluding system databases by default.
     *
     * @param null|array<array-key, string>|string $schema
     */
    protected function compileSchemaWhereClause(string|array|null $schema, string $column): string
    {
        return $schema === null || $schema === []
            ? $column . " not in ('system', 'INFORMATION_SCHEMA', 'information_schema')"
            : $column . ' in (' . implode(', ', array_map($this->escape(...), (array) $schema)) . ')';
    }

    /**
     * Read native column declarations in their stored order.
     */
    public function compileColumns(?string $schema, string $table): string
    {
        return 'select name, type, default_kind, default_expression, comment from system.columns where database = '
            . ($schema === null ? 'currentDatabase()' : $this->escape($schema))
            . ' and table = ' . $this->escape($table) . ' order by position';
    }

    /**
     * Describe the qualified table's declared columns and native modifiers.
     */
    public function compileDescribeColumns(string $table): string
    {
        return 'describe table ' . $this->wrapTable($table);
    }

    /**
     * Inspect retained mutations with bound database, table, and optional mutation identity.
     */
    public function compileMutations(bool $single = false): string
    {
        return 'select mutation_id, database, table, command, create_time, finish_time, parts_to_do, is_done, is_killed, '
            . 'latest_failed_part, latest_fail_time, latest_fail_reason, latest_fail_error_code_name '
            . 'from system.mutations where database = ? and table = ?'
            . ($single ? ' and mutation_id = ? limit 1' : '');
    }

    /**
     * Cancel only the mutation identified by the three bound values.
     */
    public function compileKillMutation(): string
    {
        return 'kill mutation where database = ? and table = ? and mutation_id = ?';
    }

    /**
     * Report native key positions without claiming uniqueness.
     */
    public function compileIndexes(?string $schema, string $table): string
    {
        $database = $schema === null ? 'currentDatabase()' : $this->escape($schema);
        $table = $this->escape($table);

        // Qualify the source name so the selected 'primary' alias cannot replace the table filter.
        return "select * from (select 'primary' as name, " . $this->compileIndexExpressions("if(empty(primary_key), '0', primary_key)")
            . " as key_columns, if(empty(sorting_key), NULL, 'sparse') as type, true as primary from system.tables where database = "
            . $database . ' and system.tables.name = ' . $table . ' and not empty(primary_key)'
            . ' union all select name, ' . $this->compileIndexExpressions('expr')
            . ' as key_columns, type, false as primary from system.data_skipping_indices where database = '
            . $database . ' and table = ' . $table . ') order by primary desc, name';
    }

    /**
     * Preserve plain names and expression positions using the native parser.
     */
    protected function compileIndexExpressions(string $expression): string
    {
        return "arrayMap(node -> if(JSONExtractString(node, 'type') = 'Identifier', "
            . "JSONExtractString(node, 'name'), NULL), "
            . "JSONExtractArrayRaw(parseQueryToJSON(concat('SELECT ', " . $expression
            . ")), 'list_of_selects', 'children', 1, 'select', 'children'))";
    }

    /**
     * Read one canonical table definition and its native storage metadata.
     */
    public function compileDescribeTable(string $schema, string $table): string
    {
        return 'with parseQueryToJSON(create_table_query) as definition select database, name, engine, engine_full, '
            . 'sorting_key, primary_key, partition_key, sampling_key, unique_key, create_table_query, comment, storage_policy, '
            . 'total_rows, total_bytes, total_bytes_uncompressed, '
            . "formatQueryFromJSON(nullIf(JSONExtractRaw(definition, 'storage', 'ttl_table'), '')) as ttl, "
            . "nullIf(JSONExtractRaw(definition, 'storage', 'settings', 'changes'), '') as settings "
            . 'from system.tables where database = ' . $this->escape($schema) . ' and name = ' . $this->escape($table);
    }

    /**
     * Read skipping-index definitions and exact stored byte counters.
     */
    public function compileSkipIndexes(string $schema, string $table): string
    {
        return 'select name, type, type_full, expr, creation, granularity, data_compressed_bytes, data_uncompressed_bytes, marks_bytes '
            . 'from system.data_skipping_indices where database = ' . $this->escape($schema)
            . ' and table = ' . $this->escape($table) . ' order by name';
    }

    /**
     * Read projection definitions without inspecting their stored parts.
     */
    public function compileProjections(string $schema, string $table): string
    {
        return 'select name, type, sorting_key, query, settings from system.projections where database = '
            . $this->escape($schema) . ' and table = ' . $this->escape($table) . ' order by name';
    }

    /**
     * Observe dictionary state without loading it or requesting hidden credentials.
     *
     * @param null|array<array-key, string>|string $schema
     */
    public function compileDictionaries(string|array|null $schema): string
    {
        return 'select database, name, uuid, status, type, `key.names` as key_names, `key.types` as key_types, '
            . '`attribute.names` as attribute_names, `attribute.types` as attribute_types, source, '
            . 'lifetime_min, lifetime_max, bytes_allocated, hierarchical_index_bytes_allocated, query_count, '
            . 'hit_rate, found_rate, element_count, load_factor, loading_start_time, last_successful_update_time, '
            . 'error_count, loading_duration, last_exception, comment from system.dictionaries where '
            . $this->compileSchemaWhereClause($schema, 'database') . ' order by database, name';
    }

    /**
     * Compile a native column without interpreting dots in its name as table qualification.
     */
    protected function getColumn(BaseBlueprint $blueprint, Fluent $column): string
    {
        foreach (['autoIncrement', 'from', 'startingValue', 'charset', 'collation', 'invisible', 'generatedAs', 'always', 'persisted', 'useCurrentOnUpdate', 'instant', 'lock'] as $modifier) {
            if ($column[$modifier] !== null && $column[$modifier] !== false) {
                throw new LogicException("ClickHouse does not support the [{$modifier}] column modifier.");
            }
        }

        $sql = $this->wrapValue($column['name']) . ' ' . $this->getColumnType($column);
        $defaults = [];
        $attributes = $column->getAttributes();

        if (array_key_exists('default', $attributes)) {
            $defaults[] = ' default ' . $this->getDefaultValue($attributes['default']);
        }

        if ($column['useCurrent']) {
            $defaults[] = ' default now()';
        }

        foreach (['storedAs' => 'materialized', 'virtualAs' => 'alias', 'ephemeral' => 'ephemeral'] as $attribute => $keyword) {
            if (isset($attributes[$attribute]) || ($attribute === 'ephemeral' && array_key_exists($attribute, $attributes))) {
                $expression = $attributes[$attribute];
                $defaults[] = ' ' . $keyword . ($expression === null ? '' : ' ' . $this->getValue($expression));
            }
        }

        if (count($defaults) > 1) {
            throw new InvalidArgumentException('A ClickHouse column may have only one default, materialized, alias, or ephemeral expression.');
        }

        $sql .= implode('', $defaults);

        if ($column['comment'] !== null) {
            $sql .= ' comment ' . $this->escape($column['comment']);
        }

        if ($column['codec'] !== null) {
            if ($column['codec'] === []) {
                throw new InvalidArgumentException('A column codec chain must not be empty.');
            }

            $sql .= ' codec(' . implode(', ', $column['codec']) . ')';
        }

        if ($column['ttl'] !== null) {
            $sql .= ' ttl ' . $this->getValue($column['ttl']);
        }

        if ($column['first'] && $column['after'] !== null) {
            throw new InvalidArgumentException('A column cannot be both first and after another column.');
        }

        if (! $blueprint->creating()) {
            $sql .= $column['first'] ? ' first' : '';
            $sql .= $column['after'] !== null ? ' after ' . $this->wrapValue($column['after']) : '';
        }

        return $sql;
    }

    /**
     * Apply type modifiers while preserving the native wrapper order.
     *
     * @param Fluent<string, *> $column
     */
    protected function getColumnType(Fluent $column): Type
    {
        $type = match ($column['type']) {
            'native' => $column['nativeType'],
            'raw' => Type::raw($column['definition']),
            default => Type::parse($this->getType($column)),
        };
        $nullable = (bool) $column['nullable'];
        $lowCardinality = (bool) $column['lowCardinality'];

        while (in_array($type->name, ['Nullable', 'LowCardinality'], true) && ($type->arguments[0] ?? null) instanceof Type) {
            $nullable = $nullable || $type->name === 'Nullable';
            $lowCardinality = $lowCardinality || $type->name === 'LowCardinality';
            $type = $type->arguments[0];
        }

        if ($column['unsigned']) {
            if (! preg_match('/^U?Int(8|16|32|64|128|256)$/D', $type->name) || $type->arguments !== []) {
                throw new LogicException('The unsigned modifier requires a ClickHouse integer type.');
            }

            $type = Type::parse('U' . ltrim($type->name, 'U'));
        }

        if ($nullable) {
            $type = Type::nullable($type);
        }

        return $lowCardinality ? Type::lowCardinality($type) : $type;
    }

    /**
     * Render scalar and composite defaults through the shared query literal renderer.
     */
    protected function getDefaultValue(mixed $value): string
    {
        return $this->isExpression($value)
            ? $this->getValue($value)
            : $this->connection->getQueryGrammar()->substituteBindingsIntoRawSql('?', [$value]);
    }

    /**
     * Number Laravel enum labels consecutively using the smallest supported enum.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeEnum(Fluent $column): string
    {
        $allowed = $column['allowed'];

        if ($allowed === [] || count($allowed) > 32767 || count(array_unique($allowed, SORT_STRING)) !== count($allowed)) {
            throw new InvalidArgumentException('A ClickHouse enum requires between 1 and 32767 distinct labels.');
        }

        $values = array_combine($allowed, range(1, count($allowed)));

        return (string) (count($values) <= 127 ? Type::enum8($values) : Type::enum16($values));
    }

    /**
     * Compile the char column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeChar(Fluent $column): string
    {
        return (string) Type::fixedString($column['length']);
    }

    /**
     * Compile the string column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeString(Fluent $column): string
    {
        return (string) Type::string();
    }

    /**
     * Compile the tinyText column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTinyText(Fluent $column): string
    {
        return (string) Type::string();
    }

    /**
     * Compile the text column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeText(Fluent $column): string
    {
        return (string) Type::string();
    }

    /**
     * Compile the mediumText column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumText(Fluent $column): string
    {
        return (string) Type::string();
    }

    /**
     * Compile the longText column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeLongText(Fluent $column): string
    {
        return (string) Type::string();
    }

    /**
     * Compile the tinyInteger column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTinyInteger(Fluent $column): string
    {
        return (string) Type::int8();
    }

    /**
     * Compile the smallInteger column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeSmallInteger(Fluent $column): string
    {
        return (string) Type::int16();
    }

    /**
     * Compile the mediumInteger column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumInteger(Fluent $column): string
    {
        return (string) Type::int32();
    }

    /**
     * Compile the integer column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeInteger(Fluent $column): string
    {
        return (string) Type::int32();
    }

    /**
     * Compile the bigInteger column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBigInteger(Fluent $column): string
    {
        return (string) Type::int64();
    }

    /**
     * Compile the float column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeFloat(Fluent $column): string
    {
        return (string) ($column['precision'] <= 24 ? Type::float32() : Type::float64());
    }

    /**
     * Compile the double column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDouble(Fluent $column): string
    {
        return (string) Type::float64();
    }

    /**
     * Compile the decimal column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDecimal(Fluent $column): string
    {
        return (string) Type::decimal($column['total'], $column['places']);
    }

    /**
     * Compile the boolean column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBoolean(Fluent $column): string
    {
        return (string) Type::bool();
    }

    /**
     * Compile the json column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeJson(Fluent $column): string
    {
        return (string) Type::json();
    }

    /**
     * Compile the jsonb column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeJsonb(Fluent $column): string
    {
        return (string) Type::json();
    }

    /**
     * Compile the date column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDate(Fluent $column): string
    {
        return (string) Type::date();
    }

    /**
     * Compile the dateTime column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDateTime(Fluent $column): string
    {
        return (string) ($column['precision'] ? Type::dateTime64($column['precision']) : Type::dateTime());
    }

    /**
     * Compile the dateTimeTz column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDateTimeTz(Fluent $column): string
    {
        return (string) ($column['precision']
            ? Type::dateTime64($column['precision'], $this->connection->getConfig('timezone'))
            : Type::dateTime($this->connection->getConfig('timezone')));
    }

    /**
     * Compile the timestamp column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimestamp(Fluent $column): string
    {
        return (string) ($column['precision'] ? Type::dateTime64($column['precision']) : Type::dateTime());
    }

    /**
     * Compile the timestampTz column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimestampTz(Fluent $column): string
    {
        return (string) ($column['precision']
            ? Type::dateTime64($column['precision'], $this->connection->getConfig('timezone'))
            : Type::dateTime($this->connection->getConfig('timezone')));
    }

    /**
     * Compile the time column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTime(Fluent $column): string
    {
        return (string) ($column['precision'] ? Type::time64($column['precision']) : Type::time());
    }

    /**
     * Compile the year column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeYear(Fluent $column): string
    {
        return (string) Type::uint16();
    }

    /**
     * Compile the binary column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBinary(Fluent $column): string
    {
        return (string) ($column['fixed'] ? Type::fixedString($column['length']) : Type::string());
    }

    /**
     * Compile the uuid column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeUuid(Fluent $column): string
    {
        return (string) Type::uuid();
    }

    /**
     * Compile the ulid column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeUlid(Fluent $column): string
    {
        return (string) Type::fixedString($column['length']);
    }

    /**
     * Compile the ipAddress column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeIpAddress(Fluent $column): string
    {
        return (string) Type::ipv6();
    }

    /**
     * Compile the macAddress column type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMacAddress(Fluent $column): string
    {
        return (string) Type::fixedString(17);
    }

    /**
     * Quote one identifier component.
     */
    protected function wrapValue(string $value): string
    {
        if ($value !== '*') {
            return '`' . str_replace(['\\', '`'], ['\\\\', '``'], $value) . '`';
        }

        return $value;
    }
}
