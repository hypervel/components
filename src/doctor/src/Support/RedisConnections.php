<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use Hypervel\Contracts\Redis\ReportsRedisUsage;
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
    public static function usage(): RedisUsage
    {
        $usage = new RedisUsage;
        $usage->cacheStore(Configured::string('cache.default'));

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

        $queue = Configured::string('queue.default');
        foreach ($queue === null ? [] : ActiveDrivers::queueConnections($queue) as $name) {
            if ($name !== 'null' && Configured::string("queue.connections.{$name}.driver") === 'redis') {
                $usage->connectionSetting("queue.connections.{$name}.connection", required: false);
            }
        }

        if (Configured::string('queue.batching.driver') === 'redis') {
            $usage->connectionSetting('queue.batching.redis_connection');
        }

        if (Configured::string('session.driver') === 'redis') {
            $usage->connectionSetting('session.connection', required: false);
        }

        foreach (app()->getProviders(ReportsRedisUsage::class) as $provider) {
            $provider->reportRedisUsage($usage);
        }

        return $usage;
    }

    /**
     * Resolve the Redis connection selected by a configuration key.
     *
     * Follow the selecting driver's validation and defaults.
     */
    public static function name(string $key, bool $required = false): string
    {
        if (str_starts_with($key, 'rate-limiter.stores.')) {
            $name = config()->string($key);

            return $name !== '' ? $name : throw new InvalidArgumentException("The Redis connection [{$key}] must be a non-empty string.");
        }

        if ($key === 'session.connection') {
            $name = config()->nullableString($key);

            return $name === null || $name === '' ? SessionManager::DEFAULT_REDIS_CONNECTION : $name;
        }

        $name = $required ? config()->string($key) : config()->nullableString($key, null);

        return $name === null || $name === '' ? 'default' : $name;
    }

    /**
     * Collect valid connection names and report malformed selectors independently.
     *
     * @return array{0: array<array-key, array<string, null|string>>, 1: array<string, string>}
     */
    public static function resolve(RedisUsage $usage): array
    {
        $stores = [];
        foreach (array_unique($usage->stores) as $root) {
            array_push($stores, ...ActiveDrivers::cacheStores($root));
        }

        $settings = [];
        $dataStores = [];
        foreach (array_unique($stores) as $store) {
            $configuration = Configured::array("cache.stores.{$store}");
            if ($store === 'null' || ($configuration['driver'] ?? null) !== 'redis') {
                continue;
            }

            $key = "cache.stores.{$store}.connection";
            $settings[$key] = false;
            $dataStores[$key] = $store;
            if (isset($configuration['lock_connection'])) {
                $settings["cache.stores.{$store}.lock_connection"] = false;
            }
        }

        $connections = [];
        $failures = [];

        foreach ($settings + $usage->settings as $key => $required) {
            try {
                $connections[self::name($key, $required)][$key] = $dataStores[$key] ?? null;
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
