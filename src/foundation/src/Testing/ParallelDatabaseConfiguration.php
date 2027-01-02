<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConnectionName;
use Hypervel\Support\ConfigurationUrlParser;
use InvalidArgumentException;

use function array_key_exists;
use function is_array;

class ParallelDatabaseConfiguration
{
    /** @param array<string, mixed> $configuration */
    public static function replaceConnection(Repository $config, string $name, array $configuration): void
    {
        $connections = $config->array('database.connections');
        $connections[ConnectionName::parse($name)->base] = $configuration;
        $config->set('database.connections', $connections);
    }

    /**
     * Normalize and validate a database configuration for automatic parallel testing management.
     *
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function normalize(array $configuration): array
    {
        $configuration = (new ConfigurationUrlParser)->parseConfiguration($configuration);
        $isPostgres = ($configuration['driver'] ?? null) === 'pgsql';

        if ($isPostgres && isset($configuration['connect_via_database'])) {
            throw new InvalidArgumentException(
                'PostgreSQL connections using connect_via_database cannot be automatically managed during parallel testing. '
                . 'Remove connect_via_database or run with --without-databases.'
            );
        }

        foreach (['read', 'write'] as $role) {
            $endpoints = $configuration[$role] ?? null;

            if (! is_array($endpoints)) {
                continue;
            }

            foreach (isset($endpoints[0]) ? $endpoints : [$endpoints] as $endpoint) {
                if (! is_array($endpoint)) {
                    continue;
                }

                if (array_key_exists('database', $endpoint) || array_key_exists('url', $endpoint)) {
                    throw new InvalidArgumentException(
                        'Read/write connections with endpoint-specific databases or URLs cannot be automatically managed during parallel testing. '
                        . 'Configure a single database identity or run with --without-databases.'
                    );
                }

                if ($isPostgres && isset($endpoint['connect_via_database'])) {
                    throw new InvalidArgumentException(
                        'PostgreSQL connections using connect_via_database cannot be automatically managed during parallel testing. '
                        . 'Remove connect_via_database or run with --without-databases.'
                    );
                }
            }
        }

        return $configuration;
    }
}
