<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Client;

use Closure;
use Hypervel\Mcp\Client\Contracts\Method;
use Hypervel\Mcp\Client\Contracts\Transport;
use Hypervel\Mcp\Enums\CacheScope;
use Hypervel\Mcp\Server;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Cache;
use SensitiveParameter;

use function hash;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function ksort;
use function min;
use function serialize;

class ResponseCache
{
    public const int MAX_TTL_MS = 86_400_000;

    /**
     * The callback used to resolve an additional scope for private cache entries.
     *
     * @var null|Closure(): ?string
     */
    protected static ?Closure $privateScopeResolver = null;

    /**
     * Create a response cache for the given store and private scope.
     */
    public function __construct(
        public readonly ?string $store = null,
        public readonly ?string $for = null,
    ) {
    }

    /**
     * Retrieve a cached response or remember an eligible server result.
     *
     * @param Method<mixed> $method
     * @param Closure(): array<string, mixed> $fetch
     * @return array<string, mixed>
     */
    public function remember(Method $method, Transport $transport, Closure $fetch): array
    {
        $params = $method->params();

        ksort($params);

        if (! $this->cacheable($method->method(), $params)) {
            return $fetch();
        }

        $recipe = $transport->recipe();
        $repository = Cache::store($this->store);
        $shared = $this->key($recipe, $method->method(), $params, CacheScope::Public);
        $private = $this->key($recipe, $method->method(), $params, CacheScope::Private);

        $cached = $repository->get($private) ?? $repository->get($shared);

        if (is_array($cached)) {
            return $cached;
        }

        $result = $fetch();

        if (Arr::get($result, 'resultType', 'complete') !== 'complete' || filled(Arr::get($result, 'nextCursor'))) {
            return $result;
        }

        // Cache stores use whole seconds; rounding up would outlive the server's TTL.
        $ttlSeconds = intdiv(min((int) (Arr::get($result, 'ttlMs') ?? 0), self::MAX_TTL_MS), 1000);

        if ($ttlSeconds > 0) {
            $repository->put(
                Arr::get($result, 'cacheScope') === CacheScope::Public->value ? $shared : $private,
                $result,
                $ttlSeconds,
            );
        }

        return $result;
    }

    /**
     * Forget both cache scopes for a request whose response is stale.
     *
     * @param Method<mixed> $method
     */
    public function forget(Method $method, Transport $transport): void
    {
        $params = $method->params();
        ksort($params);
        $recipe = $transport->recipe();
        $repository = Cache::store($this->store);

        $repository->forget($this->key($recipe, $method->method(), $params, CacheScope::Private));
        $repository->forget($this->key($recipe, $method->method(), $params, CacheScope::Public));
    }

    /**
     * Determine whether the request permits response caching.
     *
     * @param array<string, mixed> $params
     */
    protected function cacheable(string $method, array $params): bool
    {
        return in_array($method, Server::CACHEABLE_METHODS, true)
            && ! isset($params['cursor'])
            && ! isset($params['inputResponses'])
            && ! isset($params['requestState']);
    }

    /**
     * Build a cache key for the endpoint, request and scope.
     *
     * @param array<string, mixed> $recipe
     * @param array<string, mixed> $params
     */
    protected function key(#[SensitiveParameter] array $recipe, string $method, array $params, CacheScope $scope): string
    {
        $scopeKey = 'public';

        if ($scope === CacheScope::Private) {
            $privateScope = static::$privateScopeResolver !== null
                ? (static::$privateScopeResolver)()
                : null;

            $scopeKey = $privateScope !== null
                ? $this->hash([$privateScope, $this->for, Arr::except($recipe, ['timeoutSeconds'])])
                : $this->hash([$this->for, Arr::except($recipe, ['timeoutSeconds'])]);
        }

        return implode(':', [
            'mcp',
            $this->hash(Arr::only($recipe, ['driver', 'url', 'command', 'args', 'env', 'headers'])),
            $scopeKey,
            $method,
            $this->hash($params),
        ]);
    }

    /**
     * Hash cache inputs, which may include credentials.
     */
    protected function hash(#[SensitiveParameter] mixed $value): string
    {
        return hash('sha256', serialize($value));
    }

    /**
     * Register the callback that resolves an additional scope for private cache keys.
     *
     * The callback persists in shared static state for the worker lifetime and
     * runs on every private cache key calculation across all coroutines.
     *
     * @internal
     *
     * @param null|Closure(): ?string $resolver
     */
    #[BootOnly]
    public static function resolvePrivateScopeUsing(?Closure $resolver): void
    {
        static::$privateScopeResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$privateScopeResolver = null;
    }
}
