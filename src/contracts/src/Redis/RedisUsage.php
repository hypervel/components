<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Redis;

use Hypervel\Contracts\Container\Transient;

final class RedisUsage implements Transient
{
    /** @var array<array-key, bool> whether the store is used for data as well as locks */
    public private(set) array $stores = [];

    /** @var list<string> */
    public private(set) array $queues = [];

    /** @var array<string, array{required: bool, primary: bool}> */
    public private(set) array $settings = [];

    /** @var list<array{string, string, bool}> */
    public private(set) array $connections = [];

    /**
     * Null and empty names add no store because Doctor already checks the default.
     */
    public function cacheStore(?string $store): void
    {
        if ($store !== null && $store !== '') {
            $this->stores[$store] = true;
        }
    }

    public function cacheLockStore(?string $store): void
    {
        if ($store !== null && $store !== '') {
            $this->stores[$store] ??= false;
        }
    }

    /**
     * Doctor already follows the default queue.
     */
    public function queueConnection(?string $connection): void
    {
        if ($connection !== null && $connection !== '') {
            $this->queues[] = $connection;
        }
    }

    /**
     * Optional settings select the default connection when absent or null.
     */
    public function connectionSetting(string $key, bool $required = true, bool $primary = false): void
    {
        $this->settings[$key] = [
            'required' => $required || ($this->settings[$key]['required'] ?? false),
            'primary' => $primary || ($this->settings[$key]['primary'] ?? false),
        ];
    }

    public function connection(string $name, string $label, bool $primary = false): void
    {
        $this->connections[] = [$name, $label, $primary];
    }
}
