<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Cache;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Throwable;

class TenancyCache
{
    /**
     * Create the tenancy cache.
     */
    public function __construct(
        protected CacheFactory $cache,
        protected Repository $config,
        protected ExceptionHandler $exceptions,
    ) {
    }

    /**
     * Read a cache value while preserving database availability.
     */
    public function get(string $key): mixed
    {
        try {
            return $this->store()->get($key);
        } catch (Throwable $throwable) {
            $this->exceptions->report($throwable);

            return null;
        }
    }

    /**
     * Write a cache value while preserving database availability.
     */
    public function put(string $key, mixed $value, int $ttl): void
    {
        try {
            if (! $this->store()->put($key, $value, $ttl)) {
                $this->exceptions->report(
                    new TenancyException("Unable to write tenancy cache key [{$key}]."),
                );
            }
        } catch (Throwable $throwable) {
            $this->exceptions->report($throwable);
        }
    }

    /**
     * Forget a cache value while preserving database availability.
     */
    public function forget(string $key): void
    {
        try {
            // A false result may only mean the key was already absent.
            $this->store()->forget($key);
        } catch (Throwable $throwable) {
            $this->exceptions->report($throwable);
        }
    }

    /**
     * Return the positive cache lifetime.
     */
    public function ttl(): int
    {
        return $this->config->integer('tenancy.cache.ttl');
    }

    /**
     * Return the negative cache lifetime.
     */
    public function negativeTtl(): int
    {
        return $this->config->integer('tenancy.cache.negative_ttl');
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
