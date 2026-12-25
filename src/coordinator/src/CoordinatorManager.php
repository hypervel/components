<?php

declare(strict_types=1);

namespace Hypervel\Coordinator;

class CoordinatorManager
{
    /**
     * A container that is used for storing coordinators.
     *
     * @var array<string, Coordinator>
     */
    protected static array $container = [];

    /**
     * Initialize a coordinator with the given identifier.
     */
    public static function initialize(string $identifier): void
    {
        static::$container[$identifier] = new Coordinator;
    }

    /**
     * Determine whether the coordinator has been initialized.
     */
    public static function has(string $identifier): bool
    {
        return isset(static::$container[$identifier]);
    }

    /**
     * Get a coordinator by its identifier, creating one if it doesn't exist.
     */
    public static function until(string $identifier): Coordinator
    {
        if (! isset(static::$container[$identifier])) {
            static::$container[$identifier] = new Coordinator;
        }

        return static::$container[$identifier];
    }

    /**
     * Remove the coordinator for the identifier without resuming it.
     * Resume its waiters first; coroutines still waiting on it stay blocked.
     */
    public static function clear(string $identifier): void
    {
        unset(static::$container[$identifier]);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        foreach (static::$container as $coordinator) {
            $coordinator->resume();
        }

        static::$container = [];
    }
}
