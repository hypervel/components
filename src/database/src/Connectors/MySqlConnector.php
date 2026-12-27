<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

use InvalidArgumentException;
use PDO;
use Pdo\Mysql;
use SensitiveParameter;

use function array_key_exists;
use function ceil;
use function implode;
use function sprintf;
use function str_contains;
use function str_replace;
use function version_compare;

class MySqlConnector extends Connector implements ConnectorInterface
{
    protected const string DRIVER = 'mysql';

    /**
     * The default PDO connection options.
     *
     * Each prepared statement runs once. Emulation saves a round trip, but it also
     * allows multiple statements in one call unless we disable them explicitly.
     *
     * @var array<int, mixed>
     */
    protected array $options = [
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_EMULATE_PREPARES => true,
        Mysql::ATTR_MULTI_STATEMENTS => false,
    ];

    /**
     * Establish a database connection.
     */
    public function connect(#[SensitiveParameter] array $config): PDO
    {
        // Validate before opening a socket; session configuration runs only after connecting.
        $this->getLockTimeout($config);

        $dsn = $this->getDsn($config);

        $options = $this->getOptions($config);

        $connection = $this->createConnection($dsn, $config, $options);
        $serverVersion = $connection->getAttribute(PDO::ATTR_SERVER_VERSION);
        $driver = str_contains($serverVersion, 'MariaDB') ? 'mariadb' : 'mysql';

        if ($driver !== static::DRIVER) {
            throw new InvalidArgumentException(
                'The [' . static::DRIVER . "] driver does not match the server greeting [{$driver}]. "
                . 'Check the driver or configure the proxy to advertise the backend database type.'
            );
        }

        if (! empty($config['database'])
            && (! isset($config['use_db_after_connecting'])
             || $config['use_db_after_connecting'])) {
            $database = str_replace('`', '``', $config['database']);

            $connection->exec("use `{$database}`;");
        }

        $this->configureConnection($connection, $config, $serverVersion);

        return $connection;
    }

    /**
     * Get the PDO options based on the configuration.
     *
     * @param array<string, mixed> $config
     * @return array<int, mixed>
     */
    public function getOptions(#[SensitiveParameter] array $config): array
    {
        $options = parent::getOptions($config);

        if (isset($config['connect_timeout'])
            && ! array_key_exists(PDO::ATTR_TIMEOUT, $config['options'] ?? [])) {
            $options[PDO::ATTR_TIMEOUT] = (int) ceil($config['connect_timeout']);
        }

        return $options;
    }

    /**
     * Create a DSN string from a configuration.
     *
     * Chooses socket or host/port based on the 'unix_socket' config value.
     *
     * @param array<string, mixed> $config
     */
    protected function getDsn(#[SensitiveParameter] array $config): string
    {
        return $this->hasSocket($config)
            ? $this->getSocketDsn($config)
            : $this->getHostDsn($config);
    }

    /**
     * Determine if the given configuration array has a UNIX socket value.
     *
     * @param array<string, mixed> $config
     */
    protected function hasSocket(#[SensitiveParameter] array $config): bool
    {
        return isset($config['unix_socket']) && ! empty($config['unix_socket']);
    }

    /**
     * Get the DSN string for a socket configuration.
     *
     * @param array<string, mixed> $config
     */
    protected function getSocketDsn(#[SensitiveParameter] array $config): string
    {
        return "mysql:unix_socket={$config['unix_socket']};dbname={$config['database']}" . $this->getCharsetDsn($config);
    }

    /**
     * Get the DSN string for a host / port configuration.
     *
     * @param array<string, mixed> $config
     */
    protected function getHostDsn(#[SensitiveParameter] array $config): string
    {
        return (isset($config['port'])
            ? "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}"
            : "mysql:host={$config['host']};dbname={$config['database']}") . $this->getCharsetDsn($config);
    }

    /**
     * Get the DSN segment that tells the client library the connection's character set.
     *
     * With emulated prepares the client escapes bound strings itself, and it only knows
     * a character set given here: one set later with SET NAMES is known to the server alone.
     *
     * @param array<string, mixed> $config
     */
    protected function getCharsetDsn(#[SensitiveParameter] array $config): string
    {
        return isset($config['charset']) ? ";charset={$config['charset']}" : '';
    }

    /**
     * Configure the given PDO connection.
     *
     * @param array<string, mixed> $config
     */
    protected function configureConnection(PDO $connection, #[SensitiveParameter] array $config, string $serverVersion): void
    {
        if (isset($config['isolation_level'])) {
            $connection->exec(sprintf('SET SESSION TRANSACTION ISOLATION LEVEL %s;', $config['isolation_level']));
        }

        $statements = [];

        if (isset($config['charset'])) {
            if (isset($config['collation'])) {
                $statements[] = sprintf("NAMES '%s' COLLATE '%s'", $config['charset'], $config['collation']);
            } else {
                $statements[] = sprintf("NAMES '%s'", $config['charset']);
            }
        }

        if (isset($config['timezone'])) {
            $statements[] = sprintf("time_zone='%s'", $config['timezone']);
        }

        $lockTimeout = $this->getLockTimeout($config);

        if ($lockTimeout !== null) {
            $statements[] = sprintf('SESSION innodb_lock_wait_timeout=%d', $lockTimeout);
            $statements[] = sprintf('SESSION lock_wait_timeout=%d', $lockTimeout);
        }

        $sqlMode = $this->getSqlMode($serverVersion, $config);

        $statements[] = sprintf("SESSION sql_mode='%s'", $sqlMode);

        $connection->exec(sprintf('SET %s;', implode(', ', $statements)));
    }

    /**
     * Get the sql_mode value.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    protected function getSqlMode(string $serverVersion, #[SensitiveParameter] array $config): string
    {
        if (isset($config['modes'])) {
            return implode(',', $config['modes']);
        }

        if (! isset($config['strict'])) {
            $server = static::DRIVER === 'mysql' ? 'MySQL' : 'MariaDB';

            throw new InvalidArgumentException("{$server} connections must configure [strict] or [modes] so SQL literals can be escaped correctly.");
        }

        if (! $config['strict']) {
            return 'NO_ENGINE_SUBSTITUTION';
        }

        if (static::DRIVER === 'mariadb' || version_compare($config['version'] ?? $serverVersion, '8.0.11', '>=')) {
            return 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
        }

        return 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
    }
}
