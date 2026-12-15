<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Contracts;

use Hypervel\Reverb\Application;

use function array_keys;
use function array_map;
use function count;
use function time;

abstract class Connection
{
    /**
     * The last time the connection was seen.
     */
    protected ?int $lastSeenAt;

    /**
     * Stores the ping state of the connection.
     */
    protected bool $hasBeenPinged = false;

    /**
     * Indicates if the connection uses control frames.
     */
    protected bool $usesControlFrames = false;

    /**
     * The names of the channels the connection is subscribed to.
     *
     * @var array<array-key, true>
     */
    protected array $channels = [];

    /**
     * Whether the Pusher connection handshake completed.
     */
    protected bool $established = false;

    /**
     * Whether a connection slot was acquired for this connection.
     *
     * Tracked per-connection (not on the Server singleton) so concurrent
     * open() calls in coroutines don't overwrite each other's state.
     */
    protected bool $connectionSlotAcquired = false;

    /**
     * Whether message rate-limiter state was initialized.
     */
    protected bool $rateLimiterInitialized = false;

    /**
     * Whether this connection is being cleaned up after a transport disconnect.
     *
     * Used by disconnect smoothing to distinguish transport-level disconnects
     * (where reconnect flaps should be absorbed) from explicit pusher:unsubscribe
     * messages (which fire webhooks immediately).
     */
    protected bool $disconnecting = false;

    /**
     * Create a new connection instance.
     */
    public function __construct(
        protected WebSocketConnection $connection,
        protected Application $application,
        protected ?string $origin,
    ) {
        $this->lastSeenAt = time();
    }

    /**
     * Get the raw socket connection identifier.
     */
    abstract public function identifier(): string;

    /**
     * Get the normalized socket ID.
     */
    abstract public function id(): string;

    /**
     * Send a message to the connection.
     */
    abstract public function send(string $message): void;

    /**
     * Send a control frame to the connection.
     */
    abstract public function control(int $opcode = WEBSOCKET_OPCODE_PING): void;

    /**
     * Terminate a connection.
     */
    abstract public function terminate(?int $code = null, ?string $reason = null): void;

    /**
     * Get the application the connection belongs to.
     */
    public function app(): Application
    {
        return $this->application;
    }

    /**
     * Get the origin of the connection.
     */
    public function origin(): ?string
    {
        return $this->origin;
    }

    /**
     * Mark the connection as pinged.
     */
    public function ping(): void
    {
        $this->hasBeenPinged = true;
    }

    /**
     * Mark the connection as ponged.
     */
    public function pong(): void
    {
        $this->hasBeenPinged = false;
    }

    /**
     * Get the last time the connection was seen.
     */
    public function lastSeenAt(): ?int
    {
        return $this->lastSeenAt;
    }

    /**
     * Set the connection last seen at timestamp.
     */
    public function setLastSeenAt(int $time): static
    {
        $this->lastSeenAt = $time;

        return $this;
    }

    /**
     * Touch the connection last seen at timestamp.
     */
    public function touch(): static
    {
        $this->setLastSeenAt(time());
        $this->pong();

        return $this;
    }

    /**
     * Get the names of the channels the connection is subscribed to.
     *
     * @return list<string>
     */
    public function channels(): array
    {
        return array_map(strval(...), array_keys($this->channels));
    }

    /**
     * Record that the connection subscribed to the given channel.
     */
    public function addChannel(string $channel): void
    {
        $this->channels[$channel] = true;
    }

    /**
     * Record that the connection unsubscribed from the given channel.
     */
    public function removeChannel(string $channel): void
    {
        unset($this->channels[$channel]);
    }

    /**
     * Determine whether the connection may subscribe to the given channel without exceeding its channel limit.
     */
    public function canSubscribeTo(string $channel): bool
    {
        return isset($this->channels[$channel])
            || count($this->channels) < $this->app()->maxChannelsPerConnection();
    }

    /**
     * Disconnect and unsubscribe from all channels.
     */
    public function disconnect(?int $code = null, ?string $reason = null): void
    {
        $this->terminate($code, $reason);
    }

    /**
     * Determine whether the connection is still active.
     */
    public function isActive(): bool
    {
        return time() < $this->lastSeenAt + $this->app()->pingInterval();
    }

    /**
     * Determine whether the connection is inactive.
     */
    public function isInactive(): bool
    {
        return ! $this->isActive();
    }

    /**
     * Determine whether the connection is stale.
     */
    public function isStale(): bool
    {
        return $this->isInactive() && $this->hasBeenPinged;
    }

    /**
     * Determine whether the connection uses control frames.
     */
    public function usesControlFrames(): bool
    {
        return $this->usesControlFrames;
    }

    /**
     * Mark the connection as using control frames to track activity.
     */
    public function setUsesControlFrames(bool $usesControlFrames = true): static
    {
        $this->usesControlFrames = $usesControlFrames;

        return $this;
    }

    /**
     * Determine whether the connection handshake completed.
     */
    public function isEstablished(): bool
    {
        return $this->established;
    }

    /**
     * Mark the connection as established.
     */
    public function markEstablished(): void
    {
        $this->established = true;
    }

    /**
     * Whether a connection slot was acquired for this connection.
     */
    public function hasAcquiredConnectionSlot(): bool
    {
        return $this->connectionSlotAcquired;
    }

    /**
     * Mark that a connection slot was acquired for this connection.
     */
    public function markConnectionSlotAcquired(): void
    {
        $this->connectionSlotAcquired = true;
    }

    /**
     * Clear the connection slot acquired flag.
     */
    public function clearConnectionSlotAcquired(): void
    {
        $this->connectionSlotAcquired = false;
    }

    /**
     * Determine whether rate-limiter state was initialized.
     */
    public function hasInitializedRateLimiter(): bool
    {
        return $this->rateLimiterInitialized;
    }

    /**
     * Mark the rate limiter as initialized.
     */
    public function markRateLimiterInitialized(): void
    {
        $this->rateLimiterInitialized = true;
    }

    /**
     * Clear the rate-limiter initialized flag.
     */
    public function clearRateLimiterInitialized(): void
    {
        $this->rateLimiterInitialized = false;
    }

    /**
     * Mark the connection as disconnecting (transport closed).
     */
    public function markDisconnecting(): void
    {
        $this->disconnecting = true;
    }

    /**
     * Determine whether the connection is disconnecting.
     */
    public function isDisconnecting(): bool
    {
        return $this->disconnecting;
    }
}
