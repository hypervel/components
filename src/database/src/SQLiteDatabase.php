<?php

declare(strict_types=1);

namespace Hypervel\Database;

use InvalidArgumentException;
use SensitiveParameter;

use function array_pad;
use function explode;
use function is_string;
use function parse_str;
use function rawurldecode;
use function str_starts_with;
use function strlen;
use function substr;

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
        if ($database === ':memory:') {
            return true;
        }

        if (! static::isUri($database)) {
            return false;
        }

        [$path, $query] = array_pad(
            explode('?', substr($database, strlen('file:')), 2),
            2,
            null
        );

        if (rawurldecode($path) === ':memory:') {
            return true;
        }

        parse_str($query ?? '', $parameters);

        return ($parameters['mode'] ?? null) === 'memory';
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
