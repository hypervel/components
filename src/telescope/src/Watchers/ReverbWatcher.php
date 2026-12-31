<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Reverb\Events\ChannelCreated;
use Hypervel\Reverb\Events\ChannelRemoved;
use Hypervel\Reverb\Events\ConnectionClosed;
use Hypervel\Reverb\Events\ConnectionEstablished;
use Hypervel\Reverb\Events\ConnectionPruned;
use Hypervel\Reverb\Events\MessageReceived;
use Hypervel\Reverb\Events\MessageSent;
use Hypervel\Reverb\Loggers\MessagePayload;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function class_exists;
use function json_encode;
use function ltrim;
use function mb_strcut;
use function property_exists;
use function strlen;

class ReverbWatcher extends Watcher
{
    /**
     * The entries repository.
     */
    protected EntriesRepository $entriesRepository;

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        if (! class_exists(MessageReceived::class)) {
            return;
        }

        $this->entriesRepository = $app->make(EntriesRepository::class);

        $cache = $app->make(CacheFactory::class);
        $events = $app->make(Dispatcher::class);
        $listen = $this->options['events'] ?? $this->defaultEvents();
        $eventMap = $this->eventMap();

        foreach ($listen as $eventName) {
            if (isset($eventMap[$eventName])) {
                $events->listen(
                    $eventMap[$eventName],
                    fn ($event) => $this->recordReverbEvent($eventName, $event, $cache)
                );
            }
        }
    }

    /**
     * Record a Reverb event.
     *
     * Preserves outer recording state because Reverb events can fire inside
     * an already-recording HTTP request or queue job coroutine (e.g. MessageSent
     * during a broadcast triggered by EventsController). Only starts/stops
     * recording when no outer context is active (pure WebSocket coroutines).
     */
    protected function recordReverbEvent(string $eventName, object $event, CacheFactory $cache): void
    {
        $wasRecording = Telescope::isRecording();

        if (! $wasRecording) {
            Telescope::startRecording($cache);
        }

        if (! Telescope::isRecording()) {
            return;
        }

        try {
            Telescope::recordReverb(
                IncomingEntry::make($this->extractEventData($eventName, $event))
                    ->tags($this->extractTags($event))
            );
        } finally {
            if (! $wasRecording) {
                Telescope::store($this->entriesRepository);
                Telescope::stopRecording();
            }
        }
    }

    /**
     * Extract entry content from the event.
     *
     * @return array<string, null|string>
     */
    protected function extractEventData(string $eventName, object $event): array
    {
        return match (true) {
            $event instanceof MessageReceived, $event instanceof MessageSent => [
                'event' => $eventName,
                'socket_id' => $event->connection->id(),
                'app_id' => $event->connection->app()->id(),
                'message' => $this->truncateMessage($event->message),
            ],
            $event instanceof ConnectionEstablished => [
                'event' => $eventName,
                'socket_id' => $event->connection->id(),
                'app_id' => $event->connection->app()->id(),
                'origin' => $event->connection->origin(),
            ],
            $event instanceof ConnectionClosed, $event instanceof ConnectionPruned => [
                'event' => $eventName,
                'socket_id' => $event->connection->id(),
                'app_id' => $event->connection->app()->id(),
            ],
            $event instanceof ChannelCreated, $event instanceof ChannelRemoved => [
                'event' => $eventName,
                'channel' => $event->channel->name(),
            ],
            default => ['event' => $eventName],
        };
    }

    /**
     * Extract tags for the entry.
     *
     * @return list<string>
     */
    protected function extractTags(object $event): array
    {
        $tags = [];

        if (property_exists($event, 'connection')) {
            $tags[] = 'App:' . $event->connection->app()->id();
        }

        if (property_exists($event, 'channel')) {
            $tags[] = 'Channel:' . $event->channel->name();
        }

        return $tags;
    }

    /**
     * Truncate message content to the configured size limit.
     */
    protected function truncateMessage(string $message): string
    {
        $first = ltrim($message)[0] ?? '';
        if ($first === '{' || $first === '[') {
            $frame = $this->redactor->fields(MessagePayload::decode($message));
            $message = json_encode($frame, Telescope::CONTENT_JSON_FLAGS) ?: Telescope::PURGED_VALUE;
        }

        $limit = ($this->options['message_size_limit'] ?? 64) * 1024;

        if (strlen($message) <= $limit) {
            return $message;
        }

        return mb_strcut($message, 0, $limit, 'UTF-8') . '...';
    }

    /**
     * Map config event names to Reverb event classes.
     *
     * @return array<string, class-string>
     */
    protected function eventMap(): array
    {
        return [
            'connection_established' => ConnectionEstablished::class,
            'connection_closed' => ConnectionClosed::class,
            'channel_created' => ChannelCreated::class,
            'channel_removed' => ChannelRemoved::class,
            'connection_pruned' => ConnectionPruned::class,
            'message_received' => MessageReceived::class,
            'message_sent' => MessageSent::class,
        ];
    }

    /**
     * Default events to record.
     *
     * @return list<string>
     */
    protected function defaultEvents(): array
    {
        return [
            'connection_established',
            'connection_closed',
            'channel_created',
            'channel_removed',
            'connection_pruned',
        ];
    }
}
