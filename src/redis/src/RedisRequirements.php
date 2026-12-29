<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use RedisException;

use function is_array;
use function is_string;
use function phpversion;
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
    public static function serverInfo(RedisProxy $redis): array
    {
        return $redis->ensureNotQueueing()->withConnection(static function (RedisConnection $connection): array {
            $info = $connection->info('server');

            if (! is_array($info)) {
                throw new RedisException($connection->getLastError() ?? 'Redis did not return server information.');
            }

            return $info;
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
}
