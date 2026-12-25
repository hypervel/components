<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Broadcasters;

use Ably\AblyRest;
use Ably\Exceptions\AblyException;
use Ably\Models\Message as AblyMessage;
use Ably\PubSub\Exceptions\AblyException as PubSubAblyException;
use Ably\PubSub\Models\Message as PubSubMessage;
use Ably\PubSub\PubSubHttpClient;
use Hypervel\Broadcasting\BroadcastException;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Str;
use Stringable;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function array_filter;
use function array_map;
use function hash_hmac;
use function is_string;
use function json_encode;
use function method_exists;
use function sprintf;
use function str_starts_with;

/**
 * @template TClient of AblyRest|PubSubHttpClient = AblyRest
 */
class AblyBroadcaster extends Broadcaster
{
    /**
     * The Ably SDK instance.
     *
     * @var TClient
     */
    protected AblyRest|PubSubHttpClient $ably;

    /**
     * Create a new broadcaster instance.
     *
     * @param AblyRest&TClient $ably
     */
    public function __construct(
        protected Container $container,
        AblyRest $ably,
    ) {
        $this->ably = $ably;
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
            $signature = $this->generateAblySignature($channelName, $socketId);

            return ['auth' => $this->getPublicToken() . ':' . $signature];
        }

        $user ??= $this->retrieveUser(
            $request,
            $channel,
        );

        $broadcastIdentifier = method_exists($user, 'getAuthIdentifierForBroadcasting')
            // @phpstan-ignore method.nonObject (the authenticated user is an object)
            ? $user->getAuthIdentifierForBroadcasting()
            : $user->getAuthIdentifier();

        $signature = $this->generateAblySignature(
            $channelName,
            $socketId,
            $userData = array_filter([
                'user_id' => (string) $broadcastIdentifier,
                'user_info' => $result,
            ])
        );

        return [
            'auth' => $this->getPublicToken() . ':' . $signature,
            'channel_data' => json_encode($userData, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Generate the signature needed for Ably authentication headers.
     *
     * @param null|array<string, mixed> $userData
     */
    public function generateAblySignature(string $channelName, string $socketId, ?array $userData = null): string
    {
        return hash_hmac(
            'sha256',
            sprintf(
                '%s:%s%s',
                $socketId,
                $channelName,
                $userData ? ':' . json_encode($userData, JSON_THROW_ON_ERROR) : '',
            ),
            $this->getPrivateToken(),
        );
    }

    /**
     * Broadcast the given event.
     *
     * @throws BroadcastException
     */
    public function broadcast(array $channels, string $event, array $payload = []): void
    {
        try {
            foreach ($this->formatChannels($channels) as $name) {
                $channel = $this->ably->channels->get($name);

                try {
                    $message = $this->buildAblyMessage($event, $payload);
                    ConnectionResolver::releaseIdleConnections();

                    /* @phpstan-ignore arguments.count (PHPStan keeps only the last of Ably's two @method publish() overloads; publish(...$args) accepts a sole Message), argument.type (the same overload limitation) */
                    $channel->publish($message);
                } finally {
                    if ($channel->getCipherParams() === null) {
                        $this->ably->channels->release($name);
                    }
                }
            }
        } catch (AblyException|PubSubAblyException $e) {
            throw new BroadcastException(
                sprintf('Ably error: %s', $e->getMessage())
            );
        }
    }

    /**
     * Build an Ably message object for broadcasting.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function buildAblyMessage(string $event, array $payload = []): AblyMessage|PubSubMessage
    {
        return tap(new AblyMessage, function ($message) use ($event, $payload) {
            $message->name = $event;
            $message->data = $payload;
            $message->connectionKey = data_get($payload, 'socket');
        });
    }

    /**
     * Return true if the channel is protected by authentication.
     */
    public function isGuardedChannel(string $channel): bool
    {
        return Str::startsWith($channel, ['private-', 'presence-']);
    }

    /**
     * Remove prefix from channel name.
     */
    public function normalizeChannelName(string $channel): string
    {
        if ($this->isGuardedChannel($channel)) {
            return str_starts_with($channel, 'private-')
                ? Str::replaceFirst('private-', '', $channel)
                : Str::replaceFirst('presence-', '', $channel);
        }

        return $channel;
    }

    /**
     * Format the channel array into an array of strings.
     *
     * @param array<array-key, string|Stringable> $channels
     * @return list<string>
     */
    protected function formatChannels(array $channels): array
    {
        return array_map(function (string $channel): string {
            if (Str::startsWith($channel, ['private-', 'presence-'])) {
                return str_starts_with($channel, 'private-')
                    ? Str::replaceFirst('private-', 'private:', $channel)
                    : Str::replaceFirst('presence-', 'presence:', $channel);
            }

            return 'public:' . $channel;
        }, parent::formatChannels($channels));
    }

    /**
     * Get the public token value from the Ably key.
     */
    protected function getPublicToken(): string
    {
        return Str::before($this->ably->options->key, ':');
    }

    /**
     * Get the private token value from the Ably key.
     */
    protected function getPrivateToken(): string
    {
        return Str::after($this->ably->options->key, ':');
    }

    /**
     * Get the underlying Ably SDK instance.
     *
     * @return TClient
     */
    public function getAbly(): AblyRest|PubSubHttpClient
    {
        return $this->ably;
    }

    /**
     * Set the underlying Ably SDK instance.
     *
     * Replaces the SDK client on this worker-cached broadcaster; per-request
     * mutation races across coroutines.
     *
     * @param TClient $ably
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setAbly(AblyRest|PubSubHttpClient $ably): void
    {
        $this->ably = $ably;
    }
}
