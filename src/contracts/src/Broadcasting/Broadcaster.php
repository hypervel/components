<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Broadcasting;

use Hypervel\Broadcasting\BroadcastException;
use Hypervel\Broadcasting\Channel;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;

interface Broadcaster
{
    /**
     * Authenticate the incoming request for a given channel.
     */
    public function auth(Request $request): mixed;

    /**
     * Return the valid authentication response.
     */
    public function validAuthenticationResponse(Request $request, mixed $result): mixed;

    /**
     * Broadcast the given event.
     *
     * @param array<array-key, Channel|string> $channels
     * @param array<array-key, mixed> $payload
     *
     * @throws BroadcastException
     */
    public function broadcast(array $channels, string $event, array $payload = []): void;

    /**
     * Register a channel authenticator.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    #[BootOnly]
    public function channel(HasBroadcastChannel|string $channel, callable|string $callback, array $options = []): static;

    /**
     * Get all of the registered channels.
     *
     * @return Collection<array-key, callable|string>
     */
    public function getChannels(): Collection;
}
