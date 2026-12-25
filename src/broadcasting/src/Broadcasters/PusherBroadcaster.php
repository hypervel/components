<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Broadcasters;

use Hypervel\Broadcasting\BroadcastException;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Pusher\ApiErrorException;
use Pusher\Pusher;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function is_string;
use function json_decode;
use function method_exists;
use function sprintf;
use function str_starts_with;

class PusherBroadcaster extends Broadcaster
{
    use UsePusherChannelConventions;

    /**
     * Create a new broadcaster instance.
     */
    public function __construct(
        protected Container $container,
        protected Pusher $pusher,
        protected bool $allowJsonp = false,
    ) {
    }

    /**
     * Resolve the authenticated user payload for an incoming connection request.
     *
     * See: https://pusher.com/docs/channels/library_auth_reference/auth-signatures/#user-authentication
     * See: https://pusher.com/docs/channels/server_api/authenticating-users/#response
     *
     * @return null|array<string, mixed>
     */
    public function resolveAuthenticatedUser(Request $request): ?array
    {
        if (! $user = parent::resolveAuthenticatedUser($request)) {
            return null;
        }

        return json_decode(
            $this->pusher->authenticateUser($request->input('socket_id'), $user),
            true,
        );
    }

    /**
     * Authenticate the incoming request for a given channel.
     *
     * @throws AccessDeniedHttpException
     */
    public function auth(Request $request): mixed
    {
        $channelName = $request->input('channel_name');

        if (! is_string($channelName) || empty($channelName)) {
            throw new AccessDeniedHttpException;
        }

        return parent::verifyUserCanAccessChannel(
            $request,
            $this->normalizeChannelName($channelName),
            $this->isGuardedChannel($channelName),
        );
    }

    /**
     * Return the valid authentication response.
     */
    public function validAuthenticationResponse(Request $request, mixed $result): mixed
    {
        return $this->validAuthenticationResponseForChannel(
            $request,
            $result,
            $this->normalizeChannelName($request->input('channel_name')),
        );
    }

    /**
     * Return the valid authentication response for the authorized channel.
     */
    protected function validAuthenticationResponseForChannel(
        Request $request,
        mixed $result,
        string $channel,
        mixed $user = null,
    ): mixed {
        $channelName = $request->input('channel_name');
        $socketId = $request->input('socket_id');

        if (str_starts_with($channelName, 'private')) {
            return $this->decodePusherResponse(
                $request,
                $this->pusher->authorizeChannel($channelName, $socketId),
            );
        }

        $user ??= $this->retrieveUser(
            $request,
            $channel,
        );

        $broadcastIdentifier = method_exists($user, 'getAuthIdentifierForBroadcasting')
            // @phpstan-ignore method.nonObject (the authenticated user is an object)
            ? $user->getAuthIdentifierForBroadcasting()
            : $user->getAuthIdentifier();

        return $this->decodePusherResponse(
            $request,
            $this->pusher->authorizePresenceChannel($channelName, $socketId, (string) $broadcastIdentifier, $result)
        );
    }

    /**
     * Decode the given Pusher response.
     */
    protected function decodePusherResponse(Request $request, mixed $response): mixed
    {
        if (! $request->input('callback', false) || ! $this->allowJsonp) {
            return json_decode($response, true);
        }

        return response()->json(json_decode($response, true))
            ->withCallback($request->input('callback'));
    }

    /**
     * Broadcast the given event.
     */
    public function broadcast(array $channels, string $event, array $payload = []): void
    {
        $socket = Arr::pull($payload, 'socket');

        $parameters = $socket !== null ? ['socket_id' => $socket] : [];

        [$encryptedChannels, $channels] = (new Collection($this->formatChannels($channels)))
            ->partition(fn ($channel) => str_starts_with($channel, 'private-encrypted-'));

        try {
            $channels->chunk(100)->each(function ($channels) use ($event, $payload, $parameters) {
                ConnectionResolver::releaseIdleConnections();
                $this->pusher->trigger($channels->values()->all(), $event, $payload, $parameters);
            });

            $encryptedChannels->each(function ($channel) use ($event, $payload, $parameters) {
                ConnectionResolver::releaseIdleConnections();
                $this->pusher->trigger([$channel], $event, $payload, $parameters);
            });
        } catch (ApiErrorException $e) {
            throw new BroadcastException(
                sprintf('Pusher error: %s.', $e->getMessage())
            );
        }
    }

    /**
     * Get the Pusher SDK instance.
     */
    public function getPusher(): Pusher
    {
        return $this->pusher;
    }

    /**
     * Set the Pusher SDK instance.
     *
     * Replaces the SDK client on this worker-cached broadcaster; per-request
     * mutation races across coroutines.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setPusher(Pusher $pusher): void
    {
        $this->pusher = $pusher;
    }
}
