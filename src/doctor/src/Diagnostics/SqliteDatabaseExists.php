<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Database\ConnectionName;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use InvalidArgumentException;

use function dirname;
use function is_file;
use function is_string;
use function realpath;
use function str_starts_with;

final class SqliteDatabaseExists extends Diagnostic implements Fixable
{
    public string $name = 'SQLite database exists';

    public string $group = 'database';

    public function __construct(
        private readonly Application $app,
        private readonly Configured $configured,
        private readonly ConnectionFactory $factory,
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'not-sqlite' => 'The default database connection is not SQLite.',
            'invalid' => 'Correct the database connection settings before checking the SQLite file.',
            'not-file' => 'The SQLite connection does not use a database file.',
            'uri' => 'The SQLite connection uses a URI; the connector manages its database path and creation mode.',
            'exists' => 'The SQLite database file exists.',
            'missing' => Message::make(
                summary: 'The SQLite database file does not exist.',
                remediation: 'Create the SQLite database file with `touch {database}`.',
                confirmation: 'Create the SQLite database file?',
            )->link(Link::docs('database', 'configuration')),
            'already-exists' => 'The SQLite database file already exists.',
            'creation-failed' => 'The SQLite database file could not be created.',
            'created' => 'The SQLite database file was created.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $connection = $this->configured->string('database.default');
        $name = $connection === null ? null : ConnectionName::parse($connection);
        $configuration = $name === null ? null : $this->configured->array("database.connections.{$name->base}");

        if ($configuration === null) {
            return $this->skip('not-sqlite');
        }

        try {
            $configuration = $this->factory->parseConfig($configuration, $name->base);

            if (($configuration['driver'] ?? null) !== 'sqlite') {
                return $this->skip('not-sqlite');
            }

            $candidates = $this->factory->getExtension($configuration, $name->base) === null
                ? $this->factory->endpoints($configuration)[$name->isRead() ? 'read' : 'write']
                : [$configuration];
        } catch (InvalidArgumentException) {
            return $this->skip('invalid');
        }

        $existing = null;
        $skip = 'not-file';

        foreach ($candidates as $candidate) {
            $database = $candidate['database'] ?? null;

            if (! is_string($database) || $database === '' || SQLiteDatabase::isInMemory($database)) {
                continue;
            }

            if (SQLiteDatabase::isUri($database)) {
                $skip = 'uri';

                continue;
            }

            if (! str_starts_with($database, '/')) {
                $database = realpath($database) ?: $this->app->basePath($database);
            }

            if (! is_file($database)) {
                return $this->fail('missing', ['database' => $database])
                    ->fixable()
                    ->withContext('database', $database);
            }

            $existing ??= $database;
        }

        return $existing === null
            ? $this->skip($skip)
            : $this->pass('exists')->withContext('database', $existing);
    }

    /**
     * Fix the diagnostic.
     */
    public function fix(DiagnosticResult $result, ?string $option = null): FixResult
    {
        /** @var string $database */
        $database = $result->context['database'];

        if (is_file($database)) {
            return $this->fixed('already-exists');
        }

        $this->files->ensureDirectoryExists(dirname($database));

        $handle = @fopen($database, 'x');

        if ($handle === false) {
            return is_file($database)
                ? $this->fixed('already-exists')
                : $this->fixFailed('creation-failed');
        }

        fclose($handle);

        return $this->fixed('created');
    }
}
