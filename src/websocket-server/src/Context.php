<?php

declare(strict_types=1);

namespace Hypervel\WebSocketServer;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Support\Arr;
use RuntimeException;

use function is_int;
use function sprintf;

class Context
{
    public const string FD = 'ws.fd';

    /** @var array<int, array<array-key, mixed>> */
    protected static array $storage = [];

    /**
     * Set a value in the WebSocket context.
     */
    public static function set(string $id, mixed $value): mixed
    {
        $fd = self::currentFd();
        $key = sprintf('%d.%s', $fd, $id);
        data_set(self::$storage, $key, $value);
        return $value;
    }

    /**
     * Get a value from the WebSocket context.
     */
    public static function get(string $id, mixed $default = null, ?int $fd = null): mixed
    {
        $fd ??= self::currentFd();
        $key = sprintf('%d.%s', $fd, $id);
        return data_get(self::$storage, $key, $default);
    }

    /**
     * Determine if a value exists in the WebSocket context.
     */
    public static function has(string $id, ?int $fd = null): bool
    {
        $fd ??= self::currentFd();
        $key = sprintf('%d.%s', $fd, $id);

        return Arr::has(self::$storage, $key);
    }

    /**
     * Remove a value from the WebSocket context.
     */
    public static function forget(string $id): void
    {
        $fd = self::currentFd();
        $key = sprintf('%d.%s', $fd, $id);

        Arr::forget(self::$storage, $key);
    }

    /**
     * Release all context data for a file descriptor.
     */
    public static function release(?int $fd = null): void
    {
        $fd ??= self::currentFd();
        unset(self::$storage[$fd]);
    }

    /**
     * Copy context data from another file descriptor into the current one.
     *
     * Merges into the current FD's context — existing values that are
     * not in the source are preserved. Matching keys are overwritten.
     *
     * @param array<string> $keys
     */
    public static function copyFrom(int $fromFd, array $keys = []): void
    {
        $fd = self::currentFd();

        if (! isset(self::$storage[$fromFd])) {
            return;
        }

        $from = self::$storage[$fromFd];

        if ($keys === []) {
            foreach ($from as $key => $value) {
                self::$storage[$fd][$key] = $value;
            }

            return;
        }

        self::$storage[$fd] ??= [];

        foreach ($keys as $key) {
            if (Arr::has($from, $key)) {
                data_set(self::$storage[$fd], $key, data_get($from, $key));
            }
        }
    }

    /**
     * Override a value in the WebSocket context using a callback.
     */
    public static function override(string $id, Closure $closure): mixed
    {
        $value = null;
        if (self::has($id)) {
            $value = self::get($id);
        }
        $value = $closure($value);
        self::set($id, $value);
        return $value;
    }

    /**
     * Get a value from the context, or set and return a default.
     */
    public static function getOrSet(string $id, mixed $value): mixed
    {
        if (! self::has($id)) {
            return self::set($id, value($value));
        }
        return self::get($id);
    }

    /**
     * Get the entire context storage.
     *
     * @return array<int, array<array-key, mixed>>
     */
    public static function getStorage(): array
    {
        return self::$storage;
    }

    /**
     * Get the file descriptor of the current connection.
     *
     * @throws RuntimeException
     */
    protected static function currentFd(): int
    {
        $fd = CoroutineContext::get(self::FD);

        // A fallback bucket would be shared by every caller that has no connection.
        if (! is_int($fd)) {
            throw new RuntimeException('The WebSocket context is only available in a coroutine that belongs to a connection.');
        }

        return $fd;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$storage = [];
    }
}
