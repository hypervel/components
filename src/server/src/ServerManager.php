<?php

declare(strict_types=1);

namespace Hypervel\Server;

use Hypervel\Support\Attributes\BootOnly;

class ServerManager
{
    /** @var array<string, array{int, mixed}> */
    protected static array $container = [];

    /**
     * Add a server entry to the registry.
     *
     * The registry is process-wide static state populated during server boot
     * (before fork); runtime use mutates state shared across every coroutine
     * in the worker.
     *
     * @param array{int, mixed} $value
     */
    #[BootOnly]
    public static function add(string $name, array $value): void
    {
        static::$container[$name] = $value;
    }

    /**
     * Get a server entry by name.
     */
    public static function get(string $name, mixed $default = null): mixed
    {
        return static::$container[$name] ?? $default;
    }

    /**
     * Determine if a server entry exists.
     */
    public static function has(string $name): bool
    {
        return isset(static::$container[$name]);
    }

    /**
     * Get all registered server entries.
     *
     * @return array<string, array{int, mixed}>
     */
    public static function list(): array
    {
        return static::$container;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$container = [];
    }
}
