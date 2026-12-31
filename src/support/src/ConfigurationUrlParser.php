<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

use function array_filter;
use function array_map;
use function array_merge;
use function is_array;
use function is_null;
use function is_string;
use function json_decode;
use function json_last_error;
use function parse_str;
use function parse_url;
use function preg_last_error_msg;
use function preg_replace;
use function rawurldecode;
use function strtolower;
use function substr;

/**
 * @phpstan-type UrlComponents array{scheme?: string, host?: ?string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}
 */
class ConfigurationUrlParser
{
    /**
     * The default driver aliases map.
     */
    protected const array DEFAULT_DRIVER_ALIASES = [
        'mssql' => 'sqlsrv',
        'mysql2' => 'mysql', // RDS
        'postgres' => 'pgsql',
        'postgresql' => 'pgsql',
        'sqlite3' => 'sqlite',
        'redis' => 'tcp',
        'rediss' => 'tls',
        'valkey' => 'tcp',
        'valkeys' => 'tls',
    ];

    /**
     * The drivers aliases map.
     *
     * @var array<string, string>
     */
    protected static array $driverAliases = self::DEFAULT_DRIVER_ALIASES;

    /**
     * Parse the database configuration, hydrating options using a database configuration URL if possible.
     *
     * @param array<string, mixed>|string $config
     * @return array<string, mixed>
     */
    public function parseConfiguration(#[SensitiveParameter] array|string $config): array
    {
        if (is_string($config)) {
            $config = ['url' => $config];
        }

        $url = Arr::pull($config, 'url');

        if ($url === null || $url === '') {
            return $config;
        }

        $rawComponents = $this->parseUrl($url);

        $decodedComponents = array_map(
            static fn (string|int $value): string|int => is_string($value) ? rawurldecode($value) : $value,
            $rawComponents,
        );

        // The sqlite:/// rewrite and read/write URLs use "null" for an omitted host.
        if (($decodedComponents['host'] ?? null) === 'null') {
            $decodedComponents['host'] = null;
        }

        return array_merge(
            $config,
            $this->getPrimaryOptions($decodedComponents),
            $this->getQueryOptions($rawComponents)
        );
    }

    /**
     * Get the primary database connection options.
     *
     * @param UrlComponents $url
     * @return array<string, mixed>
     */
    protected function getPrimaryOptions(#[SensitiveParameter] array $url): array
    {
        return array_filter([
            'driver' => $this->getDriver($url),
            'database' => $this->getDatabase($url),
            'host' => $url['host'] ?? null,
            'port' => $url['port'] ?? null,
            'username' => $url['user'] ?? null,
            'password' => $url['pass'] ?? null,
        ], fn ($value) => ! is_null($value));
    }

    /**
     * Get the database driver from the URL.
     *
     * @param UrlComponents $url
     */
    protected function getDriver(#[SensitiveParameter] array $url): ?string
    {
        if (! isset($url['scheme'])) {
            return null;
        }

        $alias = strtolower($url['scheme']);

        return static::$driverAliases[$alias] ?? $alias;
    }

    /**
     * Get the database name from the URL.
     *
     * @param UrlComponents $url
     */
    protected function getDatabase(#[SensitiveParameter] array $url): ?string
    {
        $path = $url['path'] ?? null;

        return $path && $path !== '/' ? substr($path, 1) : null;
    }

    /**
     * Get all of the additional database options from the query string.
     *
     * @param UrlComponents $url
     * @return array<string, mixed>
     */
    protected function getQueryOptions(#[SensitiveParameter] array $url): array
    {
        $queryString = $url['query'] ?? null;

        if (! $queryString) {
            return [];
        }

        $query = [];

        parse_str($queryString, $query);

        return $this->parseStringsToNativeTypes($query);
    }

    /**
     * Parse the string URL to an array of components.
     *
     * @return array<string, int|string>&UrlComponents
     *
     * @throws InvalidArgumentException
     */
    protected function parseUrl(#[SensitiveParameter] string $url): array
    {
        $url = preg_replace('#^(sqlite3?):///#i', '$1://null/', $url) ?? throw new RuntimeException(preg_last_error_msg());

        $parsedUrl = parse_url($url);

        if ($parsedUrl === false) {
            throw new InvalidArgumentException('The database configuration URL is malformed.');
        }

        return $parsedUrl;
    }

    /**
     * Convert string casted values to their native types.
     */
    protected function parseStringsToNativeTypes(#[SensitiveParameter] mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->parseStringsToNativeTypes(...), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        $parsedValue = json_decode($value, true);

        if (json_last_error() === JSON_ERROR_NONE) {
            return $parsedValue;
        }

        return $value;
    }

    /**
     * Get all of the current drivers' aliases.
     *
     * @return array<string, string>
     */
    public static function getDriverAliases(): array
    {
        return static::$driverAliases;
    }

    /**
     * Add the given driver alias to the driver aliases array.
     *
     * Driver aliases persist in a static property for the worker lifetime
     * and apply to every subsequent configuration URL parse.
     */
    #[BootOnly]
    public static function addDriverAlias(string $alias, string $driver): void
    {
        static::$driverAliases[strtolower($alias)] = $driver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$driverAliases = self::DEFAULT_DRIVER_ALIASES;
    }
}
