<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Broadcasters;

use Hypervel\Broadcasting\BroadcastException;
use Hypervel\Broadcasting\Mercure\ChannelEncrypter;
use Hypervel\Contracts\Container\Container;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureExceptionInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Update;

use function array_filter;
use function array_map;
use function array_unique;
use function array_unshift;
use function class_exists;
use function count;
use function json_encode;
use function method_exists;
use function parse_url;
use function rawurlencode;
use function rtrim;
use function sprintf;
use function str_starts_with;
use function strtolower;

class MercureBroadcaster extends Broadcaster
{
    use UsePusherChannelConventions;

    public const string DEFAULT_TOPIC_PREFIX = 'https://hypervel.alt/echo/';

    /**
     * Create a new broadcaster instance.
     *
     * The hub's token factory mints the subscriber cookie token and must be
     * non-null, already carrying the static
     * [RFC 9068](https://www.rfc-editor.org/rfc/rfc9068.html) claims; the
     * hub's token provider mints the (longer-lived) publish token. The
     * encrypter enables
     * end-to-end encrypted channels: without one, using such a channel
     * throws. Presence channels are never encrypted, as their member
     * payloads flow through the hub's subscription API.
     *
     * The topic prefix namespaces every hub topic: it keeps Hypervel topics
     * from colliding with other publishers sharing the hub, and lets two
     * applications sharing one hub (and one JWT secret) stay apart. The
     * default is a "hypervel.alt" URL: ".alt" is reserved outside the DNS
     * ([RFC 9476](https://www.rfc-editor.org/rfc/rfc9476.html)), so the
     * IRI is guaranteed non-resolvable and unsquattable.
     */
    public function __construct(
        protected Container $container,
        protected HubInterface $hub,
        protected int $expiration = 300,
        protected ?ChannelEncrypter $encrypter = null,
        protected string $topicPrefix = self::DEFAULT_TOPIC_PREFIX,
        protected bool $clientEvents = true,
    ) {
        $this->exemptCookieFromEncryption();
    }

    /**
     * Authenticate the incoming request for a given channel.
     *
     * Mercure multiplexes every joined topic over one EventSource guarded by
     * one authorization cookie, so this reads a "channel_names" array and
     * mints a single token covering every currently-joined channel, public
     * ones included (a hub without the "anonymous" directive rejects
     * token-less subscribers). Authorization is per channel: a denied
     * channel is flagged in the response and left out of the grants, so
     * revoking one channel mid-session never takes down the others.
     *
     * Each authorized end-to-end encrypted channel's response entry carries
     * the JSON Web Key decrypting its updates, the out-of-band key exchange
     * recommended by the Mercure specification: the hub never sees the keys.
     *
     * Every guarded channel also gets a whisper topic the subscriber may
     * publish to, so clients can exchange whispers directly through the hub.
     * Confining client publish rights to those topics keeps the channel
     * topics server-only: a whisper grant can never forge a server event.
     *
     * @throws AccessDeniedHttpException
     * @throws BroadcastException
     */
    public function auth(Request $request): JsonResponse
    {
        $channelNames = (array) $request->input('channel_names', []);

        if ($channelNames === []
            || count($channelNames) > 100
            || $channelNames !== array_filter($channelNames, 'is_string')) {
            throw new AccessDeniedHttpException;
        }

        $channelNames = array_unique($channelNames);

        $responseChannels = [];
        $privateTopics = [];
        $presenceGrants = [];
        $whisperTopics = [];
        $user = null;

        foreach ($channelNames as $channelName) {
            $responseChannel = ['name' => $channelName];

            if (! $this->isGuardedChannel($channelName)) {
                // Public: delivery is gated by the Update's "private" flag, not by a grant here...
                $responseChannels[] = $responseChannel;

                continue;
            }

            $normalizedChannelName = $this->normalizeChannelName($channelName);

            try {
                [$result, $channelUser] = $this->verifyUserCanAccessChannel($request, $normalizedChannelName, guarded: true);
            } catch (AccessDeniedHttpException) {
                $responseChannel['denied'] = true;
                $responseChannels[] = $responseChannel;

                continue;
            }

            $user ??= $channelUser;

            if (str_starts_with($channelName, 'private-encrypted-')) {
                if ($this->encrypter === null) {
                    throw new BroadcastException(sprintf('Mercure broadcasting requires an "encryption_key" configuration value to authorize the end-to-end encrypted channel [%s].', $channelName));
                }

                $responseChannel['jwk'] = $this->encrypter->channelJwk($channelName);
                $privateTopics[] = $this->channelTopic($channelName);
            } elseif (str_starts_with($channelName, 'presence-')) {
                $presenceGrants[] = new Grant([Grant::ACTION_SUBSCRIBE], [
                    'exact' => [$this->channelTopic($channelName)],
                    'urlpattern' => [$this->subscriptionPattern($channelName)],
                ], [
                    'user_id' => $this->broadcastingIdentifier($channelUser),
                    'user_info' => $result,
                ]);
            } else {
                $privateTopics[] = $this->channelTopic($channelName);
            }

            $whisperTopics[] = $this->whisperTopic($channelName);

            $responseChannels[] = $responseChannel;
        }

        $grants = $presenceGrants;

        if ($privateTopics !== []) {
            array_unshift($grants, new Grant([Grant::ACTION_SUBSCRIBE], $privateTopics));
        }

        // Whispers are published privately, so their topics need "subscribe" on top of "publish" to be both sendable and receivable...
        if ($this->clientEvents && $whisperTopics !== []) {
            $grants[] = new Grant([Grant::ACTION_SUBSCRIBE, Grant::ACTION_PUBLISH], $whisperTopics);
        }

        return (new JsonResponse([
            'channel_names' => $responseChannels,
            'expires_in' => $this->expiration,
            'topic_prefix' => $this->topicPrefix,
            'client_events' => $this->clientEvents,
        ]))->cookie($this->makeAuthorizationCookie($request, $grants, $user));
    }

    /**
     * Return the valid authentication response.
     */
    public function validAuthenticationResponse(Request $request, mixed $result): mixed
    {
        return $result;
    }

    /**
     * Return the authorized channel's response and user without retaining request state.
     *
     * @return array{mixed, mixed}
     */
    protected function validAuthenticationResponseForChannel(
        Request $request,
        mixed $result,
        string $channel,
        mixed $user = null,
    ): array {
        return [$this->validAuthenticationResponse($request, $result), $user ?? $this->retrieveUser($request, $channel)];
    }

    /**
     * Broadcast the given event.
     *
     * The hub delivers a private update to any subscriber authorized for one
     * of its topics, so every guarded channel gets its own update: a shared
     * one would leak the sibling channel names to every recipient. Encrypted
     * channels additionally hide the event name, payload, and socket ID from
     * the hub inside a JWE; the routing envelope stays plaintext so a
     * multiplexing subscriber can select the decryption key.
     *
     * @throws BroadcastException
     */
    public function broadcast(array $channels, string $event, array $payload = []): void
    {
        $channels = $this->formatChannels($channels);

        if ($channels === []) {
            return;
        }

        $socket = Arr::pull($payload, 'socket');

        $publicChannels = [];
        $guardedChannels = [];
        $encryptedChannels = [];

        foreach ($channels as $channel) {
            if (str_starts_with($channel, 'private-encrypted-')) {
                if ($this->encrypter === null) {
                    throw new BroadcastException(sprintf('Mercure broadcasting requires an "encryption_key" configuration value to broadcast on the end-to-end encrypted channel [%s].', $channel));
                }

                $encryptedChannels[] = $channel;
            } elseif ($this->isGuardedChannel($channel)) {
                $guardedChannels[] = $channel;
            } else {
                $publicChannels[] = $channel;
            }
        }

        try {
            if ($publicChannels !== []) {
                $this->hub->publish(new Update(
                    array_map($this->channelTopic(...), $publicChannels),
                    $this->updateData($publicChannels, $event, $payload, $socket),
                    false,
                ));
            }

            foreach ($guardedChannels as $channel) {
                $this->hub->publish(new Update(
                    [$this->channelTopic($channel)],
                    $this->updateData([$channel], $event, $payload, $socket),
                    true,
                ));
            }

            $plaintext = $encryptedChannels === [] ? null : $this->updateData(null, $event, $payload, $socket);

            foreach ($encryptedChannels as $channel) {
                $this->hub->publish(new Update(
                    [$this->channelTopic($channel)],
                    json_encode([
                        'channels' => [$channel],
                        // @phpstan-ignore method.nonObject (an encrypted channel is accepted only with an encrypter)
                        'data' => $this->encrypter->encrypt($plaintext, $channel),
                    ], JSON_THROW_ON_ERROR),
                    true,
                ));
            }
        } catch (JsonException $e) {
            throw new BroadcastException(sprintf('Mercure error: %s.', $e->getMessage()), 0, $e);
        } catch (MercureExceptionInterface $e) {
            throw new BroadcastException(sprintf('Mercure error: %s.', $e->getPrevious()?->getMessage() ?? $e->getMessage()), 0, $e);
        } catch (RuntimeException $e) {
            // Pool failures and custom hubs may throw native runtime exceptions.
            throw new BroadcastException(sprintf('Mercure error: %s.', $e->getMessage()), 0, $e);
        }
    }

    /**
     * Get the Mercure hub instance.
     */
    public function getHub(): HubInterface
    {
        return $this->hub;
    }

    /**
     * Set the Mercure hub instance.
     *
     * Replaces the hub on this worker-cached broadcaster and updates the
     * worker-wide cookie encryption exemptions.
     */
    #[BootOrTestsOnly]
    public function setHub(HubInterface $hub): void
    {
        $this->hub = $hub;

        $this->exemptCookieFromEncryption();
    }

    /**
     * Exempt the hub's authorization cookie from cookie encryption.
     *
     * Encrypting the raw JWT would produce a value the hub can never verify.
     */
    protected function exemptCookieFromEncryption(): void
    {
        if (class_exists(EncryptCookies::class)) {
            EncryptCookies::except($this->hub->getCookieName());
        }
    }

    /**
     * Encode the data of an update targeting the given channels.
     *
     * @param null|string[] $channels
     * @param array<array-key, mixed> $payload
     *
     * @throws JsonException
     */
    protected function updateData(?array $channels, string $event, array $payload, ?string $socket): string
    {
        return json_encode(array_filter([
            'channels' => $channels,
            'event' => $event,
            'payload' => $payload,
            'socket' => $socket,
        ], static fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR);
    }

    /**
     * Build the subscriber authorization cookie carrying the given grants.
     *
     * The Authorization helper mints the token with the hub's factory,
     * resolves the cookie domain so a hub on a sibling subdomain still
     * receives the cookie, and injects an "exp" claim matching the cookie
     * lifetime. Only the per-request "sub" claim is contributed here; the
     * static [RFC 9068](https://www.rfc-editor.org/rfc/rfc9068.html) claims
     * come from the hub's factory.
     *
     * Browsers enforce prefixes case-insensitively, including path and domain
     * requirements. Symfony checks only exact-case prefixes.
     *
     * @param Grant[] $grants
     *
     * @throws BroadcastException
     * @throws InvalidArgumentException
     */
    protected function makeAuthorizationCookie(Request $request, array $grants, mixed $user = null): Cookie
    {
        $claims = [];

        if ($user ??= $request->user()) {
            $claims['sub'] = $this->broadcastingIdentifier($user);
        }

        try {
            $cookie = (new Authorization(new HubRegistry($this->hub), $this->expiration))
                ->createCookie($request, $grants, null, $claims);
        } catch (RuntimeException $e) {
            throw new BroadcastException(sprintf('Mercure error: %s. Adjust the Mercure "public_url" configuration value so the hub [%s] shares a registrable domain with the application host [%s].', rtrim($e->getMessage(), '.'), $this->hub->getPublicUrl(), $request->getHost()), 0, $e);
        }

        $name = strtolower($cookie->getName());
        $hasHostPrefix = str_starts_with($name, '__host-');

        if (($hasHostPrefix || str_starts_with($name, '__secure-')) && ! $cookie->isSecure()) {
            throw new InvalidArgumentException(sprintf('The Mercure "%s" cookie requires HTTPS. Use HTTPS or a prefix-less "cookie_name" for plain-HTTP development.', $cookie->getName()));
        }

        if ($hasHostPrefix && ($cookie->getPath() !== '/' || $cookie->getDomain() !== null)) {
            throw new InvalidArgumentException(sprintf('The Mercure "%s" cookie requires Path=/ and no Domain attribute. Use a "__Secure-" cookie name for a hub path or shared domain.', $cookie->getName()));
        }

        return $cookie;
    }

    /**
     * Get the broadcasting identifier of the given user.
     */
    protected function broadcastingIdentifier(mixed $user): string
    {
        return (string) (method_exists($user, 'getAuthIdentifierForBroadcasting')
            // @phpstan-ignore method.nonObject (the authenticated user is an object)
            ? $user->getAuthIdentifierForBroadcasting()
            : $user->getAuthIdentifier());
    }

    /**
     * Build the hub topic of the given channel.
     *
     * Channel names are
     * [RFC 3986](https://www.rfc-editor.org/rfc/rfc3986.html) encoded into a
     * single path segment, so a name can never escape its namespace,
     * whatever characters it contains.
     */
    protected function channelTopic(string $channelName): string
    {
        return $this->topicPrefix . 'channel/' . rawurlencode($channelName);
    }

    /**
     * Build the whisper topic of the given channel: the only topic its
     * subscribers may publish to, keeping the channel topic server-only.
     */
    protected function whisperTopic(string $channelName): string
    {
        return $this->topicPrefix . 'whisper/' . rawurlencode($channelName);
    }

    /**
     * Build the subscription-API topic matcher for the given presence
     * channel, matching both the snapshot listing used to seed the member
     * list (.../subscriptions/{match_type}/{match}) and the per-subscriber
     * active:true/false events (.../{match_type}/{match}/{subscriber}).
     * "{/:subscriber}?" is an optional URLPattern group covering the
     * trailing segment and its slash.
     *
     * @see https://mercure.rocks/docs/hub/concepts/active-subscriptions
     */
    protected function subscriptionPattern(string $channelName): string
    {
        return sprintf(
            '%s/subscriptions/:match_type/%s{/:subscriber}?',
            parse_url($this->hub->getPublicUrl(), PHP_URL_PATH) ?: '/.well-known/mercure',
            rawurlencode($this->channelTopic($channelName))
        );
    }
}
