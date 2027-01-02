<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Closure;
use ErrorException;
use Generator;
use Hypervel\ConnectionPool\Exceptions\ConnectionException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Redis\Subscriber\Exceptions\ServerException;
use Hypervel\Redis\Subscriber\Exceptions\SocketException;
use Hypervel\Redis\Subscriber\Subscriber;
use Redis;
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
     * Sentinel can still report the old primary during a promotion.
     *
     * @internal
     * @template T of Redis|Subscriber
     * @param array<string, mixed> $config
     * @param Closure(string, int): T $connect
     * @return T
     */
    public function connectToMaster(#[SensitiveParameter] array $config, Closure $connect): Redis|Subscriber
    {
        $failure = null;
        foreach ($this->masterAddresses($config) as [$host, $port]) {
            $client = null;
            $error = null;
            try {
                swoole_clear_error();
                $client = $connect($host, $port);
                if ($client instanceof Redis) {
                    swoole_clear_error();
                    $role = $client->rawCommand('ROLE');
                    if (! is_array($role)) {
                        throw new RedisException($client->getLastError() ?? 'Redis ROLE failed.');
                    }

                    $primary = ($role[0] ?? null) === 'master';
                } else {
                    $primary = $client->isPrimary();
                }

                if ($primary) {
                    return $client;
                }
            } catch (Throwable $exception) {
                $error = RedisCancellation::cancellationFrom($exception, 'Connecting to the Redis primary was canceled.') ?? $exception;
            }

            if ($client !== null) {
                try {
                    swoole_clear_error();
                    $client->close();
                } catch (Throwable $cleanup) {
                    $error = Coroutine::preferCancellation(
                        $error,
                        RedisCancellation::cancellationFrom($cleanup, 'Closing the Redis connection was canceled.') ?? $cleanup,
                    );
                }
            }

            if ($error === null) {
                continue;
            }

            if (Coroutine::causedByCancellation($error) || EngineCoroutine::isCanceled()
                || ! ($error instanceof ConnectionException || $error instanceof SocketException
                    || $error instanceof ServerException || $error instanceof RedisException || $error instanceof ErrorException)) {
                throw $error;
            }

            $failure = $error;
        }

        throw $failure ?? new InvalidRedisConnectionException('No Sentinel node reported a writable Redis primary.');
    }

    /**
     * @param array<string, mixed> $config
     * @return Generator<int, array{string, int}>
     */
    private function masterAddresses(#[SensitiveParameter] array $config): Generator
    {
        // Subscribers discover the master without borrowing a pooled connection.
        RedisRequirements::ensureClientSupported();

        $sentinel = $config['sentinel'];
        $nodes = $sentinel['nodes'];
        $failures = [];
        $seen = [];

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
                    $options['ssl'] = $context;
                }

                if ($password !== null && $password !== '') {
                    $username = $sentinel['username'];
                    $options['auth'] = $username !== null && $username !== '' && is_string($password)
                        ? [$username, $password]
                        : $password;
                }

                $master = RedisEndpoint::tryParseMaster($this->create($options)->getMasterAddrByName($sentinel['master_name']));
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
                continue;
            }

            if ($master === null) {
                $failures[] = "[{$address}]: master was not resolved";
            } elseif (! isset($seen[$master[0]][$master[1]])) {
                $seen[$master[0]][$master[1]] = true;
                yield $master;
            }
        }

        if ($seen !== []) {
            return;
        }

        throw new InvalidRedisConnectionException(sprintf(
            'Unable to resolve Redis master [%s] from Sentinel nodes: %s.',
            $sentinel['master_name'],
            implode('; ', $failures),
        ));
    }
}
