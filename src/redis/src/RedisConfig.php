<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Config\Repository as OptionRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Redis\Exceptions\InvalidRedisOptionException;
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
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strtolower;

/**
 * @phpstan-type Options array{
 *     read_timeout: float,
 *     prefix?: string,
 *     serializer?: RedisSerializer,
 *     compression?: RedisCompression,
 *     pack_ignore_numbers?: bool,
 *     read_routing?: ClusterReadRouting,
 *     ...<string, mixed>
 * }
 * @phpstan-type ConnectionConfig array{
 *     options: Options,
 *     pool: mixed,
 *     timeout: mixed,
 *     cluster?: array{enabled?: bool, ...}|null,
 *     sentinel?: array{enabled?: bool, ...}|null,
 *     ...<string, mixed>
 * }
 */
class RedisConfig
{
    private const array ENUM_OPTIONS = [
        'backoff_algorithm' => BackoffAlgorithm::class,
        'serializer' => RedisSerializer::class,
        'compression' => RedisCompression::class,
        'read_routing' => ClusterReadRouting::class,
    ];

    private const array INTEGER_OPTIONS = ['max_retries', 'backoff_base', 'backoff_cap', 'tcp_keepalive'];

    private const array BOOLEAN_OPTIONS = ['scan_retry', 'scan_prefix', 'reply_literal', 'pack_ignore_numbers', 'null_multibulk_as_null'];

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
     * @return ConnectionConfig
     */
    public function connectionConfig(string $name): array
    {
        $redisConfig = $this->all();
        $connectionConfig = self::parseConnection($name, $redisConfig);

        $connectionConfig += [
            'scheme' => null,
            'database' => 0,
            'context' => [],
        ];

        $connectionConfig['database'] = Number::tryParseNonNegativeInteger($connectionConfig['database'])
            ?? throw new InvalidArgumentException("The redis connection [{$name}] database must be a non-negative integer.");

        $this->normalizeConnectionConfig($name, $connectionConfig);

        $connectionConfig += [
            'username' => null,
            'password' => null,
            'timeout' => null,
            'options' => [],
            'events' => false,
            'pool' => [],
        ];
        $connectionConfig['options'] = self::resolveOptions($name, $connectionConfig, $this->config->array('database.redis.options'));

        if ($this->eventsOverride !== null) {
            $connectionConfig['events'] = $this->eventsOverride;
        }

        return $connectionConfig;
    }

    private static function isOption(string $key): bool
    {
        return isset(self::ENUM_OPTIONS[$key])
            || in_array($key, self::INTEGER_OPTIONS, true)
            || in_array($key, self::BOOLEAN_OPTIONS, true)
            || in_array($key, ['read_timeout', 'prefix', 'compression_level', 'scan', 'failover'], true);
    }

    /**
     * @internal
     * @param array<string, mixed> $connection
     * @param array<array-key, mixed> $shared
     * @return Options
     */
    public static function resolveOptions(string $name, #[SensitiveParameter] array $connection, array $shared): array
    {
        $configured = array_replace($shared, $connection['options'] ?? []);
        $reader = new OptionRepository($configured);
        $options = $configured + [
            'read_timeout' => 0.0,
            'tcp_keepalive' => 0,
            'max_retries' => 3,
            'backoff_algorithm' => BackoffAlgorithm::DecorrelatedJitter,
            'backoff_base' => 100,
            'backoff_cap' => 1000,
        ];

        foreach ($configured as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidRedisOptionException("Use named Redis options on [{$name}] instead of PhpRedis integer constants.");
            }

            try {
                $options[$key] = match (true) {
                    isset(self::ENUM_OPTIONS[$key]) => $reader->enum($key, self::ENUM_OPTIONS[$key]),
                    in_array($key, self::BOOLEAN_OPTIONS, true) => $reader->boolean($key),
                    in_array($key, self::INTEGER_OPTIONS, true) => Number::tryParseNonNegativeInteger($value)
                        ?? throw new InvalidArgumentException("Option [{$key}] must be a nonnegative integer."),
                    $key === 'prefix' => $reader->string($key),
                    $key === 'compression_level' => $reader->integer($key),
                    $key === 'read_timeout' => (is_float($value) || is_int($value)) && is_finite($value) && $value >= 0
                        ? (float) $value
                        : throw new InvalidArgumentException('Option [read_timeout] must be a nonnegative number of seconds.'),
                    strtolower($key) === 'failover' => throw new InvalidArgumentException('Replace failover with read_routing.'),
                    strtolower($key) === 'scan' => throw new InvalidArgumentException('Replace scan with the scan_retry and scan_prefix boolean options.'),
                    default => throw new InvalidArgumentException("Invalid Redis option [{$key}]. Use lower snake_case option names."),
                };
            } catch (InvalidArgumentException $exception) {
                throw new InvalidRedisOptionException("Redis connection [{$name}]: " . $exception->getMessage(), previous: $exception);
            }
        }

        $cluster = $connection['cluster']['enabled'] ?? false;
        if ($options['tcp_keepalive'] !== 0) {
            if ($cluster) {
                throw new InvalidRedisOptionException("Redis Cluster connection [{$name}] does not support tcp_keepalive. Set it to 0.");
            }
            if (! ($connection['sentinel']['enabled'] ?? false) && $connection['port'] === 0) {
                throw new InvalidRedisOptionException("Redis Unix socket [{$name}] does not support tcp_keepalive. Set it to 0.");
            }
        }
        $routing = $options['read_routing'] ?? ClusterReadRouting::Primary;
        if (! $cluster && $routing !== ClusterReadRouting::Primary) {
            throw new InvalidRedisOptionException("Redis option [read_routing] on [{$name}] requires a Cluster connection unless set to primary.");
        }

        // @TODO Restore replica-only reads once the minimum PhpRedis stops looping on MOVED when no replica is reachable.
        if ($routing === ClusterReadRouting::Replicas) {
            throw new InvalidRedisOptionException("Redis connection [{$name}] cannot use read_routing=replicas because PhpRedis can loop when replicas are unavailable. Use primary_and_replicas if primary reads are acceptable.");
        }

        return $options;
    }

    /** @internal */
    public static function validateContext(#[SensitiveParameter] mixed $context, string $setting = 'Redis subscriber context'): void
    {
        if (! is_array($context)) {
            throw new InvalidArgumentException("{$setting} must be an array.");
        }

        if (array_key_exists('ssl', $context) || array_key_exists('stream', $context)) {
            throw new InvalidArgumentException("{$setting} requires flat TLS options. Remove the ssl or stream wrapper.");
        }
    }

    /** @internal */
    public static function validateConnectionName(string $name): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('Redis connection names cannot be empty. Omit the name to use the default connection.');
        }

        if (in_array($name, ['client', 'options', 'clusters'], true)) {
            throw new InvalidArgumentException("Redis connection name [{$name}] is reserved. Choose a different name.");
        }
    }

    /**
     * Resolve the URL and mode before Horizon chooses a prefix or a pool selects its client.
     *
     * @internal
     * @param array<array-key, mixed> $connections
     * @return array<string, mixed>
     */
    public static function parseConnection(string $name, #[SensitiveParameter] array $connections): array
    {
        self::validateConnectionName($name);
        $connection = $connections[$name] ?? throw new InvalidArgumentException("Redis connection [{$name}] has not been configured.");
        if (! is_array($connection)) {
            throw new InvalidArgumentException("The redis connection [{$name}] must be an array.");
        }

        $connection = (new RedisUrlParser($name))->parseConfiguration($connection);
        if (array_key_exists('options', $connection) && ! is_array($connection['options'])) {
            throw new InvalidArgumentException(sprintf('The redis connection [%s] options must be an array.', $name));
        }

        if (array_key_exists('context', $connection)) {
            self::validateContext($connection['context'], "The redis connection [{$name}] context");
        }

        foreach ($connection as $key => $_) {
            if (! is_string($key)) {
                throw new InvalidRedisOptionException("Use named settings on Redis connection [{$name}]. Put client settings under options.");
            }
            $option = strtolower($key);
            if (self::isOption($option)) {
                $replacement = match ($option) {
                    'scan' => 'options.scan_retry and options.scan_prefix',
                    'failover' => 'options.read_routing',
                    default => "options.{$option}",
                };
                throw new InvalidRedisOptionException("Move [{$key}] on Redis connection [{$name}] to {$replacement}.");
            }
        }

        if (array_key_exists('driver', $connection)) {
            throw new InvalidArgumentException("Remove driver from Redis connection [{$name}]. Set the transport with scheme or the URL scheme.");
        }

        if (array_key_exists('events', $connection) && ! is_bool($connection['events'])) {
            throw new InvalidArgumentException("Redis connection [{$name}] events must be a boolean.");
        }

        foreach (['cluster', 'sentinel'] as $mode) {
            $settings = $connection[$mode] ?? [];
            if (! is_array($settings)) {
                throw new InvalidArgumentException("The redis connection [{$name}] {$mode} config must be an array.");
            }

            if (array_key_exists('enabled', $settings) && ! is_bool($settings['enabled'])) {
                throw new InvalidArgumentException("Redis connection [{$name}] {$mode}.enabled must be a boolean.");
            }
        }

        if (array_key_exists('context', $connection['sentinel'] ?? [])) {
            self::validateContext($connection['sentinel']['context'], "Redis connection [{$name}] sentinel.context");
        }

        if (($connection['cluster']['enabled'] ?? false) && ($connection['sentinel']['enabled'] ?? false)) {
            throw new InvalidArgumentException("The redis connection [{$name}] cannot enable both cluster and sentinel.");
        }

        return $connection;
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

        $clusterConfig = $connectionConfig['cluster'] ?? [];
        if ($clusterConfig['enabled'] ?? false) {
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

        $sentinelConfig = $connectionConfig['sentinel'] ?? [];
        if ($sentinelConfig['enabled'] ?? false) {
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
