<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Session\Session;
use Hypervel\Support\CarbonImmutable;
use InvalidArgumentException;

use function array_fill;
use function array_fill_keys;
use function array_keys;
use function count;
use function microtime;
use function round;

class SessionStore implements Store
{
    public function __construct(
        public Session $session,
        public string $key = '_cache',
    ) {
    }

    /**
     * Get all of the cached values and their expiration times.
     *
     * @return array<array-key, array{value: mixed, expiresAt: float|int}>
     */
    public function all(): array
    {
        return $this->session->get($this->key, []);
    }

    public function get(string $key): mixed
    {
        $items = $this->all();

        if (! isset($items[$key])) {
            return null;
        }

        if ($this->isExpired($items[$key]['expiresAt'])) {
            unset($items[$key]);
            $this->saveAfterRemoval($items);

            return null;
        }

        return $items[$key]['value'];
    }

    public function many(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $items = $this->all();
        $count = count($items);
        $results = [];
        $now = null;

        foreach ($keys as $key) {
            $expiresAt = $items[$key]['expiresAt'] ?? 0;
            if ($expiresAt > 0 && ($now ??= $this->currentTimestamp()) >= $expiresAt) {
                unset($items[$key]);
            }

            $results[$key] = $items[$key]['value'] ?? null;
        }

        if (count($items) !== $count) {
            $this->saveAfterRemoval($items);
        }

        return $results;
    }

    protected function isExpired(int|float $expiresAt): bool
    {
        return $expiresAt > 0 && $this->currentTimestamp() >= $expiresAt;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        $items = $this->all();
        $items[$key] = [
            'value' => $value,
            'expiresAt' => $this->toTimestamp($seconds),
        ];

        $this->session->put($this->key, $items);

        return true;
    }

    public function putMany(array $values, int $seconds): bool
    {
        if ($values === []) {
            return true;
        }

        $items = $this->all();
        $expiresAt = $this->toTimestamp($seconds);

        foreach ($values as $key => $value) {
            $items[$key] = ['value' => $value, 'expiresAt' => $expiresAt];
        }

        $this->session->put($this->key, $items);

        return true;
    }

    public function add(string $key, mixed $value, ?int $seconds): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Cache add requires positive seconds or null for a permanent entry.');
        }

        $items = $this->all();
        if (isset($items[$key]) && ! $this->isExpired($items[$key]['expiresAt'])) {
            return false;
        }

        $items[$key] = ['value' => $value, 'expiresAt' => $this->toTimestamp($seconds ?? 0)];
        $this->session->put($this->key, $items);

        return true;
    }

    private function currentTimestamp(): float
    {
        return CarbonImmutable::hasTestNow()
            ? CarbonImmutable::now()->getPreciseTimestamp(3) / 1000
            : round(microtime(true), 3);
    }

    protected function toTimestamp(int $seconds): float
    {
        return $seconds > 0 ? $this->currentTimestamp() + $seconds : 0.0;
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): int|false
    {
        $items = $this->all();
        if (! isset($items[$key]) || $this->isExpired($items[$key]['expiresAt'])) {
            $items[$key] = ['value' => $value, 'expiresAt' => 0.0];
        } else {
            $value = Counter::increment($items[$key]['value'], $value);
            if ($value === false) {
                return false;
            }

            $items[$key]['value'] = $value;
        }

        $this->session->put($this->key, $items);

        return $value;
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, 0);
    }

    /**
     * @internal
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, bool>
     */
    public function foreverMany(array $values): array
    {
        return array_fill_keys(array_keys($values), $this->putMany($values, 0));
    }

    public function touch(string $key, int $seconds): bool
    {
        $items = $this->all();
        if (! isset($items[$key]) || $this->isExpired($items[$key]['expiresAt'])) {
            return false;
        }

        $items[$key]['expiresAt'] = $this->toTimestamp($seconds);
        $this->session->put($this->key, $items);

        return true;
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        $items = $this->all();

        if (! isset($items[$key])) {
            return true;
        }

        unset($items[$key]);

        $this->saveAfterRemoval($items);

        return true;
    }

    /**
     * @internal
     *
     * @param list<string> $keys
     * @return list<bool>
     */
    public function forgetManyKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $items = $this->all();
        $count = count($items);

        foreach ($keys as $key) {
            unset($items[$key]);
        }

        if (count($items) !== $count) {
            $this->saveAfterRemoval($items);
        }

        return array_fill(0, count($keys), true);
    }

    /**
     * @param array<array-key, array{value: mixed, expiresAt: float|int}> $items
     */
    private function saveAfterRemoval(array $items): void
    {
        if ($items === []) {
            $this->session->forget($this->key);
        } else {
            $this->session->put($this->key, $items);
        }
    }

    public function flush(): bool
    {
        $this->session->forget($this->key);

        return true;
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return '';
    }
}
