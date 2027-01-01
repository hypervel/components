<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Support\Number;
use RedisCluster;
use RedisClusterException;
use RedisException;

use function implode;
use function is_array;
use function is_string;
use function phpversion;
use function str_contains;
use function str_starts_with;
use function trim;
use function version_compare;

class RedisRequirements
{
    public const string MINIMUM_PHPREDIS_VERSION = '6.4.0';

    public const string MINIMUM_REDIS_VERSION = '7.2.0';

    public const string MINIMUM_VALKEY_VERSION = '8.0.0';

    /**
     * Minimum Redis version required for hash field expiration.
     */
    public const string HASH_FIELD_EXPIRATION_REDIS_VERSION = '8.0.0';

    /**
     * Minimum Valkey version required for hash field expiration.
     */
    public const string HASH_FIELD_EXPIRATION_VALKEY_VERSION = '9.0.0';

    /**
     * Check optional installations before constructing a native client.
     */
    public static function ensureClientSupported(): void
    {
        if (($error = self::clientError(phpversion('redis'))) !== null) {
            throw new InvalidRedisConnectionException($error);
        }
    }

    public static function clientError(string|false $version): ?string
    {
        if ($version === false) {
            return 'Install and enable PhpRedis ' . self::MINIMUM_PHPREDIS_VERSION . ' or later.';
        }

        if (version_compare($version, self::MINIMUM_PHPREDIS_VERSION, '<')) {
            return "Upgrade PhpRedis from {$version} to " . self::MINIMUM_PHPREDIS_VERSION . ' or later.';
        }

        return null;
    }

    /**
     * Read server information and any refusal from the same connection.
     *
     * @internal
     * @return array<string, mixed>
     */
    public static function serverInfo(RedisProxy $redis, bool $memory = false): array
    {
        return $redis->ensureNotQueueing()->withConnection(static function (RedisConnection $connection) use ($memory): array {
            $info = $memory ? $connection->info('server', 'memory') : $connection->info('server');

            if (! is_array($info)) {
                throw new RedisException($connection->getLastError() ?? 'Redis did not return server information.');
            }

            return $info;
        });
    }

    /** @internal */
    public static function connectionError(RedisProxy $redis, bool $hashFieldExpiration, bool $indexed): ?string
    {
        if (! $redis->isCluster()) {
            $info = self::serverInfo($redis, memory: $indexed);

            return self::serverError($info, $hashFieldExpiration) ?? ($indexed ? self::tagIndexEvictionError($info) : null);
        }

        return $redis->ensureNotQueueing()->withConnection(static function (RedisConnection $connection) use ($hashFieldExpiration, $indexed): ?string {
            $client = $connection->client();
            if (! $client instanceof RedisCluster || ($nodes = $client->_masters()) === []) {
                throw new RedisClusterException('Cannot check Redis Cluster requirements without a primary node.');
            }

            $errors = [];
            foreach ($nodes as $node) {
                [$host, $port] = $node;
                $address = str_contains($host, ':') ? '[' . trim($host, '[]') . "]:{$port}" : "{$host}:{$port}";
                $client->clearLastError();
                try {
                    $info = $indexed ? $client->info($node, 'server', 'memory') : $client->info($node, 'server');
                } catch (RedisClusterException $exception) {
                    throw new RedisClusterException("{$address}: " . $exception->getMessage(), previous: $exception);
                }

                if (! is_array($info)) {
                    throw new RedisClusterException("{$address}: " . ($client->getLastError() ?: 'Redis did not return server information.'));
                }

                $error = self::serverError($info, $hashFieldExpiration) ?? ($indexed ? self::tagIndexEvictionError($info) : null);
                if ($error !== null) {
                    $errors[] = "{$address}: {$error}";
                }
            }

            return $errors === [] ? null : implode(', ', $errors);
        });
    }

    /**
     * Valkey also reports a Redis compatibility version.
     *
     * @param array<string, mixed> $info
     */
    public static function serverError(array $info, bool $hashFieldExpiration): ?string
    {
        $version = $info['valkey_version'] ?? $info['redis_version'] ?? null;
        if (! is_string($version)) {
            return 'Could not determine Redis/Valkey version from INFO server.';
        }

        if (isset($info['valkey_version'])) {
            $server = 'Valkey';
            $minimum = $hashFieldExpiration ? self::HASH_FIELD_EXPIRATION_VALKEY_VERSION : self::MINIMUM_VALKEY_VERSION;
        } else {
            $server = 'Redis';
            $minimum = $hashFieldExpiration ? self::HASH_FIELD_EXPIRATION_REDIS_VERSION : self::MINIMUM_REDIS_VERSION;
        }

        if (version_compare($version, $minimum, '>=')) {
            return null;
        }

        $feature = $hashFieldExpiration ? 'Hash field expiration' : 'Hypervel';

        return "{$feature} requires {$server} >= {$minimum} (installed: {$version}).";
    }

    /**
     * @internal
     * @param array<string, mixed> $info
     */
    public static function tagIndexEvictionError(array $info): ?string
    {
        $limit = Number::tryParseNonNegativeInteger($info['maxmemory'] ?? null);
        if ($limit === 0) {
            return null;
        }

        $policy = $info['maxmemory_policy'] ?? null;
        if ($limit === null || ! is_string($policy) || $policy === '') {
            return 'Cannot verify tag index protection. Allow INFO memory to report maxmemory and maxmemory_policy.';
        }

        if ($policy === 'noeviction' || str_starts_with($policy, 'volatile-')) {
            return null;
        }

        return "Policy [{$policy}] can evict the tag index before its values. Use noeviction or a volatile-* policy.";
    }
}
