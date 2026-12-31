<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use SensitiveParameter;

use function is_string;
use function parse_str;
use function parse_url;
use function rawurldecode;
use function realpath;
use function str_starts_with;

class SQLiteDatabase
{
    /**
     * Determine if the database name is a SQLite URI.
     */
    public static function isUri(string $database): bool
    {
        return str_starts_with($database, 'file:');
    }

    /**
     * Determine if the database name resolves to an in-memory database.
     */
    public static function isInMemory(string $database): bool
    {
        return $database === ':memory:' || (static::isUri($database) && self::parseUri($database)['memory']);
    }

    /**
     * Compare configured databases without opening them. Only ordinary paths
     * get the connector's application directory fallback.
     */
    public static function identity(string $database, string $connection, string $basePath): string
    {
        if ($database === ':memory:') {
            return "private-memory:{$connection}";
        }

        if (! static::isUri($database)) {
            return 'file:' . (realpath($database) ?: realpath($basePath . '/' . $database) ?: $database);
        }

        $uri = self::parseUri($database);
        if ($uri['hasVfs']) {
            throw new InvalidArgumentException("Remove the [vfs] option from the SQLite URI on connection [{$connection}] to compare database locations.");
        }

        $path = $uri['path'];

        if ($path === '' || $uri['memory']) {
            return $path !== '' && $uri['shared'] ? "shared-memory:{$path}" : "private-memory:{$connection}";
        }

        return 'file:' . (realpath($path) ?: $path);
    }

    /**
     * @return array{path: string, memory: bool, shared: bool, hasVfs: bool}
     */
    private static function parseUri(string $database): array
    {
        $uri = parse_url($database);
        $path = rawurldecode($uri['path'] ?? '');
        parse_str($uri['query'] ?? '', $parameters);

        return [
            'path' => $path,
            'memory' => $path === ':memory:' || ($parameters['mode'] ?? null) === 'memory' || ($parameters['vfs'] ?? null) === 'memdb',
            'hasVfs' => isset($parameters['vfs']),
            'shared' => ($parameters['cache'] ?? null) === 'shared',
        ];
    }

    /**
     * Determine if a connection configuration resolves to an in-memory SQLite database.
     *
     * Discrete configurations pass through normalization unchanged. Malformed URLs
     * intentionally fail with the database configuration parser's exception.
     *
     * @param array<string, mixed> $configuration
     *
     * @throws InvalidArgumentException
     */
    public static function isInMemoryConfiguration(#[SensitiveParameter] array $configuration): bool
    {
        $configuration = (new ConfigurationUrlParser)->parseConfiguration($configuration);
        $database = $configuration['database'] ?? null;

        return ($configuration['driver'] ?? null) === 'sqlite'
            && is_string($database)
            && static::isInMemory($database);
    }
}
