<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher\Managers;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Reverb\Application;
use Hypervel\Reverb\Contracts\Connection;
use Hypervel\Reverb\Protocols\Pusher\Channels\Channel;
use Hypervel\Reverb\Protocols\Pusher\Channels\ChannelBroker;
use Hypervel\Reverb\Protocols\Pusher\Channels\ChannelConnection;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager as ChannelManagerInterface;
use Hypervel\Support\Arr;
use Throwable;

class ArrayChannelManager implements ChannelManagerInterface
{
    /**
     * The underlying array of applications and their channels.
     *
     * @var array<array-key, array<array-key, Channel>>
     */
    protected array $applications = [];

    /**
     * Get a scoped channel manager for the given application.
     */
    public function for(Application $application): ScopedChannelManager
    {
        return new ScopedChannelManager($application, $this);
    }

    /**
     * Get the channels for an application, optionally filtered by name.
     *
     * @return ($channel is null ? array<array-key, Channel> : null|Channel)
     */
    public function channels(string $appId, ?string $channel = null): Channel|array|null
    {
        $channels = $this->applications[$appId] ?? [];

        if (isset($channel)) {
            return $channels[$channel] ?? null;
        }

        return $channels;
    }

    /**
     * Determine whether the given channel exists for the application.
     */
    public function channelExists(string $appId, string $channel): bool
    {
        return isset($this->applications[$appId][$channel]);
    }

    /**
     * Find the given channel for the application.
     */
    public function findChannel(string $appId, string $channel): ?Channel
    {
        return $this->channels($appId, $channel);
    }

    /**
     * Find the given channel or create it if it doesn't exist.
     *
     * Note: ChannelCreated event dispatch is handled by Channel::subscribe()
     * via SharedState, not here.
     */
    public function findOrCreateChannel(string $appId, string $channelName): Channel
    {
        if ($channel = $this->findChannel($appId, $channelName)) {
            return $channel;
        }

        $channel = ChannelBroker::create($channelName);

        $this->applications[$appId][$channel->name()] = $channel;

        return $channel;
    }

    /**
     * Get all connections for the given channels.
     *
     * @return array<string, ChannelConnection>
     */
    public function channelConnections(string $appId, ?string $channel = null): array
    {
        $channels = Arr::wrap($this->channels($appId, $channel));
        $connections = [];

        foreach ($channels as $channel) {
            foreach ($channel->connections() as $identifier => $connection) {
                // Prefer connections with user data when a socket has multiple channel subscriptions...
                if (! isset($connections[$identifier])
                    || ($connections[$identifier]->data('user_id') === null && $connection->data('user_id') !== null)) {
                    $connections[$identifier] = $connection;
                }
            }
        }

        return $connections;
    }

    /**
     * Find a connection by its socket ID.
     */
    public function findConnection(string $appId, string $socketId): ?ChannelConnection
    {
        foreach ($this->channels($appId) as $channel) {
            if ($connection = $channel->findById($socketId)) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * Unsubscribe a connection from all channels for the application.
     */
    public function unsubscribeFromAllChannels(string $appId, Connection $connection): void
    {
        $exception = null;

        // A failed unsubscription must not leave the connection in later channels.
        foreach ($connection->channels() as $channel) {
            try {
                $this->findChannel($appId, $channel)?->unsubscribe($connection);
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Remove the given channel from the application.
     *
     * Note: ChannelRemoved event dispatch is handled by Channel::unsubscribe()
     * via SharedState, not here.
     */
    public function removeChannel(string $appId, Channel $channel): void
    {
        if (($this->applications[$appId][$channel->name()] ?? null) !== $channel) {
            return;
        }

        unset($this->applications[$appId][$channel->name()]);

        if ($this->applications[$appId] === []) {
            unset($this->applications[$appId]);
        }
    }

    /**
     * Flush the channel manager repository.
     */
    public function flush(): void
    {
        $this->applications = [];
    }
}
