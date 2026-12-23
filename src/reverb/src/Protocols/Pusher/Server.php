<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher;

use Hypervel\Coroutine\Coroutine;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\Limiter;
use Hypervel\Reverb\Contracts\Connection;
use Hypervel\Reverb\Events\ConnectionClosed;
use Hypervel\Reverb\Events\ConnectionEstablished;
use Hypervel\Reverb\Events\MessageReceived;
use Hypervel\Reverb\Loggers\Log;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\ConnectionLimitExceeded;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\InvalidMessageFormat;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\InvalidOrigin;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\PusherException;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\RateLimitExceeded;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\Str;
use Hypervel\WebSocketServer\Exceptions\WebSocketMessageException;
use JsonException;
use Throwable;

use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function parse_url;

class Server
{
    /**
     * Create a new server instance.
     */
    public function __construct(
        protected ChannelManager $channels,
        protected EventHandler $handler,
        protected Limiter $messageRateLimiter,
    ) {
    }

    /**
     * Handle a client connection.
     */
    public function open(Connection $connection): void
    {
        try {
            // Checking the limit reserves a shared slot. Reject invalid origins before they can block other clients.
            $this->verifyOrigin($connection);
            $this->ensureWithinConnectionLimit($connection);

            $connection->touch();

            $this->handler->handle($connection, 'pusher:connection_established');

            Log::info('Connection Established', $connection->id());

            if (app('events')->hasListeners(ConnectionEstablished::class)) {
                ConnectionEstablished::dispatch($connection);
            }

            $connection->markEstablished();
        } catch (Throwable $e) {
            $canceled = Coroutine::causedByCancellation($e);
            $cleanupFailure = null;

            // Reporting and error listeners can wait. Free the slot first since clients refused at the limit may not retry.
            try {
                $this->releaseConnectionSlot($connection);
            } catch (Throwable $throwable) {
                if ($canceled || Coroutine::causedByCancellation($throwable)) {
                    throw FailureReporter::preferCancellation($e, $throwable);
                }

                $cleanupFailure = $throwable;
            }

            if ($canceled) {
                throw $e;
            }

            try {
                $this->error($connection, $e);
            } catch (Throwable $throwable) {
                $cleanupFailure = FailureReporter::preferCancellation($cleanupFailure, $throwable);
            }

            if ($cleanupFailure !== null) {
                throw $cleanupFailure;
            }
        }
    }

    /**
     * Handle a new message received by the connected client.
     */
    public function message(Connection $from, string $message): void
    {
        Log::info('Message Received', $from->id());
        Log::message($message);

        $from->touch();

        try {
            $this->ensureWithinRateLimit($from);

            try {
                $event = json_decode($message, associative: true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidMessageFormat($exception->getMessage(), previous: $exception);
            }

            // Decode JSON string data once instead of validating it first. Other strings stay as sent,
            // since some clients send pings with empty string data.
            if (is_string($event['data'] ?? null)) {
                $data = json_decode($event['data'], associative: true);

                if (json_last_error() === JSON_ERROR_NONE) {
                    $event['data'] = $data;
                }
            }

            // Direct type check instead of Validator::make() (hot path optimization)
            if (! isset($event['event']) || ! is_string($event['event'])) {
                throw new InvalidMessageFormat;
            }

            if (Str::startsWith($event['event'], 'pusher:')
                && ! empty($event['data'])
                && ! is_array($event['data'])) {
                throw new InvalidMessageFormat('Invalid Pusher event data');
            }

            match (Str::startsWith($event['event'], 'pusher:')) {
                true => $this->handler->handle(
                    $from,
                    $event['event'],
                    empty($event['data']) ? [] : $event['data'],
                ),
                default => ClientEvent::handle($from, $event)
            };

            Log::info('Message Handled', $from->id());

            if (app('events')->hasListeners(MessageReceived::class)) {
                MessageReceived::dispatch($from, $message);
            }
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            $terminateOnLimit = $e instanceof RateLimitExceeded
                && $from->app()->rateLimiting()['terminate_on_limit'];

            try {
                $this->error($from, $e);
            } finally {
                // Try the 4301 frame first, then close even if delivery or a listener fails.
                if ($terminateOnLimit) {
                    $from->terminate();
                }
            }
        }
    }

    /**
     * Handle a low-level WebSocket control frame.
     */
    public function control(Connection $from, int $opcode): void
    {
        Log::info('Control Frame Received', $from->id());

        $from->setUsesControlFrames();

        if (in_array($opcode, [WEBSOCKET_OPCODE_PING, WEBSOCKET_OPCODE_PONG], true)) {
            $from->touch();
        }
    }

    /**
     * Handle a client disconnection.
     *
     * Only clean up Reverb state. WebSocketHandler closes the socket after a failed handshake.
     */
    public function close(Connection $connection): void
    {
        $connection->markDisconnecting();
        $exception = null;

        if ($connection->isEstablished()) {
            try {
                $this->channels
                    ->for($connection->app())
                    ->unsubscribeFromAll($connection);
            } catch (Throwable $throwable) {
                $exception = $throwable;
            }
        }

        try {
            $this->releaseConnectionSlot($connection);
        } catch (Throwable $throwable) {
            $exception = FailureReporter::preferCancellation($exception, $throwable);
        }

        if ($connection->hasInitializedRateLimiter()) {
            try {
                $this->messageRateLimiter->clear($this->messageLimit($connection));
                $connection->clearRateLimiterInitialized();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        if ($connection->isEstablished()) {
            try {
                Log::info('Connection Closed', $connection->id());

                if (app('events')->hasListeners(ConnectionClosed::class)) {
                    ConnectionClosed::dispatch($connection);
                }
            } catch (Throwable $throwable) {
                $exception = FailureReporter::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Handle an error.
     */
    public function error(Connection $connection, Throwable $exception): void
    {
        if ($exception instanceof WebSocketMessageException) {
            FailureReporter::reportUnlessCanceled($exception);

            return;
        }

        if ($exception instanceof PusherException) {
            $error = $exception;
            $description = 'a pusher error';
        } else {
            FailureReporter::reportUnlessCanceled($exception);
            $error = new InvalidMessageFormat;
            $description = 'an unknown error';
        }

        try {
            $connection->send(json_encode($error->payload()));
        } catch (WebSocketMessageException $failure) {
            FailureReporter::reportUnlessCanceled($failure);
        }

        Log::error('Message from ' . $connection->id() . ' resulted in ' . $description);
        Log::info($exception->getMessage());
    }

    /**
     * Ensure the server is within the connection limit.
     *
     * Uses SharedState for global connection counting across workers.
     */
    protected function ensureWithinConnectionLimit(Connection $connection): void
    {
        if (! $connection->app()->hasMaxConnectionLimit()) {
            return;
        }

        $allowed = app(SharedState::class)->acquireConnectionSlot(
            $connection->app()->id(),
            $connection->app()->maxConnections(),
        );

        if (! $allowed) {
            throw new ConnectionLimitExceeded;
        }

        $connection->markConnectionSlotAcquired();
    }

    /**
     * Release the connection's slot on a failed handshake or disconnect.
     */
    private function releaseConnectionSlot(Connection $connection): void
    {
        if (! $connection->hasAcquiredConnectionSlot()) {
            return;
        }

        $state = app(SharedState::class);
        $appId = $connection->app()->id();

        // Redis may decrement the count and lose the reply. Closing a failed handshake must not decrement it again.
        $connection->clearConnectionSlotAcquired();
        $state->releaseConnectionSlot($appId);
    }

    /**
     * Ensure the connection is within the message rate limit.
     */
    protected function ensureWithinRateLimit(Connection $connection): void
    {
        if (! $connection->app()->usesRateLimiting()) {
            return;
        }

        if ($this->messageRateLimiter->consume($this->messageLimit($connection))->denied()) {
            throw new RateLimitExceeded;
        }

        $connection->markRateLimiterInitialized();
    }

    /**
     * Build the message limit for a connection.
     */
    protected function messageLimit(Connection $connection): Limit
    {
        $config = $connection->app()->rateLimiting();

        return Limit::perSecond($config['max_attempts'], $config['decay_seconds'])
            ->by('reverb:message:' . $connection->id());
    }

    /**
     * Verify the origin of the connection.
     */
    protected function verifyOrigin(Connection $connection): void
    {
        $allowedOrigins = $connection->app()->allowedOrigins();

        if (in_array('*', $allowedOrigins, true)) {
            return;
        }

        $origin = $connection->origin();

        if (! is_string($origin)) {
            throw new InvalidOrigin;
        }

        $origin = parse_url($origin, PHP_URL_HOST);

        foreach ($allowedOrigins as $allowedOrigin) {
            if (Str::is($allowedOrigin, $origin)) {
                return;
            }
        }

        throw new InvalidOrigin;
    }
}
