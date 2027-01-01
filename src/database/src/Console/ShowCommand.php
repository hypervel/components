<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Number;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function implode;
use function is_null;
use function json_encode;

class ShowCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'db:show {--database= : The database connection}
                {--json : Output the database information as JSON}
                {--counts : Show the table row count <bg=red;options=bold> Note: This can be slow on large databases </>}
                {--views : Show the database views <bg=red;options=bold> Note: This can be slow on large databases </>}
                {--types : Show the user defined types}';

    /**
     * The console command description.
     */
    protected string $description = 'Display information about the given database';

    /**
     * Execute the console command.
     */
    public function handle(ConnectionResolverInterface $connections): int
    {
        $connection = $connections->connection($this->input->getOption('database'));

        $schema = $connection->getSchemaBuilder();

        $data = [
            'platform' => [
                // Only these settings of the selected connection are shown. URLs, passwords
                // and driver options can carry credentials.
                'config' => [
                    'database' => $connection->getConfig('database'),
                    'host' => $connection->getConfig('host'),
                    'port' => $connection->getConfig('port'),
                    'username' => $connection->getConfig('username'),
                ],
                'name' => $connection->getDriverTitle(),
                'connection' => $connection->getNameWithReadWriteType(),
                'version' => $connection->getServerVersion(),
                'open_connections' => $connection->threadCount(),
            ],
            'tables' => $this->tables($connection, $schema),
        ];

        if ($this->option('views')) {
            $data['views'] = $this->views($connection, $schema);
        }

        if ($this->option('types')) {
            $data['types'] = $this->types($connection, $schema);
        }

        $this->display($data);

        return self::SUCCESS;
    }

    /**
     * Get information regarding the tables within the database.
     *
     * @return Collection<int, array{table: string, schema: null|string, schema_qualified_name: string, size: null|int, rows: null|int, engine: null|string, collation: null|string, comment: null|string}>
     */
    protected function tables(ConnectionInterface $connection, Builder $schema): Collection
    {
        return (new Collection($schema->getTables()))->map(fn ($table) => [
            'table' => $table['name'],
            'schema' => $table['schema'],
            'schema_qualified_name' => $table['schema_qualified_name'],
            'size' => $table['size'],
            'rows' => $this->option('counts')
                ? $connection->withoutTablePrefix(fn ($connection) => $connection->table($table['schema_qualified_name'])->count())
                : null,
            'engine' => $table['engine'],
            'collation' => $table['collation'],
            'comment' => $table['comment'],
        ]);
    }

    /**
     * Get information regarding the views within the database.
     *
     * @return Collection<int, array{view: string, schema: null|string, rows: int}>
     */
    protected function views(ConnectionInterface $connection, Builder $schema): Collection
    {
        return (new Collection($schema->getViews()))
            ->map(fn ($view) => [
                'view' => $view['name'],
                'schema' => $view['schema'],
                'rows' => $connection->withoutTablePrefix(fn ($connection) => $connection->table($view['schema_qualified_name'])->count()),
            ]);
    }

    /**
     * Get information regarding the user-defined types within the database.
     *
     * @return Collection<int, array{name: string, schema: string, type: null|string, category: null|string}>
     */
    protected function types(ConnectionInterface $connection, Builder $schema): Collection
    {
        return (new Collection($schema->getTypes()))
            ->map(fn ($type) => [
                'name' => $type['name'],
                'schema' => $type['schema'],
                'type' => $type['type'],
                'category' => $type['category'],
            ]);
    }

    /**
     * Render the database information.
     *
     * @param array<string, mixed> $data
     */
    protected function display(array $data): void
    {
        $this->option('json') ? $this->displayJson($data) : $this->displayForCli($data);
    }

    /**
     * Render the database information as JSON.
     *
     * @param array<string, mixed> $data
     */
    protected function displayJson(array $data): void
    {
        // Formatting would strip console style tags, and backslashes before < or >, from table comments.
        $this->output->writeln(json_encode($data, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Render the database information formatted for the CLI.
     *
     * @param array<string, mixed> $data
     */
    protected function displayForCli(array $data): void
    {
        $platform = $data['platform'];
        $tables = $data['tables'];
        $views = $data['views'] ?? null;
        $types = $data['types'] ?? null;

        $this->newLine();

        $this->components->twoColumnDetail('<fg=green;options=bold>' . $platform['name'] . '</>', $platform['version']);
        $this->components->twoColumnDetail('Connection', $platform['connection']);
        $this->components->twoColumnDetail('Database', Arr::get($platform['config'], 'database'));
        $this->components->twoColumnDetail('Host', implode(', ', Arr::wrap(Arr::get($platform['config'], 'host'))));
        $this->components->twoColumnDetail('Port', Arr::get($platform['config'], 'port'));
        $this->components->twoColumnDetail('Username', Arr::get($platform['config'], 'username'));
        $this->components->twoColumnDetail('Open Connections', $platform['open_connections']);
        $this->components->twoColumnDetail('Tables', $tables->count());

        if ($tableSizeSum = $tables->sum('size')) {
            $this->components->twoColumnDetail('Total Size', Number::fileSize($tableSizeSum, 2));
        }

        $this->newLine();

        if ($tables->isNotEmpty()) {
            $hasSchema = ! is_null($tables->first()['schema']);

            $this->components->twoColumnDetail(
                ($hasSchema ? '<fg=green;options=bold>Schema</> <fg=gray;options=bold>/</> ' : '') . '<fg=green;options=bold>Table</>',
                'Size' . ($this->option('counts') ? ' <fg=gray;options=bold>/</> <fg=yellow;options=bold>Rows</>' : '')
            );

            $tables->each(function ($table) {
                $tableSize = is_null($table['size']) ? null : Number::fileSize($table['size'], 2);

                $this->components->twoColumnDetail(
                    ($table['schema'] !== null ? $table['schema'] . ' <fg=gray;options=bold>/</> ' : '') . $table['table'] . ($this->output->isVerbose() ? ' <fg=gray>' . $table['engine'] . '</>' : null),
                    ($tableSize ?? '—') . ($this->option('counts') ? ' <fg=gray;options=bold>/</> <fg=yellow;options=bold>' . Number::format($table['rows']) . '</>' : '')
                );

                if ($this->output->isVerbose()) {
                    if ($table['comment']) {
                        $this->components->bulletList([
                            OutputFormatter::escape($table['comment']),
                        ]);
                    }
                }
            });

            $this->newLine();
        }

        if ($views && $views->isNotEmpty()) {
            $hasSchema = ! is_null($views->first()['schema']);

            $this->components->twoColumnDetail(
                ($hasSchema ? '<fg=green;options=bold>Schema</> <fg=gray;options=bold>/</> ' : '') . '<fg=green;options=bold>View</>',
                '<fg=green;options=bold>Rows</>'
            );

            $views->each(fn ($view) => $this->components->twoColumnDetail(
                ($view['schema'] !== null ? $view['schema'] . ' <fg=gray;options=bold>/</> ' : '') . $view['view'],
                Number::format($view['rows'])
            ));

            $this->newLine();
        }

        if ($types && $types->isNotEmpty()) {
            $hasSchema = ! is_null($types->first()['schema']);

            $this->components->twoColumnDetail(
                ($hasSchema ? '<fg=green;options=bold>Schema</> <fg=gray;options=bold>/</> ' : '') . '<fg=green;options=bold>Type</>',
                '<fg=green;options=bold>Type</> <fg=gray;options=bold>/</> <fg=green;options=bold>Category</>'
            );

            $types->each(fn ($type) => $this->components->twoColumnDetail(
                ($type['schema'] !== null ? $type['schema'] . ' <fg=gray;options=bold>/</> ' : '') . $type['name'],
                $type['type'] . ' <fg=gray;options=bold>/</> ' . $type['category']
            ));

            $this->newLine();
        }
    }
}
