<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Events\DatabaseBusy;

use function array_map;
use function explode;
use function in_array;
use function trim;

/**
 * @phpstan-type MonitoredDatabase array{database: string, connections: null|int, status: 'ALERT'|'OK'|'UNAVAILABLE'}
 */
class MonitorCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'db:monitor
                {--databases= : The database connections to monitor}
                {--max= : The number of open connections at or above which an event is dispatched}';

    /**
     * The console command description.
     */
    protected string $description = 'Monitor the number of connections on the specified database';

    /**
     * The connection resolver instance.
     */
    protected ConnectionResolverInterface $connection;

    /**
     * The events dispatcher instance.
     */
    protected Dispatcher $events;

    /**
     * Create a new command instance.
     */
    public function __construct(ConnectionResolverInterface $connection, Dispatcher $events)
    {
        parent::__construct();

        $this->connection = $connection;
        $this->events = $events;
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        // Read the threshold before any database is queried, so a bad value cannot silence an alert.
        // Without one the command only reports.
        $maximum = $this->optionInteger('max');

        $databases = $this->parseDatabases($this->optionString('databases'), $maximum);

        $this->displayConnections($databases);

        if ($maximum !== null) {
            $this->dispatchEvents($databases);
        }
    }

    /**
     * Count the open connections of each named database, or of the default one when none is named.
     *
     * @param null|int<0, max> $maximum the connection count at which a database is reported as busy
     * @return list<MonitoredDatabase>
     */
    protected function parseDatabases(?string $databases, ?int $maximum): array
    {
        if ($databases === null) {
            // Omission means the resolver's default, which a scoped default connection can change.
            $default = $this->connection->getDefaultConnection();

            if ($default === null || trim($default) === '') {
                $this->fail('No default database connection is set. Name the connections with the --databases option.');
            }

            $names = [$default];
        } else {
            $names = array_map(trim(...), explode(',', $databases));

            // The whole list is checked before any database is read, so a typo cannot report part of it.
            if (in_array('', $names, true)) {
                $this->fail('The --databases option must list connection names separated by commas, with none blank.');
            }
        }

        $counted = [];

        foreach ($names as $database) {
            $connections = $this->connection->connection($database)->threadCount();

            $counted[] = [
                'database' => $database,
                'connections' => $connections,
                // A driver that cannot count its connections is neither healthy nor busy.
                'status' => match (true) {
                    $connections === null => 'UNAVAILABLE',
                    $maximum !== null && $connections >= $maximum => 'ALERT',
                    default => 'OK',
                },
            ];
        }

        return $counted;
    }

    /**
     * Display the databases and their connection counts in the console.
     *
     * @param list<MonitoredDatabase> $databases
     */
    protected function displayConnections(array $databases): void
    {
        $this->newLine();

        $this->components->twoColumnDetail('<fg=gray>Database name</>', '<fg=gray>Connections</>');

        foreach ($databases as $database) {
            $this->components->twoColumnDetail($database['database'], match ($database['status']) {
                'ALERT' => '[' . $database['connections'] . '] <fg=yellow;options=bold>ALERT</>',
                'OK' => '[' . $database['connections'] . '] <fg=green;options=bold>OK</>',
                'UNAVAILABLE' => '<fg=gray;options=bold>UNAVAILABLE</>',
            });
        }

        $this->newLine();
    }

    /**
     * Dispatch the database monitoring events.
     *
     * @param list<MonitoredDatabase> $databases
     */
    protected function dispatchEvents(array $databases): void
    {
        if (! $this->events->hasListeners(DatabaseBusy::class)) {
            return;
        }

        foreach ($databases as $database) {
            if ($database['status'] !== 'ALERT') {
                continue;
            }

            $this->events->dispatch(
                new DatabaseBusy(
                    $database['database'],
                    // @phpstan-ignore argument.type (only a database with a connection count is reported as busy)
                    $database['connections']
                )
            );
        }
    }
}
