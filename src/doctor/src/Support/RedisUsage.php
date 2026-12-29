<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use Hypervel\Contracts\Container\Transient;

class RedisUsage implements Transient
{
    /** @var list<string> */
    public private(set) array $stores = [];

    /** @var array<string, bool> */
    public private(set) array $settings = [];

    /** @var list<array{string, string}> */
    public private(set) array $connections = [];

    /**
     * Null and empty names add no store because Doctor already checks the default.
     */
    public function cacheStore(?string $store): void
    {
        if ($store !== null && $store !== '') {
            $this->stores[] = $store;
        }
    }

    /**
     * Optional settings select the default connection when absent or null.
     */
    public function connectionSetting(string $key, bool $required = true): void
    {
        $this->settings[$key] = $required;
    }

    public function connection(string $name, string $label): void
    {
        $this->connections[] = [$name, $label];
    }
}
