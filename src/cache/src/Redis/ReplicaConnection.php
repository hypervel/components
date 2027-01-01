<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis;

use Hypervel\Redis\ClusterReadRouting;
use Hypervel\Redis\RedisCompression;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisSerializer;
use InvalidArgumentException;

use function strcasecmp;

/**
 * @internal
 * @phpstan-import-type ConnectionConfig from RedisConfig
 */
final readonly class ReplicaConnection
{
    public function __construct(
        private RedisConfig $config,
        public string $name,
    ) {
        RedisConfig::validateConnectionName($name);
    }

    /** @return array{cluster: bool, prefix: string} */
    public function resolve(string $primary): array
    {
        $source = $this->config->connectionConfig($primary);
        $reader = $this->config->connectionConfig($this->name);
        $target = "Redis replica_connection [{$this->name}]";
        ($source['options']['read_routing'] ?? ClusterReadRouting::Primary)->requirePrimary($primary, 'Cache');

        $cluster = $source['cluster']['enabled'] ?? false;
        if ($cluster !== ($reader['cluster']['enabled'] ?? false)) {
            throw new InvalidArgumentException("{$target} must use the same Cluster mode as [{$primary}].");
        }

        if ($cluster) {
            if (($reader['options']['read_routing'] ?? ClusterReadRouting::Primary) !== ClusterReadRouting::PrimaryAndReplicas) {
                throw new InvalidArgumentException("{$target} needs options.read_routing set to primary_and_replicas.");
            }
        } else {
            if ($reader['sentinel']['enabled'] ?? false) {
                throw new InvalidArgumentException("{$target} needs a reader endpoint. Sentinel discovers the primary.");
            }

            // RedisConfig normalizes a database on both non-Cluster modes and an endpoint on standalone connections.
            /** @var array{database: int, host: string, port: int, ...}&ConnectionConfig $reader */
            /** @var array{database: int, ...}&ConnectionConfig $source */
            if ($reader['database'] !== $source['database']) {
                throw new InvalidArgumentException("{$target} must use the same database as [{$primary}].");
            }

            if (! ($source['sentinel']['enabled'] ?? false)) {
                /** @var array{host: string, port: int, ...}&ConnectionConfig $source */
                $sameHost = $reader['port'] === 0
                    ? $reader['host'] === $source['host']
                    : strcasecmp($source['host'], $reader['host']) === 0;

                if ($sameHost && $source['port'] === $reader['port']) {
                    throw new InvalidArgumentException("{$target} must point to a separate reader endpoint.");
                }
            }
        }

        foreach ([
            'prefix' => '',
            'serializer' => RedisSerializer::None,
            'compression' => RedisCompression::None,
            'pack_ignore_numbers' => false,
        ] as $key => $default) {
            if (($source['options'][$key] ?? $default) !== ($reader['options'][$key] ?? $default)) {
                throw new InvalidArgumentException("{$target} must use the same options.{$key} as [{$primary}].");
            }
        }

        return ['cluster' => $cluster, 'prefix' => $reader['options']['prefix'] ?? ''];
    }
}
