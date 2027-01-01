<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Events;

use Hypervel\Broadcasting\PendingBroadcast;

trait Dispatchable
{
    /**
     * Dispatch the event with the given arguments.
     */
    public static function dispatch(mixed ...$arguments): void
    {
        event(new static(...$arguments));
    }

    public static function dispatchIf(bool $boolean, mixed ...$arguments): void
    {
        if ($boolean) {
            static::dispatch(...$arguments);
        }
    }

    public static function dispatchUnless(bool $boolean, mixed ...$arguments): void
    {
        if (! $boolean) {
            static::dispatch(...$arguments);
        }
    }

    /**
     * Broadcast the event with the given arguments.
     */
    public static function broadcast(mixed ...$arguments): PendingBroadcast
    {
        return broadcast(new static(...$arguments));
    }
}
