<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\ConnectionPool\Exceptions\ConnectionException;
use InvalidArgumentException;
use LogicException;
use Redis;
use RedisCluster;
use RedisException;
use SensitiveParameter;
use Throwable;

use function array_any;
use function array_filter;
use function array_map;
use function array_shift;
use function base64_decode;
use function base64_encode;
use function current;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function swoole_clear_error;

/**
 * Redis Cluster connection using phpredis RedisCluster client.
 */
class PhpRedisClusterConnection extends PhpRedisConnection
{
    /**
     * Prefix marking an encoded all-master scan cursor.
     */
    private const string SCAN_CURSOR_PREFIX = 'hypervel:';

    /**
     * Error reply prefixes that standalone phpredis exposes as false.
     */
    private const array NON_THROWING_ERROR_PREFIXES = [
        'NOSCRIPT',
        'NOQUORUM',
        'NOGOODSLAVE',
        'WRONGTYPE',
        'BUSYGROUP',
        'NOGROUP',
    ];

    /**
     * The default node to use from the cluster.
     *
     * @var null|array{string, int}|string
     */
    protected string|array|null $defaultNode = null;

    /**
     * Reconnect to Redis Cluster.
     *
     * @throws ConnectionException
     */
    public function reconnect(): bool
    {
        $this->defaultNode = null;

        $redis = $this->createRedisCluster();

        try {
            $this->setOptions($redis);
        } catch (Throwable $exception) {
            $this->closeClient($redis);

            throw $exception;
        }

        // RedisCluster handles auth in its constructor, no separate auth call needed.
        // RedisCluster doesn't support select(), no database selection.

        $this->connection = $redis;
        $this->markReconnected();

        if ($this->config['events'] && $this->container->bound('events')) {
            $this->eventDispatcher = $this->container->make('events');
        }

        return true;
    }

    /**
     * Determine if the connection is to a Redis Cluster.
     */
    public function isCluster(): bool
    {
        return true;
    }

    /**
     * Get the master nodes in the cluster.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    public function masters(): array
    {
        // @phpstan-ignore method.notFound (reconnect supplies a cluster client)
        return $this->connection->_masters();
    }

    /**
     * Scan all keys based on the given options.
     *
     * @throws InvalidArgumentException
     */
    protected function callScan(mixed &$cursor, mixed ...$arguments): mixed
    {
        $options = $this->getScanOptions($arguments);

        if (isset($options['node'])) {
            $result = $this->connection->scan(
                $cursor,
                $options['node'],
                $options['match'] ?? '*',
                $options['count'] ?? 10
            );

            if ($result === false) {
                $result = [];
            }

            return $cursor === 0 && empty($result) ? false : [$cursor, $result];
        }

        $masters = $this->masters();

        if (empty($masters)) {
            throw new InvalidArgumentException('No master nodes found in the cluster.');
        }

        // Restore the active node and its untouched phpredis cursor between calls...
        if (is_string($cursor) && str_starts_with($cursor, self::SCAN_CURSOR_PREFIX)) {
            [$scanned, $node, $nodeCursor, $initialCursor] = json_decode(
                // @phpstan-ignore argument.type (the driver encodes its own cursors)
                base64_decode(substr($cursor, strlen(self::SCAN_CURSOR_PREFIX)), true),
                true,
                flags: JSON_THROW_ON_ERROR
            );
        } else {
            $scanned = [];
            $node = null;
            $nodeCursor = $initialCursor = $cursor;
        }

        // Continue with an unscanned master if the active node disappeared during a failover...
        if ($node !== null && ! in_array($node, $masters, true)) {
            $node = null;
            $nodeCursor = $initialCursor;
        }

        while (true) {
            // Advance to the next unscanned master and start its node-local cursor...
            if ($node === null) {
                $node = current(array_filter($masters, fn (array $master): bool => ! in_array($master, $scanned, true)));

                if ($node === false) {
                    $cursor = 0;

                    return false;
                }

                $nodeCursor = $initialCursor;
            }

            $result = $this->connection->scan(
                $nodeCursor,
                $node,
                $options['match'] ?? '*',
                $options['count'] ?? 10
            );

            if ((string) $nodeCursor === '0') {
                $scanned[] = $node;
                $node = null;
            }

            if (! empty($result)) {
                $remainingMasters = array_filter($masters, fn (array $master): bool => ! in_array($master, $scanned, true));

                // Returning the finished native cursor prevents false-only loops from restarting.
                if ($node === null && empty($remainingMasters)) {
                    $cursor = $nodeCursor;

                    return [$cursor, $result];
                }

                $cursor = self::SCAN_CURSOR_PREFIX . base64_encode(json_encode([
                    $scanned, $node, $nodeCursor, $initialCursor,
                ], JSON_THROW_ON_ERROR));

                return [$cursor, $result];
            }

            if ($node !== null) {
                $cursor = self::SCAN_CURSOR_PREFIX . base64_encode(json_encode([
                    $scanned, $node, $nodeCursor, $initialCursor,
                ], JSON_THROW_ON_ERROR));

                return [$cursor, []];
            }
        }
    }

    /**
     * Get server information from the default Cluster node.
     *
     * @return array<string, mixed>|false
     */
    protected function callInfo(string ...$sections): array|false
    {
        /** @var RedisCluster $connection */
        $connection = $this->connection;
        /** @var array<string, mixed>|false $result */
        $result = $connection->info($this->defaultNode(), ...$sections);

        return $result;
    }

    /**
     * Ping the default Cluster node.
     */
    protected function callPing(?string $message = null): bool|string
    {
        if ($message === null) {
            return $this->connection->ping($this->defaultNode());
        }

        return $this->connection->ping($this->defaultNode(), $message);
    }

    /**
     * Evaluate a script and preserve standalone phpredis error semantics.
     */
    protected function callEval(string $script, int $numberOfKeys, mixed ...$arguments): mixed
    {
        $this->connection->clearLastError();

        $result = parent::callEval($script, $numberOfKeys, ...$arguments);

        $this->throwIfStandaloneWouldThrow($result);

        return $result;
    }

    /**
     * Preserve standalone error handling for cached scripts.
     */
    protected function callEvalsha(string $script, int $numkeys, mixed ...$arguments): mixed
    {
        $result = parent::callEvalsha($script, $numkeys, ...$arguments);

        $this->throwIfStandaloneWouldThrow($result);

        return $result;
    }

    /**
     * Prepare a raw command for the node owning its first argument.
     *
     * @param array<int, mixed> $parameters
     * @return array{string, array<int, mixed>}
     */
    protected function prepareExecuteRaw(array $parameters): array
    {
        /** @var string $command */
        $command = array_shift($parameters);
        $route = $parameters[0] ?? $this->defaultNode();

        // Raw multi-key callers remain responsible for placing every key in one slot.
        return ['rawCommand', [$route, $command, ...$parameters]];
    }

    /**
     * Execute a raw command against the node owning its first argument.
     *
     * @param array<int, mixed> $parameters
     */
    protected function callExecuteRaw(array $parameters): mixed
    {
        return $this->normalizeNullReplies(parent::callExecuteRaw($parameters));
    }

    /**
     * Reject an all-master flush inside a single-slot transaction.
     */
    protected function prepareFlushdb(mixed ...$arguments): never
    {
        throw new LogicException('A Redis Cluster transaction cannot flush every master node. Flush the database outside the transaction.');
    }

    /**
     * Flush the selected Redis database on all master nodes.
     */
    protected function callFlushdb(mixed ...$arguments): mixed
    {
        $mode = strtolower((string) ($arguments[0] ?? null));
        $successful = true;

        foreach ($this->masters() as $master) {
            if ($mode === 'async' || $mode === 'sync') {
                $result = $this->connection->rawCommand($master, 'flushdb', $mode);
            } else {
                $result = $this->connection->flushdb($master);
            }

            $successful = $result !== false && $successful;
        }

        return $successful;
    }

    /**
     * Create an exception that preserves standalone phpredis semantics.
     */
    protected function scriptException(string $error): Throwable
    {
        return $this->standaloneWouldThrow($error)
            ? new RedisException($error)
            : parent::scriptException($error);
    }

    /**
     * Normalize RedisCluster's null representation of RESP nil replies.
     */
    protected function normalizeNullReplies(mixed $result): mixed
    {
        if (! is_array($result)) {
            return $result === null ? false : $result;
        }

        return array_map(
            fn (mixed $value): mixed => $this->normalizeNullReplies($value),
            $result,
        );
    }

    /**
     * Restore the exception boundary exposed by standalone phpredis.
     *
     * Both eval and evalsha return false for script errors. Only evalWithShaCache wraps them.
     */
    private function throwIfStandaloneWouldThrow(mixed $result): void
    {
        if ($result !== false || ($error = $this->connection->getLastError()) === null) {
            return;
        }

        // Mirrors phpredis library.c::redis_error_throw(). RedisCluster's variant
        // parser returns false for every TYPE_ERR reply instead of applying this rule.
        if ($this->standaloneWouldThrow($error)) {
            throw new RedisException($error);
        }
    }

    /**
     * Determine whether standalone phpredis throws a Redis error reply.
     */
    protected function standaloneWouldThrow(string $error): bool
    {
        $ordinaryError = str_starts_with($error, 'ERR')
            && ! str_starts_with($error, 'ERR AUTH');

        return ! $ordinaryError
            && ! array_any(
                self::NON_THROWING_ERROR_PREFIXES,
                fn (string $prefix): bool => str_starts_with($error, $prefix),
            );
    }

    /**
     * Create a Redis Cluster connection.
     *
     * @throws ConnectionException
     */
    protected function createRedisCluster(): RedisCluster
    {
        try {
            $parameters = [
                null,
                $this->config['cluster']['seeds'],
                $this->config['timeout'],
                $this->config['read_timeout'],
                false,
                $this->formatClusterPassword(),
            ];

            if ($this->config['scheme'] === 'tls') {
                // RedisCluster needs the context argument to carry TLS to endpoints discovered after bootstrapping.
                $parameters[] = $this->normalizeClusterContext(
                    $this->config['context']
                );
            }

            swoole_clear_error();
            $redis = new PhpRedisClusterClient(...$parameters);
        } catch (Throwable $exception) {
            if ($cancellation = RedisCancellation::cancellationFrom(
                $exception,
                'Connecting to Redis Cluster was canceled.',
            )) {
                throw $cancellation;
            }

            throw new ConnectionException(
                'Connection reconnect failed: ' . $exception->getMessage(),
                previous: $exception,
            );
        }

        return $redis;
    }

    /**
     * Normalize the SSL context for a Redis Cluster connection.
     *
     * RedisCluster::__construct() expects a flat context ['verify_peer' => false, ...].
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    protected function normalizeClusterContext(#[SensitiveParameter] array $context): array
    {
        if (isset($context['ssl']) && is_array($context['ssl'])) {
            return $context['ssl'];
        }

        if (isset($context['stream']) && is_array($context['stream'])) {
            return $context['stream'];
        }

        return $context;
    }

    /**
     * Format the password for the RedisCluster constructor.
     */
    protected function formatClusterPassword(): mixed
    {
        $password = $this->config['password'];
        $username = $this->config['username'];

        return $username !== null && $username !== '' && is_string($password)
            ? [$username, $password]
            : $password;
    }

    /**
     * Return default node to use for cluster.
     *
     * @return array{string, int}|string
     *
     * @throws InvalidArgumentException
     */
    private function defaultNode(): string|array
    {
        return $this->defaultNode ??= $this->masters()[0]
            ?? throw new InvalidArgumentException('Unable to determine default node. No master nodes found in the cluster.');
    }
}
