<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Foundation\Application;
use Hypervel\Queue\Connectors\SqsConnector;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisManager;
use Hypervel\Session\SessionManager;
use InvalidArgumentException;
use RedisClusterException;
use RedisException;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_push;
use function array_unique;
use function is_array;
use function is_string;
use function str_starts_with;

final readonly class RedisConnections
{
    public function __construct(
        private Application $app,
        private Repository $config,
        private Configured $configured,
        private ActiveDrivers $drivers,
        private CacheManager $cache,
        private RedisManager $redis,
    ) {
    }

    private function collectUsage(): RedisUsage
    {
        $usage = new RedisUsage;
        $usage->cacheStore($this->configured->string('cache.default'));
        $usage->cacheStore($this->configured->string('cache.coordination_store'));
        $usage->cacheLockStore($this->configured->string('session.block_store'));

        $pruning = $this->configured->array('cache.pruning.stale_tags');
        if (($pruning['enabled'] ?? false) === true && is_array($pruning['stores'] ?? null)) {
            foreach ($pruning['stores'] as $store) {
                if (is_string($store)) {
                    $usage->cacheStore($store);
                }
            }
        }

        foreach ($this->configured->array('auth.passwords') ?? [] as $broker) {
            if (is_array($broker) && ($broker['driver'] ?? null) === 'cache' && is_string($broker['store'] ?? null)) {
                $usage->cacheStore($broker['store']);
            }
        }

        foreach ($this->configured->array('auth.providers') ?? [] as $provider) {
            if (! is_array($provider) || ($provider['driver'] ?? null) !== 'eloquent') {
                continue;
            }

            $cache = $provider['cache'] ?? null;
            if (is_array($cache) && ($cache['enabled'] ?? false) === true && is_string($cache['store'] ?? null)) {
                $usage->cacheStore($cache['store']);
            }
        }

        $limiter = $this->configured->string('rate-limiter.default');
        if ($limiter !== null && $this->configured->string("rate-limiter.stores.{$limiter}.driver") === 'redis') {
            $usage->connectionSetting("rate-limiter.stores.{$limiter}.connection");
        }

        $broadcast = $this->configured->string('broadcasting.default');
        if ($broadcast !== null && $broadcast !== 'null' && $this->configured->string("broadcasting.connections.{$broadcast}.driver") === 'redis') {
            $usage->connectionSetting("broadcasting.connections.{$broadcast}.connection", required: false);
        }

        $usage->queueConnection($this->configured->string('queue.default'));

        return $usage;
    }

    /**
     * @return array<string, string> invalid queue settings by connection
     */
    private function includeQueueDependencies(RedisUsage $usage): array
    {
        $failures = [];
        $queues = [];
        foreach (array_unique($usage->queues) as $root) {
            try {
                array_push($queues, ...$this->drivers->queueConnections($root));
            } catch (InvalidArgumentException $exception) {
                $failures["queue.connections.{$root}"] = $exception->getMessage();
            }
        }

        foreach (array_unique($queues) as $name) {
            if ($name === 'null') {
                continue;
            }

            $key = "queue.connections.{$name}";
            $config = $this->configured->array($key);
            if (($config['driver'] ?? null) === 'redis') {
                $usage->connectionSetting("{$key}.connection", required: false, primary: true);
            } elseif (($config['driver'] ?? null) === 'sqs') {
                if (($this->configured->array("{$key}.overflow")['enabled'] ?? false) === true) {
                    $usage->cacheStore($this->configured->string("{$key}.overflow.store"));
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

        if ($this->configured->string('queue.batching.driver') === 'redis') {
            $usage->connectionSetting('queue.batching.redis_connection', primary: true);
        }

        return $failures;
    }

    /**
     * Resolve the Redis connection selected by a configuration key.
     *
     * Follow the selecting driver's validation and defaults.
     */
    public function name(string $key, bool $required = false): string
    {
        $name = match (true) {
            $key === 'session.connection' => $this->config->nullableString($key) ?? SessionManager::DEFAULT_REDIS_CONNECTION,
            $required => $this->config->string($key),
            default => $this->config->nullableString($key, null) ?? 'default',
        };

        return $name !== '' ? $name : throw new InvalidArgumentException("The Redis connection [{$key}] must be a non-empty string.");
    }

    /**
     * Collect valid connection names and report malformed selectors independently.
     *
     * @return array{0: array<array-key, array<string, array{store: ?string, primary: bool}>>, 1: array<string, string>}
     */
    public function resolve(): array
    {
        $usage = $this->collectUsage();
        $failures = [];
        try {
            foreach ($this->cache->indexedRedisStoreNames() as $store) {
                $usage->cacheStore($store);
            }
        } catch (InvalidArgumentException $exception) {
            $failures['cache.stores'] = $exception->getMessage();
        }

        foreach ($this->app->getProviders(ReportsRedisUsage::class) as $provider) {
            try {
                $provider->reportRedisUsage($usage);
            } catch (InvalidArgumentException $exception) {
                $failures[$provider::class] = $exception->getMessage();
            }
        }

        $failures += $this->includeQueueDependencies($usage);
        if ($this->configured->string('session.driver') === 'redis') {
            $usage->connectionSetting('session.connection', required: false, primary: true);
        }

        $stores = [];
        foreach ($usage->stores as $root => $usesData) {
            try {
                foreach ($this->drivers->cacheStores((string) $root, locksOnly: ! $usesData) as $store) {
                    $stores[$store] = $usesData || ($stores[$store] ?? false);
                }
            } catch (InvalidArgumentException $exception) {
                $failures["cache.stores.{$root}"] = $exception->getMessage();
            }
        }

        $connections = [];
        foreach ($stores as $store => $usesData) {
            $config = $this->cache->getStoreConfig((string) $store);
            if (($config['driver'] ?? null) !== 'redis' || $this->cache->hasCustomCreator('redis')) {
                continue;
            }

            $targets = [];
            if ($usesData || ! isset($config['lock_connection'])) {
                $targets['connection'] = $config['connection'] ?? 'default';
            }
            if (isset($config['lock_connection'])) {
                $targets['lock_connection'] = $config['lock_connection'];
            }
            if ($usesData && isset($config['replica_connection'])) {
                $targets['replica_connection'] = $config['replica_connection'];
            }

            foreach ($targets as $field => $name) {
                $key = "cache.stores.{$store}.{$field}";
                if (! is_string($name) || $name === '') {
                    $failures[$key] = "The Redis connection [{$key}] must be a non-empty string.";
                    continue;
                }
                $connections[$name][$key] = [
                    'store' => $usesData && $field === 'connection' ? (string) $store : null,
                    'primary' => $field !== 'replica_connection',
                ];
            }
        }

        foreach ($usage->settings as $key => $setting) {
            try {
                $connections[$this->name($key, $setting['required'])][$key] = [
                    'store' => null,
                    'primary' => $setting['primary'],
                ];
            } catch (InvalidArgumentException $exception) {
                $failures[$key] = $exception->getMessage();
            }
        }

        foreach ($usage->connections as [$name, $label, $primary]) {
            $connections[$name][$label] = ['store' => null, 'primary' => $primary];
        }

        return [$connections, $failures];
    }

    /**
     * Get the names of the Redis connections that active features select.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException when a selecting setting cannot be resolved
     */
    public function names(): array
    {
        [$connections, $failures] = $this->resolve();

        if ($failures !== []) {
            throw new InvalidArgumentException(Details::failures($failures));
        }

        return array_map(strval(...), array_keys($connections));
    }

    /**
     * Ensure the named Redis connection accepts a PING.
     */
    public function ensureReachable(string $name, bool $includeName = true): void
    {
        $this->redis->connection($name)->withConnection(static function (RedisConnection $connection) use ($name, $includeName): void {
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
