<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher\Channels;

use Hypervel\Reverb\Contracts\Connection;

class CacheChannel extends Channel
{
    /**
     * Data from last event triggered.
     *
     * @var null|array<string, mixed>
     */
    protected ?array $payload = null;

    /**
     * Send a message to all connections subscribed to the channel.
     *
     * @param array<string, mixed> $payload
     */
    public function broadcast(array $payload, ?Connection $except = null): void
    {
        $this->payload = $payload;

        parent::broadcast($payload, $except);
    }

    /**
     * Broadcast a message triggered from an internal source.
     *
     * @param array<string, mixed> $payload
     */
    public function broadcastInternally(array $payload, ?Connection $except = null): void
    {
        parent::broadcast($payload, $except);
    }

    /**
     * Determine if the channel has a cached payload.
     */
    public function hasCachedPayload(): bool
    {
        return $this->payload !== null;
    }

    /**
     * Get the cached payload.
     *
     * @return null|array<string, mixed>
     */
    public function cachedPayload(): ?array
    {
        return $this->payload;
    }
}
