<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Number;
use InvalidArgumentException;
use SensitiveParameter;

use function array_key_exists;
use function array_map;
use function array_replace;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strtolower;

class RedisConfig
{
    /**
     * The worker-wide event enablement override.
     */
    private ?bool $eventsOverride = null;

    /**
     * Create a new redis config helper.
     */
    public function __construct(private Repository $config)
    {
    }

    /**
     * Get a normalized Redis connection configuration.
     *
     * @return array<string, mixed>
     */
    public function connectionConfig(string $name): array
    {
        $redisConfig = $this->all();
        $connectionConfig = $redisConfig[$name] ?? null;

        if (! is_array($connectionConfig)) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] must be an array.', $name));
        }

        $connectionConfig = (new RedisUrlParser)->parseConfiguration($connectionConfig);
        if (array_key_exists('driver', $connectionConfig)) {
            throw new InvalidArgumentException("Remove driver from Redis connection [{$name}]. Set the transport with scheme or the URL scheme.");
        }

        $connectionConfig += [
            'scheme' => null,
            'database' => 0,
            'username' => null,
            'password' => null,
            'timeout' => null,
            'read_timeout' => 0.0,
            'context' => [],
            'options' => [],
            'prefix' => null,
            'events' => false,
            'max_retries' => 3,
            'backoff_algorithm' => 'decorrelated_jitter',
            'backoff_base' => 100,
            'backoff_cap' => 1000,
            'tcp_keepalive' => 0,
            'pool' => [],
        ];

        $connectionConfig['database'] = Number::tryParseNonNegativeInteger($connectionConfig['database'])
            ?? throw new InvalidArgumentException("The redis connection [{$name}] database must be a non-negative integer.");

        $this->normalizeConnectionConfig($name, $connectionConfig);

        $sharedOptions = $redisConfig['options'];
        if (! is_array($sharedOptions)) {
            throw new InvalidArgumentException('The redis options config must be an array.');
        }

        $connectionOptions = $connectionConfig['options'];
        if (! is_array($connectionOptions)) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] options must be an array.', $name));
        }

        $connectionConfig['options'] = array_replace($sharedOptions, $connectionOptions);

        if (isset($connectionConfig['prefix'])) {
            $connectionConfig['options']['prefix'] = $connectionConfig['prefix'];
        }

        if ($this->eventsOverride !== null) {
            $connectionConfig['events'] = $this->eventsOverride;
        }

        return $connectionConfig;
    }

    /**
     * Enable Redis command events.
     *
     * On the shared config, the override affects every subsequently assembled
     * connection config.
     */
    #[BootOnly(whenShared: true)]
    public function enableEvents(): void
    {
        $this->eventsOverride = true;
    }

    /**
     * Disable Redis command events.
     *
     * On the shared config, the override affects every subsequently assembled
     * connection config.
     */
    #[BootOnly(whenShared: true)]
    public function disableEvents(): void
    {
        $this->eventsOverride = false;
    }

    /**
     * Get all Redis config.
     *
     * @return array<string, mixed>
     */
    private function all(): array
    {
        $redisConfig = $this->config->array('database.redis');

        if (array_key_exists('client', $redisConfig) && $redisConfig['client'] !== 'phpredis') {
            throw new InvalidArgumentException('The phpredis Redis client is the only supported client.');
        }

        if (array_key_exists('clusters', $redisConfig)) {
            throw new InvalidArgumentException(
                'The redis.clusters configuration is not supported. Configure cluster settings on a named Redis connection.'
            );
        }

        return $redisConfig;
    }

    /**
     * @param array<string, mixed> $connectionConfig
     */
    private function normalizeConnectionConfig(string $name, #[SensitiveParameter] array &$connectionConfig): void
    {
        $scheme = $connectionConfig['scheme'];

        if ($scheme !== null && (! is_string($scheme) || ! in_array($scheme, ['tcp', 'tls'], true))) {
            throw new InvalidArgumentException(sprintf(
                'The redis connection [%s] scheme must be tcp or tls.',
                $name,
            ));
        }

        if (! is_array($connectionConfig['context'])) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] context must be an array.', $name));
        }

        $clusterConfig = $connectionConfig['cluster'] ?? [];
        if (! is_array($clusterConfig)) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] cluster config must be an array.', $name));
        }

        $sentinelConfig = $connectionConfig['sentinel'] ?? [];
        if (! is_array($sentinelConfig)) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] sentinel config must be an array.', $name));
        }

        $clusterEnabled = (bool) ($clusterConfig['enabled'] ?? false);
        $sentinelEnabled = (bool) ($sentinelConfig['enabled'] ?? false);

        if ($clusterEnabled && $sentinelEnabled) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] cannot enable both cluster and sentinel.', $name));
        }

        if ($clusterEnabled) {
            if ($connectionConfig['database'] !== 0) {
                throw new InvalidArgumentException("Redis Cluster only supports database 0. Check the database setting for connection [{$name}].");
            }
            unset($connectionConfig['database']);

            $seeds = $clusterConfig['seeds'] ?? null;
            if (! is_array($seeds) || $seeds === []) {
                throw new InvalidArgumentException(sprintf('The redis connection [%s] cluster seeds must be a non-empty array.', $name));
            }

            [$connectionConfig['scheme'], $clusterConfig['seeds']] = $this->normalizeClusterSeeds(
                $name,
                $seeds,
                $scheme,
                $connectionConfig['context'] !== [],
            );
            $connectionConfig['cluster'] = $clusterConfig;

            return;
        }

        $connectionConfig['name'] ??= null;

        if ($sentinelEnabled) {
            $connectionConfig['sentinel'] = $this->normalizeSentinelConfig($name, $sentinelConfig);

            return;
        }

        $this->normalizeStandaloneEndpoint($name, $connectionConfig);
    }

    /**
     * @param array<array-key, mixed> $sentinel
     * @return array<array-key, mixed>
     */
    private function normalizeSentinelConfig(string $name, #[SensitiveParameter] array $sentinel): array
    {
        $nodes = $sentinel['nodes'] ?? null;
        if (! is_array($nodes) || $nodes === []) {
            throw new InvalidArgumentException("The redis connection [{$name}] sentinel nodes must be a non-empty array.");
        }

        $endpoints = [];
        foreach ($nodes as $node) {
            $endpoint = RedisEndpoint::tryParseNode($node);
            if ($endpoint === null || ! in_array($endpoint['scheme'], [null, 'tcp', 'tls'], true)) {
                $position = count($endpoints) + 1;
                throw new InvalidArgumentException("Redis connection [{$name}] sentinel node {$position} requires host:port (1–65535) with optional tcp:// or tls://. Bracket IPv6 addresses and configure credentials separately.");
            }

            $endpoints[] = [
                'host' => $endpoint['scheme'] === null ? $endpoint['host'] : "{$endpoint['scheme']}://{$endpoint['host']}",
                'port' => $endpoint['port'],
            ];
        }

        $masterName = $sentinel['master_name'] ?? null;
        if (! is_string($masterName) || $masterName === '') {
            throw new InvalidArgumentException("The redis connection [{$name}] sentinel master name must be configured.");
        }

        $sentinel['nodes'] = $endpoints;

        return $sentinel + [
            'username' => null,
            'password' => null,
            'timeout' => 0.0,
            'read_timeout' => 0.0,
            'context' => [],
        ];
    }

    /** @param array<string, mixed> $connectionConfig */
    private function normalizeStandaloneEndpoint(string $name, #[SensitiveParameter] array &$connectionConfig): void
    {
        if (! array_key_exists('host', $connectionConfig) || ! array_key_exists('port', $connectionConfig)) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] must define host and port.', $name));
        }

        $host = $connectionConfig['host'];
        if (! is_string($host) || $host === '') {
            throw new InvalidArgumentException("The redis connection [{$name}] host must be a non-empty string.");
        }

        $scheme = $connectionConfig['scheme'];
        if (str_starts_with($host, '/')) {
            if ($scheme !== null || Number::tryParseNonNegativeInteger($connectionConfig['port']) !== 0) {
                throw new InvalidArgumentException("The redis connection [{$name}] must use port 0 and no scheme for a Unix socket.");
            }

            $connectionConfig['port'] = 0;

            return;
        }

        if (str_contains($host, '://')) {
            [$transport, $host] = explode('://', $host, 2);
            $transport = strtolower($transport);
            if (! in_array($transport, ['tcp', 'tls'], true) || ($scheme !== null && $scheme !== $transport)) {
                throw new InvalidArgumentException("The redis connection [{$name}] host must use tcp or tls and match the configured scheme.");
            }

            $connectionConfig['scheme'] = $transport;
        }

        $connectionConfig['host'] = RedisEndpoint::tryParseHost($host)
            ?? throw new InvalidArgumentException("The redis connection [{$name}] host is invalid. Set the port and credentials separately.");
        $connectionConfig['port'] = RedisEndpoint::tryParsePort($connectionConfig['port'])
            ?? throw new InvalidArgumentException("The redis connection [{$name}] port must be an integer from 1 to 65535.");
    }

    /**
     * @param array<array-key, mixed> $seeds
     * @return array{string, array<array-key, string>}
     */
    private function normalizeClusterSeeds(string $name, #[SensitiveParameter] array $seeds, ?string $scheme, bool $hasContext): array
    {
        $transport = $hasContext ? 'tls' : $scheme;
        $endpoints = [];

        foreach ($seeds as $key => $seed) {
            $node = RedisEndpoint::tryParseNode($seed);
            if ($node === null || ! in_array($node['scheme'], [null, 'tcp', 'tls'], true)) {
                $position = count($endpoints) + 1;
                throw new InvalidArgumentException("Redis connection [{$name}] cluster seed {$position} requires host:port (1–65535) with optional tcp:// or tls://. Bracket IPv6 addresses.");
            }

            $transport ??= $node['scheme'];
            if (($scheme !== null && $scheme !== $transport) || ($node['scheme'] !== null && $node['scheme'] !== $transport)) {
                throw new InvalidArgumentException(sprintf(
                    'The redis connection [%s] cluster transport is inconsistent. PhpRedis applies one stream context to every discovered node; use a single tcp or tls transport across scheme, context, and seeds.',
                    $name,
                ));
            }

            $endpoints[$key] = "{$node['host']}:{$node['port']}";
        }

        $transport ??= 'tcp';

        return [$transport, array_map(static fn (string $endpoint): string => "{$transport}://{$endpoint}", $endpoints)];
    }
}
