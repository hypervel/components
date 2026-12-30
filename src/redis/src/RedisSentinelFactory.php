<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use RedisException;
use RedisSentinel;
use SensitiveParameter;
use Throwable;

use function implode;
use function is_array;
use function is_string;
use function shuffle;
use function sprintf;
use function str_starts_with;
use function swoole_clear_error;

class RedisSentinelFactory
{
    /**
     * Create a Redis Sentinel client instance.
     *
     * @param array<string, mixed> $options
     */
    public function create(#[SensitiveParameter] array $options = []): RedisSentinel
    {
        // https://github.com/phpredis/phpredis/blob/develop/sentinel.md#examples-for-version-60-or-later
        return new RedisSentinel($options);
    }

    /**
     * Resolve the current master address.
     *
     * @param array<string, mixed> $config normalized by RedisConfig
     * @return array{0: string, 1: int}
     */
    public function resolveMaster(#[SensitiveParameter] array $config): array
    {
        // Subscribers discover the master without borrowing a pooled connection.
        RedisRequirements::ensureClientSupported();

        $sentinel = $config['sentinel'];
        $nodes = $sentinel['nodes'];
        $failures = [];

        shuffle($nodes);

        foreach ($nodes as $node) {
            $address = "{$node['host']}:{$node['port']}";

            try {
                swoole_clear_error();

                $options = $node + [
                    'connectTimeout' => $sentinel['timeout'],
                    'readTimeout' => $sentinel['read_timeout'],
                ];
                $context = $sentinel['context'];
                $password = $sentinel['password'];

                if ($context !== []) {
                    $options['ssl'] = $this->normalizeContext($context);
                }

                if ($password !== null && $password !== '') {
                    $username = $sentinel['username'];
                    $options['auth'] = $username !== null && $username !== '' && is_string($password)
                        ? [$username, $password]
                        : $password;
                }

                $master = RedisEndpoint::tryParseMaster($this->create($options)->getMasterAddrByName($sentinel['master_name']));
                if ($master !== null) {
                    return $master;
                }

                $failures[] = "[{$address}]: master was not resolved";
            } catch (Throwable $exception) {
                if ($cancellation = RedisCancellation::cancellationFrom(
                    $exception,
                    'Resolving the Redis Sentinel master was canceled.',
                )) {
                    throw $cancellation;
                }

                $reason = isset($options['auth'])
                    && $exception instanceof RedisException
                    && str_starts_with($exception->getMessage(), 'Could not authenticate')
                    ? 'authentication failed'
                    : $exception->getMessage();

                $failures[] = "[{$address}]: {$reason}";
            }
        }

        throw new InvalidRedisConnectionException(sprintf(
            'Unable to resolve Redis master [%s] from Sentinel nodes: %s.',
            $sentinel['master_name'],
            implode('; ', $failures),
        ));
    }

    /**
     * Normalize the SSL context for a Sentinel connection.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function normalizeContext(#[SensitiveParameter] array $context): array
    {
        if (isset($context['ssl']) && is_array($context['ssl'])) {
            return $context['ssl'];
        }

        if (isset($context['stream']) && is_array($context['stream'])) {
            return $context['stream'];
        }

        return $context;
    }
}
