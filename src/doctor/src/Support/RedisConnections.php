<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Queue\Connectors\SqsConnector;
use Hypervel\Redis\RedisConnection;
use Hypervel\Session\SessionManager;
use Hypervel\Support\Facades\Redis;
use InvalidArgumentException;
use RedisClusterException;
use RedisException;
use RuntimeException;

use function array_push;
use function array_unique;
use function is_array;
use function is_string;
use function str_starts_with;

final class RedisConnections
{
    private static function collectUsage(): RedisUsage
    {
        $usage = new RedisUsage;
        $usage->cacheStore(Configured::string('cache.default'));
        $usage->cacheStore(Configured::string('cache.coordination_store'));
        $usage->cacheLockStore(Configured::string('session.block_store'));

        $pruning = Configured::array('cache.pruning.stale_tags');
        if (($pruning['enabled'] ?? false) === true && is_array($pruning['stores'] ?? null)) {
            foreach ($pruning['stores'] as $store) {
                if (is_string($store)) {
                    $usage->cacheStore($store);
                }
            }
        }

        foreach (Configured::array('auth.passwords') ?? [] as $broker) {
            if (is_array($broker) && ($broker['driver'] ?? null) === 'cache' && is_string($broker['store'] ?? null)) {
                $usage->cacheStore($broker['store']);
            }
        }

        foreach (Configured::array('auth.providers') ?? [] as $provider) {
            if (! is_array($provider) || ($provider['driver'] ?? null) !== 'eloquent') {
                continue;
            }

            $cache = $provider['cache'] ?? null;
            if (is_array($cache) && ($cache['enabled'] ?? false) === true && is_string($cache['store'] ?? null)) {
                $usage->cacheStore($cache['store']);
            }
        }

        $limiter = Configured::string('rate-limiter.default');
        if ($limiter !== null && Configured::string("rate-limiter.stores.{$limiter}.driver") === 'redis') {
            $usage->connectionSetting("rate-limiter.stores.{$limiter}.connection");
        }

        $broadcast = Configured::string('broadcasting.default');
        if ($broadcast !== null && $broadcast !== 'null' && Configured::string("broadcasting.connections.{$broadcast}.driver") === 'redis') {
            $usage->connectionSetting("broadcasting.connections.{$broadcast}.connection", required: false);
        }

        $usage->queueConnection(Configured::string('queue.default'));
        if (app()->bound('queue.routes')) {
            foreach (app('queue.routes')->registeredConnections() as $connection) {
                $usage->queueConnection($connection);
            }
        }

        return $usage;
    }

    /**
     * @return array<string, string> invalid queue settings by connection
     */
    private static function includeQueueDependencies(RedisUsage $usage): array
    {
        $failures = [];
        $queues = [];
        foreach (array_unique($usage->queues) as $root) {
            try {
                array_push($queues, ...ActiveDrivers::queueConnections($root));
            } catch (InvalidArgumentException $exception) {
                $failures["queue.connections.{$root}"] = $exception->getMessage();
            }
        }

        foreach (array_unique($queues) as $name) {
            if ($name === 'null') {
                continue;
            }

            $key = "queue.connections.{$name}";
            $config = Configured::array($key);
            if (($config['driver'] ?? null) === 'redis') {
                $usage->connectionSetting("{$key}.connection", required: false);
            } elseif (($config['driver'] ?? null) === 'sqs') {
                if ((Configured::array("{$key}.overflow")['enabled'] ?? false) === true) {
                    $usage->cacheStore(Configured::string("{$key}.overflow.store"));
                }

                try {
                    $cache = SqsConnector::credentialCacheConfiguration($config);
                } catch (InvalidArgumentException $exception) {
                    $failures[$key] = $exception->getMessage();
                    continue;
                }

                if ($cache['enabled']) {
                    $usage->cacheStore($cache['store']);
                    $usage->cacheStore($cache['fallback_store']);
                }
            }
        }

        if (Configured::string('queue.batching.driver') === 'redis') {
            $usage->connectionSetting('queue.batching.redis_connection');
        }

        return $failures;
    }

    /**
     * Resolve the Redis connection selected by a configuration key.
     *
     * Follow the selecting driver's validation and defaults.
     */
    public static function name(string $key, bool $required = false): string
    {
        $name = match (true) {
            $key === 'session.connection' => config()->nullableString($key) ?? SessionManager::DEFAULT_REDIS_CONNECTION,
            $required => config()->string($key),
            default => config()->nullableString($key, null) ?? 'default',
        };

        return $name !== '' ? $name : throw new InvalidArgumentException("The Redis connection [{$key}] must be a non-empty string.");
    }

    /**
     * Collect valid connection names and report malformed selectors independently.
     *
     * @return array{0: array<array-key, array<string, null|string>>, 1: array<string, string>}
     */
    public static function resolve(): array
    {
        $usage = self::collectUsage();
        $failures = [];
        foreach (app()->getProviders(ReportsRedisUsage::class) as $provider) {
            try {
                $provider->reportRedisUsage($usage);
            } catch (InvalidArgumentException $exception) {
                $failures[$provider::class] = $exception->getMessage();
            }
        }

        $failures += self::includeQueueDependencies($usage);
        if (Configured::string('session.driver') === 'redis') {
            $usage->connectionSetting('session.connection', required: false);
        }

        $cache = app()->make('cache');
        $stores = [];
        foreach ($usage->stores as $root => $usesData) {
            try {
                foreach (ActiveDrivers::cacheStores($cache, (string) $root, locksOnly: ! $usesData) as $store) {
                    $stores[$store] = $usesData || ($stores[$store] ?? false);
                }
            } catch (InvalidArgumentException $exception) {
                $failures["cache.stores.{$root}"] = $exception->getMessage();
            }
        }

        $connections = [];
        foreach ($stores as $store => $usesData) {
            $configuration = $cache->getStoreConfig((string) $store);
            if (($configuration['driver'] ?? null) !== 'redis' || $cache->hasCustomCreator('redis')) {
                continue;
            }

            $lock = isset($configuration['lock_connection']) ? 'lock_connection' : 'connection';
            foreach ($usesData && $lock !== 'connection' ? ['connection', $lock] : [$lock] as $field) {
                $key = "cache.stores.{$store}.{$field}";
                $name = $configuration[$field] ?? 'default';
                if (! is_string($name) || $name === '') {
                    $failures[$key] = "The Redis connection [{$key}] must be a non-empty string.";
                    continue;
                }

                $connections[$name][$key] = $usesData && $field === 'connection' ? (string) $store : null;
            }
        }

        foreach ($usage->settings as $key => $required) {
            try {
                $connections[self::name($key, $required)][$key] ??= null;
            } catch (InvalidArgumentException $exception) {
                $failures[$key] = $exception->getMessage();
            }
        }

        foreach ($usage->connections as [$name, $label]) {
            $connections[$name][$label] ??= null;
        }

        return [$connections, $failures];
    }

    /**
     * Ensure the named Redis connection accepts a PING.
     */
    public static function ensureReachable(string $name, bool $includeName = true): void
    {
        Redis::connection($name)->withConnection(static function (RedisConnection $connection) use ($name, $includeName): void {
            // Clear stale errors so getLastError() describes this PING on the held client.
            $connection->clearLastError();

            $failure = null;
            try {
                if ($connection->ping() !== false) {
                    return;
                }

                $reason = $connection->getLastError();
            } catch (RedisException $exception) {
                if (! str_starts_with($exception->getMessage(), 'ERR ')) {
                    throw $exception;
                }

                $reason = $exception->getMessage();
                $failure = $exception;
            } catch (RedisClusterException $exception) {
                $reason = $connection->getLastError() ?? throw $exception;
                $failure = $exception;
            }

            $subject = $includeName ? "Redis connection [{$name}]" : 'Redis';
            throw new RuntimeException(
                $reason === null ? "{$subject} rejected PING." : "{$subject} rejected PING: {$reason}",
                previous: $failure,
            );
        });
    }
}
