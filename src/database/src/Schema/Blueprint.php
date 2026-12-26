<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use BadMethodCallException;
use Closure;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\Connection;
use Hypervel\Database\Eloquent\Concerns\HasUlids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Schema\Grammars\Grammar;
use Hypervel\Database\Schema\Grammars\MariaDbGrammar;
use Hypervel\Database\Schema\Grammars\MySqlGrammar;
use Hypervel\Database\Schema\Grammars\SQLiteGrammar;
use Hypervel\Support\Collection;
use Hypervel\Support\Fluent;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use UnitEnum;

use function array_filter;
use function array_find_key;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function method_exists;
use function spl_object_id;
use function str_replace;
use function strrpos;
use function strtolower;
use function substr_replace;
use function ucfirst;

/**
 * @template TColumnDefinition of ColumnDefinition = ColumnDefinition
 */
class Blueprint
{
    use Macroable;

    private const array FOREIGN_KEY_TARGET_COMMANDS = ['primary', 'unique', 'index'];

    /**
     * The database connection instance.
     */
    protected Connection $connection;

    /**
     * The schema grammar instance.
     */
    protected Grammar $grammar;

    /**
     * The table the blueprint describes.
     */
    protected string $table;

    /**
     * The columns that should be added to the table.
     *
     * @var list<ColumnDefinition>
     */
    protected array $columns = [];

    /**
     * The commands that should be run for the table.
     *
     * @var list<Fluent<string, mixed>>
     */
    protected array $commands = [];

    /**
     * The storage engine that should be used for the table.
     */
    public ?string $engine = null;

    /**
     * The default character set that should be used for the table.
     */
    public ?string $charset = null;

    /**
     * The collation that should be used for the table.
     */
    public ?string $collation = null;

    /**
     * Whether to make the table temporary.
     */
    public bool $temporary = false;

    /**
     * The columns that should range-partition the table (PostgreSQL only).
     *
     * @var null|list<string>
     */
    public ?array $rangePartitionColumns = null;

    /**
     * The column to add new columns after.
     */
    public ?string $after = null;

    /**
     * The blueprint state instance.
     */
    protected ?BlueprintState $state = null;

    /**
     * Create a new schema blueprint.
     *
     * @param null|(Closure(self): void) $callback
     */
    public function __construct(Connection $connection, string $table, ?Closure $callback = null)
    {
        $this->connection = $connection;
        // @phpstan-ignore assign.propertyType (the connection's schema builder sets the grammar first)
        $this->grammar = $connection->getSchemaGrammar();
        $this->table = $table;

        if (! is_null($callback)) {
            $callback($this);
        }
    }

    /**
     * Execute the blueprint against the database.
     */
    public function build(): void
    {
        $this->connection->getSchemaBuilder()->executeBlueprint($this);
    }

    /**
     * Get the raw SQL statements for the blueprint.
     *
     * @return list<string>
     */
    public function toSql(): array
    {
        $this->addImpliedCommands();

        $statements = [];

        // Each type of command has a corresponding compiler function on the schema
        // grammar which is used to build the necessary SQL statements to build
        // the blueprint element, so we'll just call that compilers function.
        $this->ensureCommandsAreValid();

        foreach ($this->commands as $command) {
            if ($command->shouldBeSkipped) {
                continue;
            }

            $method = 'compile' . ucfirst($command->name);

            if (method_exists($this->grammar, $method) || $this->grammar::hasMacro($method)) {
                if ($this->hasState()) {
                    $this->state->update($command);
                }

                foreach ((array) $this->grammar->{$method}($this, $command) as $statement) {
                    $statements[] = $statement;
                }
            }
        }

        return $statements;
    }

    /**
     * Ensure the commands on the blueprint are valid for the connection type.
     *
     * @throws BadMethodCallException
     */
    protected function ensureCommandsAreValid(): void
    {
    }

    // REMOVED: Laravel's deprecated commandsNamed() helper is omitted;
    // filter getCommands() when command inspection is needed.

    /**
     * Add the commands that are implied by the blueprint's state.
     */
    protected function addImpliedCommands(): void
    {
        $this->addFluentIndexes();
        $this->addFluentCommands();

        if ($this->creating()) {
            $this->placeForeignKeysAfterTheirTargets();
        } else {
            $this->commands = array_map(
                fn ($command) => $command instanceof ColumnDefinition
                    ? $this->createCommand($command->change ? 'change' : 'add', ['column' => $command])
                    : $command,
                $this->commands
            );

            $this->addAlterCommands();
        }
    }

    /**
     * Add the index commands fluently specified on columns.
     */
    protected function addFluentIndexes(): void
    {
        $generatedIndexes = [];

        // CREATE columns are not commands and cannot receive moved indexes; SQLite ALTER
        // compiles ordered state into rebuild groups instead of independent statements.
        $placeGeneratedIndexes = ! $this->creating() && ! $this->grammar instanceof SQLiteGrammar;

        foreach ($this->columns as $column) {
            foreach (['primary', 'unique', 'index', 'fulltext', 'fullText', 'spatialIndex', 'vectorIndex'] as $index) {
                // If the column is supposed to be changed to an auto increment column and
                // the specified index is primary, there is no need to add a command on
                // MySQL, as it will be handled during the column definition instead.
                if ($index === 'primary' && $column->autoIncrement && $column->change && $this->grammar instanceof MySqlGrammar) {
                    continue 2;
                }

                // If the index has been specified on the given column, but is simply equal
                // to "true" (boolean), no name has been specified for this index so the
                // index method can be called without a name and it will generate one.
                if ($column->{$index} === true) {
                    $indexMethod = $index === 'index' && $column->type === 'vector'
                        ? 'vectorIndex'
                        : $index;

                    /** @var IndexDefinition $command */
                    $command = $this->{$indexMethod}($column->name);

                    if ($placeGeneratedIndexes && in_array($command->name, self::FOREIGN_KEY_TARGET_COMMANDS, true)) {
                        $generatedIndexes[] = ['column' => $column, 'command' => $command];
                    }

                    $column->{$index} = null;

                    continue 2;
                }

                // If the index has been specified on the given column, but it equals false
                // and the column is supposed to be changed, we will call the drop index
                // method with an array of column to drop it by its conventional name.
                if ($column->{$index} === false && $column->change) {
                    $this->{'drop' . ucfirst($index)}([$column->name]);

                    $column->{$index} = null;

                    continue 2;
                }

                // If the index has been specified on the given column, and it has a string
                // value, we'll go ahead and call the index method and pass the name for
                // the index since the developer specified the explicit name for this.
                if (isset($column->{$index})) {
                    $indexMethod = $index === 'index' && $column->type === 'vector'
                        ? 'vectorIndex'
                        : $index;

                    /** @var IndexDefinition $command */
                    $command = $this->{$indexMethod}($column->name, $column->{$index});

                    if ($placeGeneratedIndexes && in_array($command->name, self::FOREIGN_KEY_TARGET_COMMANDS, true)) {
                        $generatedIndexes[] = ['column' => $column, 'command' => $command];
                    }

                    $column->{$index} = null;

                    continue 2;
                }
            }
        }

        if ($generatedIndexes !== []) {
            // Fluent indexes are created after the callback, so restore them beside their owning ALTER columns.
            $this->placeGeneratedIndexesAfterColumns($generatedIndexes);
        }
    }

    /**
     * Place generated ALTER indexes after their owning columns.
     *
     * @param list<array{column: ColumnDefinition, command: Fluent<string, mixed>}> $generatedIndexes
     */
    private function placeGeneratedIndexesAfterColumns(array $generatedIndexes): void
    {
        $indexesByColumn = [];
        $generatedIndexIds = [];

        foreach ($generatedIndexes as $generatedIndex) {
            $indexesByColumn[spl_object_id($generatedIndex['column'])][] = $generatedIndex['command'];
            $generatedIndexIds[spl_object_id($generatedIndex['command'])] = true;
        }

        $commands = [];

        foreach ($this->commands as $command) {
            if (isset($generatedIndexIds[spl_object_id($command)])) {
                continue;
            }

            $commands[] = $command;

            if ($command instanceof ColumnDefinition) {
                foreach ($indexesByColumn[spl_object_id($command)] ?? [] as $generatedIndex) {
                    $commands[] = $generatedIndex;
                }
            }
        }

        $this->commands = $commands;
    }

    /**
     * Move CREATE foreign keys after the indexes they may reference.
     *
     * Target indexes must exist before referencing foreign keys on supported server databases.
     * Moving the foreign keys, rather than the targets, keeps every other command in its written
     * order, so a command a target index depends on, such as creating an extension, still runs first.
     */
    private function placeForeignKeysAfterTheirTargets(): void
    {
        $lastTargetOffset = array_find_key(
            array_reverse($this->commands, true),
            static fn (Fluent $command): bool => in_array($command->name, self::FOREIGN_KEY_TARGET_COMMANDS, true),
        );

        if (is_null($lastTargetOffset)) {
            return;
        }

        $foreignKeys = [];
        $commands = [];

        foreach (array_slice($this->commands, 0, $lastTargetOffset + 1) as $command) {
            if ($command->name === 'foreign') {
                $foreignKeys[] = $command;
            } else {
                $commands[] = $command;
            }
        }

        $this->commands = [...$commands, ...$foreignKeys, ...array_slice($this->commands, $lastTargetOffset + 1)];
    }

    /**
     * Add the fluent commands specified on any columns.
     */
    public function addFluentCommands(): void
    {
        foreach ($this->columns as $column) {
            foreach ($this->grammar->getFluentCommands() as $commandName) {
                $this->addCommand($commandName, ['column' => $column]);
            }
        }
    }

    /**
     * Add the alter commands if whenever needed.
     */
    public function addAlterCommands(): void
    {
        if (! $this->grammar instanceof SQLiteGrammar) {
            return;
        }

        $alterCommands = $this->grammar->getAlterCommands();

        [$commands, $lastCommandWasAlter, $hasAlterCommand] = [
            [], false, false,
        ];

        foreach ($this->commands as $command) {
            if (in_array($command->name, $alterCommands, true)) {
                $hasAlterCommand = true;
                $lastCommandWasAlter = true;
            } elseif ($lastCommandWasAlter) {
                $commands[] = $this->createCommand('alter');
                $lastCommandWasAlter = false;
            }

            $commands[] = $command;
        }

        if ($lastCommandWasAlter) {
            $commands[] = $this->createCommand('alter');
        }

        if ($hasAlterCommand) {
            $this->state = new BlueprintState($this, $this->connection);
        }

        $this->commands = $commands;
    }

    /**
     * Determine if the blueprint has a create command.
     */
    public function creating(): bool
    {
        return (new Collection($this->commands))
            ->contains(fn ($command) => ! $command instanceof ColumnDefinition && $command->name === 'create');
    }

    /**
     * Indicate that the table needs to be created.
     *
     * @return Fluent<string, mixed>
     */
    public function create(): Fluent
    {
        return $this->addCommand('create');
    }

    /**
     * Specify the storage engine that should be used for the table.
     */
    public function engine(string $engine): void
    {
        $this->engine = $engine;
    }

    /**
     * Specify that the InnoDB storage engine should be used for the table (MySQL only).
     */
    public function innoDb(): void
    {
        $this->engine('InnoDB');
    }

    /**
     * Specify the character set that should be used for the table.
     */
    public function charset(string $charset): void
    {
        $this->charset = $charset;
    }

    /**
     * Specify the collation that should be used for the table.
     */
    public function collation(string $collation): void
    {
        $this->collation = $collation;
    }

    /**
     * Indicate that the table needs to be temporary.
     */
    public function temporary(): void
    {
        $this->temporary = true;
    }

    /**
     * Indicate that the table should be partitioned by ranges of the given columns (PostgreSQL only).
     *
     * @param list<string>|string $columns
     */
    public function partitionByRange(array|string $columns): void
    {
        $this->rangePartitionColumns = (array) $columns;
    }

    /**
     * Indicate that the table should be dropped.
     *
     * @return Fluent<string, mixed>
     */
    public function drop(): Fluent
    {
        return $this->addCommand('drop');
    }

    /**
     * Indicate that the table should be dropped if it exists.
     *
     * @return Fluent<string, mixed>
     */
    public function dropIfExists(): Fluent
    {
        return $this->addCommand('dropIfExists');
    }

    /**
     * Indicate that the given columns should be dropped.
     *
     * @param array<array-key, string>|string $columns
     * @return Fluent<string, mixed>
     */
    public function dropColumn(array|string $columns): Fluent
    {
        // Repeated string keys would overwrite earlier statements when merging one drop per column.
        $columns = is_array($columns) ? array_values($columns) : func_get_args();

        return $this->addCommand('dropColumn', ['columns' => $columns]);
    }

    /**
     * Indicate that the given columns should be renamed.
     *
     * @return Fluent<string, mixed>
     */
    public function renameColumn(string $from, string $to): Fluent
    {
        return $this->addCommand('renameColumn', ['from' => $from, 'to' => $to]);
    }

    /**
     * Indicate that the given primary key should be dropped.
     *
     * @param null|array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropPrimary(array|string|null $index = null): Fluent
    {
        return $this->dropIndexCommand('dropPrimary', 'primary', $index);
    }

    /**
     * Indicate that the given unique key should be dropped.
     *
     * @param array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropUnique(array|string $index): Fluent
    {
        return $this->dropIndexCommand('dropUnique', 'unique', $index);
    }

    /**
     * Indicate that the given index should be dropped.
     *
     * @param array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropIndex(array|string $index): Fluent
    {
        return $this->dropIndexCommand('dropIndex', 'index', $index);
    }

    /**
     * Indicate that the given fulltext index should be dropped.
     *
     * @param array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropFullText(array|string $index): Fluent
    {
        return $this->dropIndexCommand('dropFullText', 'fulltext', $index);
    }

    /**
     * Indicate that the given spatial index should be dropped.
     *
     * @param array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropSpatialIndex(array|string $index): Fluent
    {
        return $this->dropIndexCommand('dropSpatialIndex', 'spatialIndex', $index);
    }

    /**
     * Indicate that the given vector index should be dropped.
     *
     * @param array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropVectorIndex(array|string $index): Fluent
    {
        return $this->dropIndexCommand('dropVectorIndex', 'vectorIndex', $index);
    }

    /**
     * Indicate that the given foreign key should be dropped.
     *
     * @param array<string>|string $index
     * @return Fluent<string, mixed>
     */
    public function dropForeign(array|string $index, ?string $name = null): Fluent
    {
        if (is_string($index) && $name !== null) {
            throw new InvalidArgumentException(
                "Cannot drop foreign key [{$index}] with a second constraint name [{$name}]. Pass the foreign key columns as the first argument when specifying its name."
            );
        }

        return is_array($index) && $name !== null
            ? $this->indexCommand('dropForeign', $index, $name)
            : $this->dropIndexCommand('dropForeign', 'foreign', $index);
    }

    /**
     * Indicate that the given column and foreign key should be dropped.
     *
     * @return Fluent<string, mixed>
     */
    public function dropConstrainedForeignId(string $column): Fluent
    {
        $this->dropForeign([$column]);

        return $this->dropColumn($column);
    }

    /**
     * Indicate that the given foreign key should be dropped.
     *
     * @param class-string<Model>|Model $model
     * @return Fluent<string, mixed>
     */
    public function dropForeignIdFor(Model|string $model, ?string $column = null): Fluent
    {
        if (is_string($model)) {
            $model = new $model;
        }

        return $this->dropColumn($this->foreignColumnName($model, $column));
    }

    /**
     * Indicate that the given foreign key should be dropped.
     *
     * @param class-string<Model>|Model $model
     * @return Fluent<string, mixed>
     */
    public function dropConstrainedForeignIdFor(Model|string $model, ?string $column = null): Fluent
    {
        if (is_string($model)) {
            $model = new $model;
        }

        return $this->dropConstrainedForeignId($this->foreignColumnName($model, $column));
    }

    /**
     * Indicate that the given indexes should be renamed.
     *
     * @return Fluent<string, mixed>
     */
    public function renameIndex(string $from, string $to): Fluent
    {
        return $this->addCommand('renameIndex', ['from' => $from, 'to' => $to]);
    }

    /**
     * Indicate that the timestamp columns should be dropped.
     */
    public function dropTimestamps(): void
    {
        $this->dropColumn('created_at', 'updated_at');
    }

    /**
     * Indicate that the timestamp columns should be dropped.
     */
    public function dropTimestampsTz(): void
    {
        $this->dropTimestamps();
    }

    /**
     * Indicate that the soft delete column should be dropped.
     */
    public function dropSoftDeletes(string $column = 'deleted_at'): void
    {
        $this->dropColumn($column);
    }

    /**
     * Indicate that the soft delete column should be dropped.
     */
    public function dropSoftDeletesTz(string $column = 'deleted_at'): void
    {
        $this->dropSoftDeletes($column);
    }

    /**
     * Indicate that the remember token column should be dropped.
     */
    public function dropRememberToken(): void
    {
        $this->dropColumn('remember_token');
    }

    /**
     * Indicate that the polymorphic columns should be dropped.
     */
    public function dropMorphs(string $name, ?string $indexName = null): void
    {
        $this->dropIndex(
            $indexName === null || $indexName === ''
                ? $this->createIndexName('index', ["{$name}_type", "{$name}_id"])
                : $indexName
        );

        $this->dropColumn("{$name}_type", "{$name}_id");
    }

    /**
     * Rename the table to a given name.
     *
     * @return Fluent<string, mixed>
     */
    public function rename(string $to): Fluent
    {
        return $this->addCommand('rename', ['to' => $to]);
    }

    /**
     * Specify the primary key(s) for the table.
     *
     * @param array<ExpressionContract|string>|string $columns
     */
    public function primary(array|string $columns, ?string $name = null, ?string $algorithm = null): IndexDefinition
    {
        return $this->indexCommand('primary', $columns, $name, $algorithm);
    }

    /**
     * Specify a unique index for the table.
     *
     * @param array<ExpressionContract|string>|string $columns
     */
    public function unique(array|string $columns, ?string $name = null, ?string $algorithm = null): IndexDefinition
    {
        return $this->indexCommand('unique', $columns, $name, $algorithm);
    }

    /**
     * Specify an index for the table.
     *
     * @param array<ExpressionContract|string>|string $columns
     */
    public function index(array|string $columns, ?string $name = null, ?string $algorithm = null): IndexDefinition
    {
        return $this->indexCommand('index', $columns, $name, $algorithm);
    }

    /**
     * Specify a fulltext index for the table.
     *
     * @param array<ExpressionContract|string>|string $columns
     */
    public function fullText(array|string $columns, ?string $name = null, ?string $algorithm = null): IndexDefinition
    {
        return $this->indexCommand('fulltext', $columns, $name, $algorithm);
    }

    /**
     * Specify a spatial index for the table.
     *
     * @param array<ExpressionContract|string>|string $columns
     */
    public function spatialIndex(array|string $columns, ?string $name = null, ?string $operatorClass = null): IndexDefinition
    {
        return $this->indexCommand('spatialIndex', $columns, $name, null, $operatorClass);
    }

    /**
     * Specify a vector index for the table.
     */
    public function vectorIndex(string $column, ?string $name = null): IndexDefinition
    {
        [$algorithm, $operatorClass] = $this->grammar instanceof MariaDbGrammar
            ? [null, 'M=6 DISTANCE=cosine']
            : ['hnsw', 'vector_cosine_ops'];

        return $this->indexCommand('vectorIndex', $column, $name, $algorithm, $operatorClass);
    }

    /**
     * Specify a raw index for the table.
     */
    public function rawIndex(string $expression, string $name): IndexDefinition
    {
        return $this->index([new Expression($expression)], $name);
    }

    /**
     * Specify a foreign key for the table.
     *
     * @param array<string>|string $columns
     */
    public function foreign(array|string $columns, ?string $name = null): ForeignKeyDefinition
    {
        // Reuse the index command to assemble the conventional name and attributes
        // before replacing it with the foreign-key definition.
        $command = new ForeignKeyDefinition(
            $this->indexCommand('foreign', $columns, $name)->getAttributes()
        );

        // @phpstan-ignore assign.propertyType (this replaces the index command just appended)
        $this->commands[count($this->commands) - 1] = $command;

        return $command;
    }

    /**
     * Create a new auto-incrementing big integer column on the table (MySQL/MariaDB: 8-byte, 0 to 18,446,744,073,709,551,615).
     *
     * @return TColumnDefinition
     */
    public function id(string $column = 'id'): ColumnDefinition
    {
        return $this->bigIncrements($column);
    }

    /**
     * Create a new auto-incrementing integer column on the table (MySQL/MariaDB: 4-byte, 0 to 4,294,967,295).
     *
     * @return TColumnDefinition
     */
    public function increments(string $column): ColumnDefinition
    {
        return $this->unsignedInteger($column, true);
    }

    /**
     * Create a new auto-incrementing integer column on the table (MySQL/MariaDB: 4-byte, 0 to 4,294,967,295).
     *
     * @return TColumnDefinition
     */
    public function integerIncrements(string $column): ColumnDefinition
    {
        return $this->unsignedInteger($column, true);
    }

    /**
     * Create a new auto-incrementing tiny integer column on the table (MySQL/MariaDB: 1-byte, 0 to 255).
     *
     * @return TColumnDefinition
     */
    public function tinyIncrements(string $column): ColumnDefinition
    {
        return $this->unsignedTinyInteger($column, true);
    }

    /**
     * Create a new auto-incrementing small integer column on the table (MySQL/MariaDB: 2-byte, 0 to 65,535).
     *
     * @return TColumnDefinition
     */
    public function smallIncrements(string $column): ColumnDefinition
    {
        return $this->unsignedSmallInteger($column, true);
    }

    /**
     * Create a new auto-incrementing medium integer column on the table (MySQL/MariaDB: 3-byte, 0 to 16,777,215).
     *
     * @return TColumnDefinition
     */
    public function mediumIncrements(string $column): ColumnDefinition
    {
        return $this->unsignedMediumInteger($column, true);
    }

    /**
     * Create a new auto-incrementing big integer column on the table (MySQL/MariaDB: 8-byte, 0 to 18,446,744,073,709,551,615).
     *
     * @return TColumnDefinition
     */
    public function bigIncrements(string $column): ColumnDefinition
    {
        return $this->unsignedBigInteger($column, true);
    }

    /**
     * Create a new char column on the table.
     *
     * @return TColumnDefinition
     */
    public function char(string $column, ?int $length = null): ColumnDefinition
    {
        $length ??= Builder::$defaultStringLength;

        return $this->addColumn('char', $column, ['length' => $length]);
    }

    /**
     * Create a new string column on the table.
     *
     * @return TColumnDefinition
     */
    public function string(string $column, ?int $length = null): ColumnDefinition
    {
        $length = $length ?: Builder::$defaultStringLength;

        return $this->addColumn('string', $column, ['length' => $length]);
    }

    /**
     * Create a new tiny text column on the table (up to 255 bytes on MySQL/MariaDB).
     *
     * @return TColumnDefinition
     */
    public function tinyText(string $column): ColumnDefinition
    {
        return $this->addColumn('tinyText', $column);
    }

    /**
     * Create a new text column on the table (up to 65,535 bytes on MySQL/MariaDB).
     *
     * @return TColumnDefinition
     */
    public function text(string $column): ColumnDefinition
    {
        return $this->addColumn('text', $column);
    }

    /**
     * Create a new medium text column on the table (up to 16,777,215 bytes on MySQL/MariaDB).
     *
     * @return TColumnDefinition
     */
    public function mediumText(string $column): ColumnDefinition
    {
        return $this->addColumn('mediumText', $column);
    }

    /**
     * Create a new long text column on the table (up to 4,294,967,295 bytes on MySQL/MariaDB).
     *
     * @return TColumnDefinition
     */
    public function longText(string $column): ColumnDefinition
    {
        return $this->addColumn('longText', $column);
    }

    /**
     * Create a new integer column on the table.
     * MySQL/MariaDB (4-byte): -2,147,483,648 to 2,147,483,647 (signed) or 0 to 4,294,967,295 (unsigned).
     *
     * @return TColumnDefinition
     */
    public function integer(string $column, bool $autoIncrement = false, bool $unsigned = false): ColumnDefinition
    {
        return $this->addColumn('integer', $column, ['autoIncrement' => $autoIncrement, 'unsigned' => $unsigned]);
    }

    /**
     * Create a new tiny integer column on the table.
     * MySQL/MariaDB (1-byte): -128 to 127 (signed) or 0 to 255 (unsigned).
     *
     * @return TColumnDefinition
     */
    public function tinyInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): ColumnDefinition
    {
        return $this->addColumn('tinyInteger', $column, ['autoIncrement' => $autoIncrement, 'unsigned' => $unsigned]);
    }

    /**
     * Create a new small integer column on the table.
     * MySQL/MariaDB (2-byte): -32,768 to 32,767 (signed) or 0 to 65,535 (unsigned).
     *
     * @return TColumnDefinition
     */
    public function smallInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): ColumnDefinition
    {
        return $this->addColumn('smallInteger', $column, ['autoIncrement' => $autoIncrement, 'unsigned' => $unsigned]);
    }

    /**
     * Create a new medium integer column on the table.
     * MySQL/MariaDB (3-byte): -8,388,608 to 8,388,607 (signed) or 0 to 16,777,215 (unsigned).
     *
     * @return TColumnDefinition
     */
    public function mediumInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): ColumnDefinition
    {
        return $this->addColumn('mediumInteger', $column, ['autoIncrement' => $autoIncrement, 'unsigned' => $unsigned]);
    }

    /**
     * Create a new big integer column on the table.
     * MySQL/MariaDB (8-byte): -9,223,372,036,854,775,808 to 9,223,372,036,854,775,807 (signed) or 0 to 18,446,744,073,709,551,615 (unsigned).
     *
     * @return TColumnDefinition
     */
    public function bigInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): ColumnDefinition
    {
        return $this->addColumn('bigInteger', $column, ['autoIncrement' => $autoIncrement, 'unsigned' => $unsigned]);
    }

    /**
     * Create a new unsigned integer column on the table (MySQL/MariaDB: 4-byte, 0 to 4,294,967,295).
     *
     * @return TColumnDefinition
     */
    public function unsignedInteger(string $column, bool $autoIncrement = false): ColumnDefinition
    {
        return $this->integer($column, $autoIncrement, true);
    }

    /**
     * Create a new unsigned tiny integer column on the table (MySQL/MariaDB: 1-byte, 0 to 255).
     *
     * @return TColumnDefinition
     */
    public function unsignedTinyInteger(string $column, bool $autoIncrement = false): ColumnDefinition
    {
        return $this->tinyInteger($column, $autoIncrement, true);
    }

    /**
     * Create a new unsigned small integer column on the table (MySQL/MariaDB: 2-byte, 0 to 65,535).
     *
     * @return TColumnDefinition
     */
    public function unsignedSmallInteger(string $column, bool $autoIncrement = false): ColumnDefinition
    {
        return $this->smallInteger($column, $autoIncrement, true);
    }

    /**
     * Create a new unsigned medium integer column on the table (MySQL/MariaDB: 3-byte, 0 to 16,777,215).
     *
     * @return TColumnDefinition
     */
    public function unsignedMediumInteger(string $column, bool $autoIncrement = false): ColumnDefinition
    {
        return $this->mediumInteger($column, $autoIncrement, true);
    }

    /**
     * Create a new unsigned big integer column on the table (MySQL/MariaDB: 8-byte, 0 to 18,446,744,073,709,551,615).
     *
     * @return TColumnDefinition
     */
    public function unsignedBigInteger(string $column, bool $autoIncrement = false): ColumnDefinition
    {
        return $this->bigInteger($column, $autoIncrement, true);
    }

    /**
     * Create a new unsigned big integer column on the table (MySQL/MariaDB: 8-byte, 0 to 18,446,744,073,709,551,615).
     */
    public function foreignId(string $column): ForeignIdColumnDefinition
    {
        return $this->addColumnDefinition(new ForeignIdColumnDefinition($this, [
            'type' => 'bigInteger',
            'name' => $column,
            'autoIncrement' => false,
            'unsigned' => true,
        ]));
    }

    /**
     * Create a foreign ID column for the given model.
     *
     * @param class-string<Model>|Model $model
     */
    public function foreignIdFor(Model|string $model, ?string $column = null): ForeignIdColumnDefinition
    {
        if (is_string($model)) {
            $model = new $model;
        }

        $column = $this->foreignColumnName($model, $column);

        if (in_array($model->getKeyType(), ['int', 'integer'], true)) {
            return $this->foreignId($column)
                ->table($model->getTable())
                ->referencesModelColumn($model->getKeyName());
        }

        if (isset(class_uses_recursive($model)[HasUlids::class])) {
            return $this->foreignUlid($column, 26)
                ->table($model->getTable())
                ->referencesModelColumn($model->getKeyName());
        }

        return $this->foreignUuid($column)
            ->table($model->getTable())
            ->referencesModelColumn($model->getKeyName());
    }

    /**
     * Create a foreign UUID column for the given model.
     *
     * @param class-string<Model>|Model $model
     */
    public function foreignUuidFor(Model|string $model, ?string $column = null): ForeignIdColumnDefinition
    {
        if (is_string($model)) {
            $model = new $model;
        }

        return $this->foreignUuid($this->foreignColumnName($model, $column))
            ->table($model->getTable())
            ->referencesModelColumn($model->getKeyName());
    }

    /**
     * Create a foreign ULID column for the given model.
     *
     * @param class-string<Model>|Model $model
     */
    public function foreignUlidFor(Model|string $model, ?string $column = null): ForeignIdColumnDefinition
    {
        if (is_string($model)) {
            $model = new $model;
        }

        return $this->foreignUlid($this->foreignColumnName($model, $column))
            ->table($model->getTable())
            ->referencesModelColumn($model->getKeyName());
    }

    /**
     * Resolve the foreign key column name for a model.
     */
    private function foreignColumnName(Model $model, ?string $column): string
    {
        return $column === null || $column === '' ? $model->getForeignKey() : $column;
    }

    /**
     * Create a new float column on the table.
     *
     * @return TColumnDefinition
     */
    public function float(string $column, int $precision = 53): ColumnDefinition
    {
        return $this->addColumn('float', $column, ['precision' => $precision]);
    }

    /**
     * Create a new double column on the table.
     *
     * @return TColumnDefinition
     */
    public function double(string $column): ColumnDefinition
    {
        return $this->addColumn('double', $column);
    }

    /**
     * Create a new decimal column on the table.
     *
     * @return TColumnDefinition
     */
    public function decimal(string $column, int $total = 8, int $places = 2): ColumnDefinition
    {
        return $this->addColumn('decimal', $column, ['total' => $total, 'places' => $places]);
    }

    /**
     * Create a new boolean column on the table.
     *
     * @return TColumnDefinition
     */
    public function boolean(string $column): ColumnDefinition
    {
        return $this->addColumn('boolean', $column);
    }

    /**
     * Create a new enum column on the table.
     *
     * @param array<int, string|UnitEnum> $allowed
     * @return TColumnDefinition
     */
    public function enum(string $column, array $allowed): ColumnDefinition
    {
        $allowed = array_map(fn ($value) => enum_value($value), $allowed);

        return $this->addColumn('enum', $column, ['allowed' => $allowed]);
    }

    /**
     * Create a new set column on the table.
     *
     * @param array<int, string> $allowed
     * @return TColumnDefinition
     */
    public function set(string $column, array $allowed): ColumnDefinition
    {
        return $this->addColumn('set', $column, ['allowed' => $allowed]);
    }

    /**
     * Create a new json column on the table.
     *
     * @return TColumnDefinition
     */
    public function json(string $column): ColumnDefinition
    {
        return $this->addColumn('json', $column);
    }

    /**
     * Create a new jsonb column on the table.
     *
     * @return TColumnDefinition
     */
    public function jsonb(string $column): ColumnDefinition
    {
        return $this->addColumn('jsonb', $column);
    }

    /**
     * Create a new date column on the table.
     *
     * @return TColumnDefinition
     */
    public function date(string $column): ColumnDefinition
    {
        return $this->addColumn('date', $column);
    }

    /**
     * Create a new date-time column on the table.
     *
     * @return TColumnDefinition
     */
    public function dateTime(string $column, ?int $precision = null): ColumnDefinition
    {
        $precision ??= $this->defaultTimePrecision();

        return $this->addColumn('dateTime', $column, ['precision' => $precision]);
    }

    /**
     * Create a new date-time column (with time zone) on the table.
     *
     * @return TColumnDefinition
     */
    public function dateTimeTz(string $column, ?int $precision = null): ColumnDefinition
    {
        $precision ??= $this->defaultTimePrecision();

        return $this->addColumn('dateTimeTz', $column, ['precision' => $precision]);
    }

    /**
     * Create a new time column on the table.
     *
     * @return TColumnDefinition
     */
    public function time(string $column, ?int $precision = null): ColumnDefinition
    {
        $precision ??= $this->defaultTimePrecision();

        return $this->addColumn('time', $column, ['precision' => $precision]);
    }

    /**
     * Create a new time column (with time zone) on the table.
     *
     * @return TColumnDefinition
     */
    public function timeTz(string $column, ?int $precision = null): ColumnDefinition
    {
        $precision ??= $this->defaultTimePrecision();

        return $this->addColumn('timeTz', $column, ['precision' => $precision]);
    }

    /**
     * Create a new timestamp column on the table.
     *
     * @return TColumnDefinition
     */
    public function timestamp(string $column, ?int $precision = null): ColumnDefinition
    {
        $precision ??= $this->defaultTimePrecision();

        return $this->addColumn('timestamp', $column, ['precision' => $precision]);
    }

    /**
     * Create a new timestamp (with time zone) column on the table.
     *
     * @return TColumnDefinition
     */
    public function timestampTz(string $column, ?int $precision = null): ColumnDefinition
    {
        $precision ??= $this->defaultTimePrecision();

        return $this->addColumn('timestampTz', $column, ['precision' => $precision]);
    }

    /**
     * Add nullable creation and update timestamps to the table.
     *
     * @return Collection<int, TColumnDefinition>
     */
    public function timestamps(?int $precision = null): Collection
    {
        return new Collection([
            $this->timestamp('created_at', $precision)->nullable(),
            $this->timestamp('updated_at', $precision)->nullable(),
        ]);
    }

    /**
     * Add nullable creation and update timestamps to the table.
     *
     * Alias for self::timestamps().
     *
     * @return Collection<int, TColumnDefinition>
     */
    public function nullableTimestamps(?int $precision = null): Collection
    {
        return $this->timestamps($precision);
    }

    /**
     * Add nullable creation and update timestampTz columns to the table.
     *
     * @return Collection<int, TColumnDefinition>
     */
    public function timestampsTz(?int $precision = null): Collection
    {
        return new Collection([
            $this->timestampTz('created_at', $precision)->nullable(),
            $this->timestampTz('updated_at', $precision)->nullable(),
        ]);
    }

    /**
     * Add nullable creation and update timestampTz columns to the table.
     *
     * Alias for self::timestampsTz().
     *
     * @return Collection<int, TColumnDefinition>
     */
    public function nullableTimestampsTz(?int $precision = null): Collection
    {
        return $this->timestampsTz($precision);
    }

    /**
     * Add creation and update datetime columns to the table.
     *
     * @return Collection<int, TColumnDefinition>
     */
    public function datetimes(?int $precision = null): Collection
    {
        return new Collection([
            $this->datetime('created_at', $precision)->nullable(),
            $this->datetime('updated_at', $precision)->nullable(),
        ]);
    }

    /**
     * Add a "deleted at" timestamp for the table.
     *
     * @return TColumnDefinition
     */
    public function softDeletes(string $column = 'deleted_at', ?int $precision = null): ColumnDefinition
    {
        return $this->timestamp($column, $precision)->nullable();
    }

    /**
     * Add a "deleted at" timestampTz for the table.
     *
     * @return TColumnDefinition
     */
    public function softDeletesTz(string $column = 'deleted_at', ?int $precision = null): ColumnDefinition
    {
        return $this->timestampTz($column, $precision)->nullable();
    }

    /**
     * Add a "deleted at" datetime column to the table.
     *
     * @return TColumnDefinition
     */
    public function softDeletesDatetime(string $column = 'deleted_at', ?int $precision = null): ColumnDefinition
    {
        return $this->datetime($column, $precision)->nullable();
    }

    /**
     * Create a new year column on the table.
     *
     * @return TColumnDefinition
     */
    public function year(string $column): ColumnDefinition
    {
        return $this->addColumn('year', $column);
    }

    /**
     * Create a new binary column on the table.
     *
     * @return TColumnDefinition
     */
    public function binary(string $column, ?int $length = null, bool $fixed = false): ColumnDefinition
    {
        return $this->addColumn('binary', $column, ['length' => $length, 'fixed' => $fixed]);
    }

    /**
     * Create a new medium binary column on the table (up to 16,777,215 bytes on MySQL/MariaDB).
     *
     * @return TColumnDefinition
     */
    public function mediumBinary(string $column): ColumnDefinition
    {
        return $this->addColumn('mediumBinary', $column);
    }

    /**
     * Create a new long binary column on the table (up to 4,294,967,295 bytes on MySQL/MariaDB).
     *
     * @return TColumnDefinition
     */
    public function longBinary(string $column): ColumnDefinition
    {
        return $this->addColumn('longBinary', $column);
    }

    /**
     * Create a new UUID column on the table.
     *
     * @return TColumnDefinition
     */
    public function uuid(string $column = 'uuid'): ColumnDefinition
    {
        return $this->addColumn('uuid', $column);
    }

    /**
     * Create a new UUID foreign ID column on the table.
     */
    public function foreignUuid(string $column): ForeignIdColumnDefinition
    {
        return $this->addColumnDefinition(new ForeignIdColumnDefinition($this, [
            'type' => 'uuid',
            'name' => $column,
        ]));
    }

    /**
     * Create a new ULID column on the table.
     *
     * @return TColumnDefinition
     */
    public function ulid(string $column = 'ulid', ?int $length = 26): ColumnDefinition
    {
        return $this->char($column, $length);
    }

    /**
     * Create a new ULID foreign ID column on the table.
     */
    public function foreignUlid(string $column, ?int $length = 26): ForeignIdColumnDefinition
    {
        return $this->addColumnDefinition(new ForeignIdColumnDefinition($this, [
            'type' => 'char',
            'name' => $column,
            'length' => $length,
        ]));
    }

    /**
     * Create a new IP address column on the table.
     *
     * @return TColumnDefinition
     */
    public function ipAddress(string $column = 'ip_address'): ColumnDefinition
    {
        return $this->addColumn('ipAddress', $column);
    }

    /**
     * Create a new MAC address column on the table.
     *
     * @return TColumnDefinition
     */
    public function macAddress(string $column = 'mac_address'): ColumnDefinition
    {
        return $this->addColumn('macAddress', $column);
    }

    /**
     * Create a new geometry column on the table.
     *
     * @return TColumnDefinition
     */
    public function geometry(string $column, ?string $subtype = null, int $srid = 0): ColumnDefinition
    {
        return $this->addColumn('geometry', $column, ['subtype' => $subtype, 'srid' => $srid]);
    }

    /**
     * Create a new geography column on the table.
     *
     * @return TColumnDefinition
     */
    public function geography(string $column, ?string $subtype = null, int $srid = 4326): ColumnDefinition
    {
        return $this->addColumn('geography', $column, ['subtype' => $subtype, 'srid' => $srid]);
    }

    // REMOVED: SQL Server-only computed(); use virtualAs() or storedAs() on a typed column.

    /**
     * Create a new vector column on the table.
     *
     * @return TColumnDefinition
     */
    public function vector(string $column, ?int $dimensions = null): ColumnDefinition
    {
        $options = $dimensions ? ['dimensions' => $dimensions] : [];

        return $this->addColumn('vector', $column, $options);
    }

    /**
     * Create a new tsvector column on the table.
     *
     * @return TColumnDefinition
     */
    public function tsvector(string $column): ColumnDefinition
    {
        return $this->addColumn('tsvector', $column);
    }

    /**
     * Add the key column for the configured morph key type.
     *
     * @return TColumnDefinition
     */
    public function morphKey(string $column): ColumnDefinition
    {
        return match (Builder::$defaultMorphKeyType) {
            'uuid' => $this->uuid($column),
            'ulid' => $this->ulid($column),
            default => $this->unsignedBigInteger($column),
        };
    }

    /**
     * Add the proper columns for a polymorphic table.
     */
    public function morphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        if (Builder::$defaultMorphKeyType === 'uuid') {
            $this->uuidMorphs($name, $indexName, $after);
        } elseif (Builder::$defaultMorphKeyType === 'ulid') {
            $this->ulidMorphs($name, $indexName, $after);
        } else {
            $this->numericMorphs($name, $indexName, $after);
        }
    }

    /**
     * Add nullable columns for a polymorphic table.
     */
    public function nullableMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        if (Builder::$defaultMorphKeyType === 'uuid') {
            $this->nullableUuidMorphs($name, $indexName, $after);
        } elseif (Builder::$defaultMorphKeyType === 'ulid') {
            $this->nullableUlidMorphs($name, $indexName, $after);
        } else {
            $this->nullableNumericMorphs($name, $indexName, $after);
        }
    }

    /**
     * Add the proper columns for a polymorphic table using numeric IDs (incremental).
     */
    public function numericMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        $this->string("{$name}_type")
            ->after($after);

        $this->unsignedBigInteger("{$name}_id")
            ->after(! is_null($after) ? "{$name}_type" : null);

        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /**
     * Add nullable columns for a polymorphic table using numeric IDs (incremental).
     */
    public function nullableNumericMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        $this->string("{$name}_type")
            ->nullable()
            ->after($after);

        $this->unsignedBigInteger("{$name}_id")
            ->nullable()
            ->after(! is_null($after) ? "{$name}_type" : null);

        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /**
     * Add the proper columns for a polymorphic table using UUIDs.
     */
    public function uuidMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        $this->string("{$name}_type")
            ->after($after);

        $this->uuid("{$name}_id")
            ->after(! is_null($after) ? "{$name}_type" : null);

        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /**
     * Add nullable columns for a polymorphic table using UUIDs.
     */
    public function nullableUuidMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        $this->string("{$name}_type")
            ->nullable()
            ->after($after);

        $this->uuid("{$name}_id")
            ->nullable()
            ->after(! is_null($after) ? "{$name}_type" : null);

        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /**
     * Add the proper columns for a polymorphic table using ULIDs.
     */
    public function ulidMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        $this->string("{$name}_type")
            ->after($after);

        $this->ulid("{$name}_id")
            ->after(! is_null($after) ? "{$name}_type" : null);

        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /**
     * Add nullable columns for a polymorphic table using ULIDs.
     */
    public function nullableUlidMorphs(string $name, ?string $indexName = null, ?string $after = null): void
    {
        $this->string("{$name}_type")
            ->nullable()
            ->after($after);

        $this->ulid("{$name}_id")
            ->nullable()
            ->after(! is_null($after) ? "{$name}_type" : null);

        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /**
     * Add the `remember_token` column to the table.
     *
     * @return TColumnDefinition
     */
    public function rememberToken(): ColumnDefinition
    {
        return $this->string('remember_token', 100)->nullable();
    }

    /**
     * Create a new custom column on the table.
     *
     * @return TColumnDefinition
     */
    public function rawColumn(string $column, string $definition): ColumnDefinition
    {
        return $this->addColumn('raw', $column, ['definition' => $definition]);
    }

    /**
     * Add a comment to the table.
     *
     * @return Fluent<string, mixed>
     */
    public function comment(string $comment): Fluent
    {
        return $this->addCommand('tableComment', ['comment' => $comment]);
    }

    /**
     * Create a new index command on the blueprint.
     *
     * @param array<ExpressionContract|string>|string $columns
     */
    protected function indexCommand(string $type, array|string $columns, ?string $index, ?string $algorithm = null, ?string $operatorClass = null): IndexDefinition
    {
        $columns = is_array($columns) ? array_values($columns) : [$columns];

        // If no name was specified for this index, we will create one using a basic
        // convention of the table name, followed by the columns, followed by an
        // index type, such as primary or index, which makes the index unique.
        $index = $index === null || $index === ''
            // @phpstan-ignore argument.type (expression indexes require an explicit name)
            ? $this->createIndexName($type, $columns)
            : $index;

        return $this->addCommandDefinition(new IndexDefinition([
            'name' => $type, 'index' => $index, 'columns' => $columns, 'algorithm' => $algorithm, 'operatorClass' => $operatorClass,
        ]));
    }

    /**
     * Create a new drop index command on the blueprint.
     *
     * @param null|array<string>|string $index
     * @return Fluent<string, mixed>
     */
    protected function dropIndexCommand(string $command, string $type, array|string|null $index): Fluent
    {
        $columns = [];

        // If the given "index" is actually an array of columns, the developer means
        // to drop an index merely by specifying the columns involved without the
        // conventional name, so we will build the index name from the columns.
        if (is_array($index)) {
            $index = $this->createIndexName($type, $columns = $index);
        }

        return $this->indexCommand($command, $columns, $index);
    }

    /**
     * Create a default index name for the table.
     *
     * @param array<string> $columns
     */
    protected function createIndexName(string $type, array $columns): string
    {
        $table = $this->table;

        if ($this->connection->getConfig('prefix_indexes')) {
            $position = strrpos($table, '.');
            $table = $position !== false
                ? substr_replace($table, '.' . $this->connection->getTablePrefix(), $position, 1)
                : $this->connection->getTablePrefix() . $table;
        }

        $index = strtolower($table . '_' . implode('_', $columns) . '_' . $type);

        return str_replace(['-', '.'], '_', $index);
    }

    /**
     * Add a new column to the blueprint.
     *
     * @param array<string, mixed> $parameters
     * @return TColumnDefinition
     */
    public function addColumn(string $type, string $name, array $parameters = []): ColumnDefinition
    {
        return $this->addColumnDefinition($this->newColumnDefinition(
            array_merge(['type' => $type, 'name' => $name], $parameters)
        ));
    }

    /**
     * Create a new column definition.
     *
     * @param array<string, mixed> $attributes
     * @return TColumnDefinition
     */
    protected function newColumnDefinition(array $attributes): ColumnDefinition
    {
        // @phpstan-ignore return.type (subclasses specializing the column type override this factory)
        return new ColumnDefinition($attributes);
    }

    /**
     * Add a new column definition to the blueprint.
     *
     * @template TDefinition of ColumnDefinition
     *
     * @param TDefinition $definition
     * @return TDefinition
     */
    protected function addColumnDefinition(ColumnDefinition $definition): ColumnDefinition
    {
        $this->columns[] = $definition;

        if (! $this->creating()) {
            $this->commands[] = $definition;
        }

        if ($this->after) {
            $definition->after($this->after);

            $this->after = $definition->name;
        }

        return $definition;
    }

    /**
     * Add the columns from the callback after the given column.
     *
     * @param Closure(self): void $callback
     */
    public function after(string $column, Closure $callback): void
    {
        $this->after = $column;

        $callback($this);

        $this->after = null;
    }

    /**
     * Remove a column from the schema blueprint.
     *
     * @return $this
     */
    public function removeColumn(string $name): static
    {
        $this->columns = array_values(array_filter(
            $this->columns,
            fn (ColumnDefinition $column): bool => $column['name'] !== $name,
        ));

        $this->commands = array_values(array_filter(
            $this->commands,
            fn (Fluent $command): bool => ! $command instanceof ColumnDefinition || $command['name'] !== $name,
        ));

        return $this;
    }

    /**
     * Add a new command to the blueprint.
     *
     * @param array<string, mixed> $parameters
     * @return Fluent<string, mixed>
     */
    protected function addCommand(string $name, array $parameters = []): Fluent
    {
        return $this->addCommandDefinition($this->createCommand($name, $parameters));
    }

    /**
     * Add a new command definition to the blueprint.
     *
     * @template TCommandDefinition of Fluent<string, mixed>
     *
     * @param TCommandDefinition $definition
     * @return TCommandDefinition
     */
    protected function addCommandDefinition(Fluent $definition): Fluent
    {
        $this->commands[] = $definition;

        return $definition;
    }

    /**
     * Create a new Fluent command.
     *
     * @param array<string, mixed> $parameters
     * @return Fluent<string, mixed>
     */
    protected function createCommand(string $name, array $parameters = []): Fluent
    {
        return new Fluent(array_merge(['name' => $name], $parameters));
    }

    /**
     * Get the table the blueprint describes.
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Get the schema grammar used by the blueprint.
     */
    public function getGrammar(): Grammar
    {
        return $this->grammar;
    }

    // REMOVED: Laravel's deprecated getPrefix() forwarding is omitted;
    // use the connection's getTablePrefix() method.

    /**
     * Get the columns on the blueprint.
     *
     * @return list<ColumnDefinition>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * Get the commands on the blueprint.
     *
     * @return list<Fluent<string, mixed>>
     */
    public function getCommands(): array
    {
        return $this->commands;
    }

    /**
     * Determine if the blueprint has state.
     *
     * @phpstan-assert-if-true !null $this->state
     */
    private function hasState(): bool
    {
        return ! is_null($this->state);
    }

    /**
     * Get the state of the blueprint.
     */
    public function getState(): BlueprintState
    {
        // @phpstan-ignore return.type (the SQLite grammar reads the state only for an alter command, which is created with it)
        return $this->state;
    }

    /**
     * Get the columns on the blueprint that should be added.
     *
     * @return array<int, ColumnDefinition>
     */
    public function getAddedColumns(): array
    {
        return array_filter($this->columns, function ($column) {
            return ! $column->change;
        });
    }

    // REMOVED: Laravel's deprecated getChangedColumns() helper is omitted;
    // filter getColumns() by each definition's change flag.

    /**
     * Get the default time precision.
     */
    protected function defaultTimePrecision(): ?int
    {
        return $this->connection->getSchemaBuilder()::$defaultTimePrecision;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
