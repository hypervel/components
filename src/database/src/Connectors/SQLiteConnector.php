<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Database\SQLiteDatabaseDoesNotExistException;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use SensitiveParameter;

use function defined;
use function function_exists;
use function realpath;

class SQLiteConnector extends Connector implements ConnectorInterface
{
    protected const string MINIMUM_VERSION = '3.40.1';

    /**
     * Establish a database connection.
     */
    public function connect(#[SensitiveParameter] array $config): PDO
    {
        if (! defined('SWOOLE_HOOK_PDO_SQLITE')) {
            throw new RuntimeException('SQLite connections require Swoole built with SQLite support. Rebuild it with --enable-swoole-sqlite.');
        }

        if (isset($config['lock_timeout'])) {
            throw new InvalidArgumentException('SQLite connections use [busy_timeout] instead of [lock_timeout].');
        }

        $options = $this->getOptions($config);

        $path = $this->parseDatabasePath($config['database']);

        $connection = $this->createConnection("sqlite:{$path}", $config, $options);

        $this->ensureSupportedVersion('sqlite', $connection->getAttribute(PDO::ATTR_SERVER_VERSION), self::MINIMUM_VERSION);
        $this->configurePragmas($connection, $config);
        $this->configureForeignKeyConstraints($connection, $config);
        $this->configureBusyTimeout($connection, $config);
        $this->configureJournalMode($connection, $config);
        $this->configureSynchronous($connection, $config);

        return $connection;
    }

    /**
     * Get the absolute database path.
     *
     * @throws SQLiteDatabaseDoesNotExistException
     */
    protected function parseDatabasePath(string $path): string
    {
        $database = $path;

        // SQLite supports "in-memory" databases that only last as long as the owning
        // connection does. These are useful for tests or for short lifetime store
        // querying. In-memory databases shall be anonymous (:memory:) or named.
        if (SQLiteDatabase::isInMemory($path) || SQLiteDatabase::isUri($path)) {
            return $path;
        }

        $path = realpath($path);

        // A standalone Capsule has no application root to resolve relative paths against.
        if ($path === false
            && function_exists('base_path')
            && (defined('BASE_PATH') || Container::getInstance()->has(Application::class))
        ) {
            $path = realpath(base_path($database));
        }

        // Here we'll verify that the SQLite database exists before going any further
        // as the developer probably wants to know if the database exists and this
        // SQLite driver will not throw any exception if it does not by default.
        if ($path === false) {
            throw new SQLiteDatabaseDoesNotExistException($database);
        }

        return $path;
    }

    /**
     * Set miscellaneous user-configured pragmas.
     *
     * @param array<string, mixed> $config
     */
    protected function configurePragmas(PDO $connection, #[SensitiveParameter] array $config): void
    {
        if (! isset($config['pragmas'])) {
            return;
        }

        foreach ($config['pragmas'] as $pragma => $value) {
            $connection->prepare("pragma {$pragma} = {$value}")->execute();
        }
    }

    /**
     * Enable or disable foreign key constraints if configured.
     *
     * @param array<string, mixed> $config
     */
    protected function configureForeignKeyConstraints(PDO $connection, #[SensitiveParameter] array $config): void
    {
        if (! isset($config['foreign_key_constraints'])) {
            return;
        }

        $foreignKeys = $config['foreign_key_constraints'] ? 1 : 0;

        $connection->prepare("pragma foreign_keys = {$foreignKeys}")->execute();
    }

    /**
     * Set the busy timeout if configured.
     *
     * @param array<string, mixed> $config
     */
    protected function configureBusyTimeout(PDO $connection, #[SensitiveParameter] array $config): void
    {
        if (! isset($config['busy_timeout'])) {
            return;
        }

        $connection->prepare("pragma busy_timeout = {$config['busy_timeout']}")->execute();
    }

    /**
     * Set the journal mode if configured.
     *
     * @param array<string, mixed> $config
     */
    protected function configureJournalMode(PDO $connection, #[SensitiveParameter] array $config): void
    {
        if (! isset($config['journal_mode'])) {
            return;
        }

        $connection->prepare("pragma journal_mode = {$config['journal_mode']}")->execute();
    }

    /**
     * Set the synchronous mode if configured.
     *
     * @param array<string, mixed> $config
     */
    protected function configureSynchronous(PDO $connection, #[SensitiveParameter] array $config): void
    {
        if (! isset($config['synchronous'])) {
            return;
        }

        $connection->prepare("pragma synchronous = {$config['synchronous']}")->execute();
    }
}
