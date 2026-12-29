<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use RedisException;
use RedisSentinel;
use SensitiveParameter;
use Throwable;

use function array_diff_key;
use function ctype_digit;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function parse_url;
use function shuffle;
use function sprintf;
use function str_contains;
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
     * @param array<string, mixed> $config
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
            $hasScheme = str_contains($node, '://');
            $resolved = parse_url($hasScheme ? $node : "tcp://{$node}");

            if (! is_array($resolved)
                || ! isset($resolved['host'], $resolved['port'])) {
                $failures[] = "[{$node}]: invalid node";
                continue;
            }

            if (array_diff_key($resolved, ['scheme' => true, 'host' => true, 'port' => true]) !== []) {
                $failures[] = "[{$node}]: unsupported node format";
                continue;
            }

            if (str_contains($resolved['host'], ':')
                && ! str_starts_with($resolved['host'], '[')) {
                $failures[] = "[{$node}]: IPv6 node addresses must be bracketed, for example [::1]:26379";
                continue;
            }

            try {
                swoole_clear_error();

                $options = [
                    'host' => $hasScheme
                        // @phpstan-ignore offsetAccess.notFound (the parsed node includes an explicit or prefixed scheme)
                        ? "{$resolved['scheme']}://{$resolved['host']}"
                        : $resolved['host'],
                    'port' => (int) $resolved['port'],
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

                $master = $this->create($options)->getMasterAddrByName(
                    $sentinel['master_name']
                );

                if (is_array($master)
                    && isset($master[0], $master[1])
                    && is_string($master[0])
                    && $master[0] !== ''
                    && (is_int($master[1]) || (is_string($master[1]) && ctype_digit($master[1])))) {
                    return [$master[0], (int) $master[1]];
                }

                $failures[] = "[{$node}]: master was not resolved";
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

                $failures[] = "[{$node}]: {$reason}";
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
