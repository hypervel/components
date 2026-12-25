<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Broadcasting;

use Hypervel\Broadcasting\AnonymousEvent;
use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\PendingBroadcast;
use UnitEnum;

interface Factory
{
    /**
     * Get a broadcaster implementation by name.
     */
    public function connection(UnitEnum|string|null $name = null): Broadcaster;

    /**
     * Begin broadcasting an event.
     */
    public function event(mixed $event = null): PendingBroadcast;

    /**
     * Queue the given event for broadcast.
     *
     * @param ShouldBroadcast $event
     */
    public function queue(mixed $event): void;

    /**
     * Begin sending an anonymous broadcast to the given channels.
     *
     * @param array<array-key, Channel|string>|Channel|string $channels
     */
    public function on(array|Channel|string $channels): AnonymousEvent;

    /**
     * Begin sending an anonymous broadcast to the given private channel.
     */
    public function private(string $channel): AnonymousEvent;

    /**
     * Begin sending an anonymous broadcast to the given presence channel.
     */
    public function presence(string $channel): AnonymousEvent;
}
