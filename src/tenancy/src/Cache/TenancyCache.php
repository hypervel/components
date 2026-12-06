<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Cache;

use Closure;
use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Throwable;

use function array_unique;

class TenancyCache
{
    /**
     * Create the tenancy cache.
     */
    public function __construct(
        protected CacheFactory $cache,
        protected Repository $config,
        protected ExceptionHandler $exceptions,
        protected ModelCacheCoordinator $coordinator,
    ) {
    }

    /**
     * Validate the configured cache topology before serving requests.
     */
    public function validateStore(): void
    {
        $this->coordinator->ensureSupportedStore($this->store()->getStore());
    }

    /**
     * Determine whether the source should bypass the shared cache and request memo.
     */
    public function hasApplicableTransaction(Closure $source): bool
    {
        return $this->coordinator->hasApplicableTransaction($source);
    }

    /**
     * Retrieve or fill a lookup entry.
     *
     * A cache outage may fall back to the source. Never repeat a failed source
     * query, or one that already succeeded before a cache publication failed.
     */
    public function remember(string $key, Closure $source, Closure $read): mixed
    {
        $started = false;
        $finished = false;
        $value = null;

        try {
            return $this->coordinator->fill(
                $this->store(),
                $source,
                $key,
                $this->config->integer('tenancy.cache.ttl'),
                static function () use ($read, &$started, &$finished, &$value): mixed {
                    $started = true;
                    $value = $read();
                    $finished = true;

                    return $value;
                },
                nullTtl: $this->config->integer('tenancy.cache.negative_ttl'),
            );
        } catch (Throwable $exception) {
            if ($exception instanceof UnsupportedModelCacheStoreException
                || Coroutine::causedByCancellation($exception) || ($started && ! $finished)) {
                throw $exception;
            }

            $this->exceptions->report($exception);

            return $finished ? $value : $read();
        }
    }

    /**
     * Invalidate each distinct key, preserving the first backend failure.
     *
     * @param list<string> $keys
     */
    public function forget(array $keys): void
    {
        $failure = null;
        foreach (array_unique($keys) as $key) {
            try {
                $this->coordinator->invalidate($this->store(), $key);
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Return the currently configured cache store.
     */
    protected function store(): CacheRepository
    {
        return $this->cache->store(
            $this->config->string('tenancy.cache.store'),
        );
    }
}
