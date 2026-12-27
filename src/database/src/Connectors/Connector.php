<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

use Exception;
use Hypervel\Database\DetectsLostConnections;
use InvalidArgumentException;
use PDO;
use PDOException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_diff_key;
use function is_int;
use function preg_match;
use function version_compare;

class Connector
{
    use DetectsLostConnections;

    /**
     * The default PDO connection options.
     *
     * @var array<int, mixed>
     */
    protected array $options = [
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    /**
     * Create a new PDO connection.
     *
     * @param array<string, mixed> $config
     * @param array<int, mixed> $options
     *
     * @throws Exception
     */
    public function createConnection(string $dsn, #[SensitiveParameter] array $config, array $options): PDO
    {
        if (isset($config['version'])) {
            throw new InvalidArgumentException('Remove [version] from the database configuration. The driver uses the version reported by PDO.');
        }

        if (($options[PDO::ATTR_ERRMODE] ?? PDO::ERRMODE_EXCEPTION) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('Database connection [options] must use PDO::ERRMODE_EXCEPTION.');
        }

        [$username, $password] = [
            $config['username'] ?? null, $config['password'] ?? null,
        ];

        try {
            return $this->createPdoConnection(
                $dsn,
                $username,
                $password,
                $options
            );
        } catch (Exception $e) {
            return $this->tryAgainIfCausedByLostConnection(
                $e,
                $dsn,
                $username,
                $password,
                $options
            );
        }
    }

    protected function ensureSupportedVersion(string $driver, string $version, string $minimum): void
    {
        // Vendor suffixes such as "-Vitess" compare below the same release in version_compare().
        if (! preg_match('/^\d+(?:\.\d+)*/', $version, $matches) || version_compare($matches[0], $minimum, '<')) {
            throw new InvalidArgumentException("The [{$driver}] driver requires version {$minimum} or later. PDO reported [{$version}].");
        }
    }

    /**
     * Create a new PDO connection instance.
     *
     * @param array<int, mixed> $options
     */
    protected function createPdoConnection(string $dsn, ?string $username, #[SensitiveParameter] ?string $password, array $options): PDO
    {
        try {
            return PDO::connect($dsn, $username, $password, $options);
        } catch (PDOException $exception) {
            // A canceled hooked connect throws the driver's connect failure with the CanceledException as its
            // previous exception. Swoole declined to patch its vendored drivers, and PHP's own pdo_mysql does
            // the same: https://github.com/swoole/swoole-src/pull/6272#issuecomment-5931718685
            $previous = $exception->getPrevious();

            // @phpstan-ignore hypervel.cancellation.exactType (unwraps the driver's direct wrapping of a canceled connect)
            throw $previous instanceof CanceledException ? $previous : $exception;
        }
    }

    /**
     * Handle an exception that occurred during connect execution.
     *
     * @param array<int, mixed> $options
     *
     * @throws Throwable
     */
    protected function tryAgainIfCausedByLostConnection(Throwable $e, string $dsn, ?string $username, #[SensitiveParameter] ?string $password, array $options): PDO
    {
        if ($this->causedByLostConnection($e)) {
            return $this->createPdoConnection($dsn, $username, $password, $options);
        }

        throw $e;
    }

    /**
     * Get the PDO options based on the configuration.
     *
     * @param array<string, mixed> $config
     * @return array<int, mixed>
     */
    public function getOptions(#[SensitiveParameter] array $config): array
    {
        $options = $config['options'] ?? [];

        // The named setting gives way to the same PDO option set explicitly.
        if (isset($config['emulate_prepares'])) {
            $options += [PDO::ATTR_EMULATE_PREPARES => $config['emulate_prepares']];
        }

        return array_diff_key($this->options, $options) + $options;
    }

    /**
     * Get the default PDO connection options.
     *
     * @return array<int, mixed>
     */
    public function getDefaultOptions(): array
    {
        return $this->options;
    }

    /**
     * Set the default PDO connection options.
     *
     * @param array<int, mixed> $options
     */
    public function setDefaultOptions(array $options): void
    {
        $this->options = $options;
    }

    /**
     * Get the configured lock timeout in seconds.
     *
     * @param array<string, mixed> $config
     */
    protected function getLockTimeout(#[SensitiveParameter] array $config): ?int
    {
        if (! isset($config['lock_timeout'])) {
            return null;
        }

        if (! is_int($config['lock_timeout']) || $config['lock_timeout'] < 1) {
            throw new InvalidArgumentException('Database connection [lock_timeout] must be a positive integer.');
        }

        return $config['lock_timeout'];
    }
}
