<?php

declare(strict_types=1);

namespace Hypervel\Reverb;

use Hypervel\Support\Number;
use InvalidArgumentException;
use SensitiveParameter;

use function array_key_exists;
use function filter_var;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

class Application
{
    /**
     * The default application activity timeout in seconds.
     */
    public const int DEFAULT_ACTIVITY_TIMEOUT = 30;

    /**
     * The default client-event sender policy.
     */
    public const string DEFAULT_ACCEPT_CLIENT_EVENTS_FROM = 'members';

    /**
     * The default maximum number of channels a single connection may subscribe to.
     */
    public const int DEFAULT_MAX_CHANNELS_PER_CONNECTION = 1000;

    /**
     * Create a new application instance.
     *
     * @param array<int, string> $allowedOrigins
     * @param null|array<string, mixed> $rateLimiting
     * @param array<string, mixed> $options
     * @param array<string, mixed> $webhooks
     */
    public function __construct(
        protected string $id,
        protected string $key,
        #[SensitiveParameter]
        protected string $secret,
        protected int $pingInterval,
        protected int $activityTimeout,
        protected array $allowedOrigins,
        protected int $maxMessageSize,
        protected ?int $maxConnections = null,
        protected string $acceptClientEventsFrom = self::DEFAULT_ACCEPT_CLIENT_EVENTS_FROM,
        protected ?array $rateLimiting = null,
        protected array $options = [],
        protected int $maxChannelsPerConnection = self::DEFAULT_MAX_CHANNELS_PER_CONNECTION,
        #[SensitiveParameter]
        protected array $webhooks = [],
    ) {
        if ($this->rateLimiting !== null) {
            $this->rateLimiting += [
                'enabled' => false,
                'max_attempts' => 60,
                'decay_seconds' => 60,
                'terminate_on_limit' => false,
            ];

            $this->rateLimiting['enabled'] = self::flag($this->rateLimiting['enabled'], 'rate_limiting.enabled');
            $this->rateLimiting['max_attempts'] = self::integer($this->rateLimiting['max_attempts'], 'rate_limiting.max_attempts', 1);
            $this->rateLimiting['decay_seconds'] = self::integer($this->rateLimiting['decay_seconds'], 'rate_limiting.decay_seconds', 1);
            $this->rateLimiting['terminate_on_limit'] = self::flag($this->rateLimiting['terminate_on_limit'], 'rate_limiting.terminate_on_limit');
        }

        if ($this->webhooks !== []) {
            $this->webhooks += [
                'url' => null,
                'events' => [],
                'headers' => [],
                'filter' => [],
                'subscription_count' => false,
                'disconnect_smoothing_ms' => 3000,
                'timeout' => 5,
                'retries' => 3,
                'retry_delay' => 1,
                'batching' => [],
            ];
            $this->webhooks['filter'] += [
                'channel_name_starts_with' => null,
                'channel_name_ends_with' => null,
            ];
            $this->webhooks['batching']['enabled'] = self::batchingEnabled($this->webhooks['batching']);
            $this->webhooks['batching'] += [
                'max_events' => 50,
                'max_delay_ms' => 250,
                'max_payload_bytes' => 262_144,
            ];

            $this->webhooks['subscription_count'] = self::flag($this->webhooks['subscription_count'], 'webhooks.subscription_count');
            $this->webhooks['disconnect_smoothing_ms'] = self::integer($this->webhooks['disconnect_smoothing_ms'], 'webhooks.disconnect_smoothing_ms', 0);
            $this->webhooks['retry_delay'] = self::integer($this->webhooks['retry_delay'], 'webhooks.retry_delay', 0);
            $this->webhooks['retries'] = self::integer($this->webhooks['retries'], 'webhooks.retries', 0);
            $this->webhooks['timeout'] = self::integer($this->webhooks['timeout'], 'webhooks.timeout', 1);
            $this->webhooks['batching']['max_events'] = self::integer($this->webhooks['batching']['max_events'], 'webhooks.batching.max_events', 1);
            $this->webhooks['batching']['max_delay_ms'] = self::integer($this->webhooks['batching']['max_delay_ms'], 'webhooks.batching.max_delay_ms', 0);
            $this->webhooks['batching']['max_payload_bytes'] = self::integer($this->webhooks['batching']['max_payload_bytes'], 'webhooks.batching.max_payload_bytes', 1);
        }
    }

    /** @internal */
    public static function batchingEnabled(mixed $batching): bool
    {
        if (! is_array($batching)) {
            throw new InvalidArgumentException('Reverb webhooks.batching must be an array.');
        }

        return array_key_exists('enabled', $batching) && self::flag($batching['enabled'], 'webhooks.batching.enabled');
    }

    private static function flag(mixed $value, string $key): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $flag = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        return $flag ?? throw new InvalidArgumentException("Reverb {$key} must be a boolean.");
    }

    private static function integer(mixed $value, string $key, int $minimum): int
    {
        $number = is_int($value) ? $value : Number::tryParseNonNegativeInteger($value);
        if ($number === null || $number < $minimum) {
            throw new InvalidArgumentException("Reverb {$key} must be an integer of at least {$minimum}.");
        }

        return $number;
    }

    /**
     * Get the application ID.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Get the application key.
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * Get the application secret.
     */
    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * Get the allowed origins.
     *
     * @return array<int, string>
     */
    public function allowedOrigins(): array
    {
        return $this->allowedOrigins;
    }

    /**
     * Get the client ping interval in seconds.
     */
    public function pingInterval(): int
    {
        return $this->pingInterval;
    }

    /**
     * Get the activity timeout in seconds.
     */
    public function activityTimeout(): int
    {
        return $this->activityTimeout;
    }

    /**
     * Get the maximum connections allowed for the application.
     */
    public function maxConnections(): ?int
    {
        return $this->maxConnections;
    }

    /**
     * Determine if the application has a maximum connection limit.
     */
    public function hasMaxConnectionLimit(): bool
    {
        return $this->maxConnections !== null;
    }

    /**
     * Get the maximum number of channels a single connection may subscribe to.
     */
    public function maxChannelsPerConnection(): int
    {
        return $this->maxChannelsPerConnection;
    }

    /**
     * Get the maximum message size allowed from the client.
     */
    public function maxMessageSize(): int
    {
        return $this->maxMessageSize;
    }

    /**
     * Get who client events are accepted from for the application.
     */
    public function acceptClientEventsFrom(): string
    {
        return $this->acceptClientEventsFrom;
    }

    /**
     * Get the rate limiting configuration for the application.
     *
     * @return null|array<string, mixed>
     */
    public function rateLimiting(): ?array
    {
        return $this->rateLimiting;
    }

    /**
     * Determine if the application has rate limiting enabled.
     */
    public function usesRateLimiting(): bool
    {
        return $this->rateLimiting !== null && $this->rateLimiting['enabled'];
    }

    /**
     * Get the application options.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * Get the webhook configuration for the application.
     *
     * @return array<string, mixed>
     */
    public function webhooks(): array
    {
        return $this->webhooks;
    }

    /**
     * Determine if the application has webhooks configured.
     */
    public function hasWebhooks(): bool
    {
        if ($this->webhooks === []) {
            return false;
        }

        $url = $this->webhooks['url'];

        return $url !== null && $url !== '';
    }

    /**
     * Convert the application to an array.
     *
     * This is the Pusher client configuration shape, not the complete
     * application constructor or configuration record.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'app_id' => $this->id,
            'key' => $this->key,
            'secret' => $this->secret,
            'ping_interval' => $this->pingInterval,
            'activity_timeout' => $this->activityTimeout,
            'allowed_origins' => $this->allowedOrigins,
            'max_message_size' => $this->maxMessageSize,
            'options' => $this->options,
        ];
    }
}
