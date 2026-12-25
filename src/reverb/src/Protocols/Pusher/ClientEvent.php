<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher;

use Hypervel\Reverb\Contracts\Connection;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\InvalidMessageFormat;
use Hypervel\Reverb\Webhooks\Contracts\WebhookDispatcher;
use Hypervel\Support\Str;

use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function str_starts_with;

class ClientEvent
{
    /**
     * Handle a Pusher client event.
     *
     * @param array<string, mixed> $event
     */
    public static function handle(Connection $connection, array $event): void
    {
        if (! isset($event['event']) || ! is_string($event['event'])
            || ! isset($event['channel']) || ! is_string($event['channel'])
            || (isset($event['data']) && ! is_array($event['data']))
        ) {
            throw new InvalidMessageFormat('Invalid client event data');
        }

        if (! Str::startsWith($event['event'], 'client-')) {
            return;
        }

        $acceptClientEventsFrom = $connection->app()->acceptClientEventsFrom();

        if (! in_array($acceptClientEventsFrom, ['all', 'members'], true)) {
            $connection->send(json_encode([
                'event' => 'pusher:error',
                'data' => json_encode([
                    'code' => 4301,
                    'message' => 'The app does not have client messaging enabled.',
                ]),
            ], JSON_THROW_ON_ERROR));

            return;
        }

        $rebroadcastEvent = $event;

        if ($acceptClientEventsFrom === 'members') {
            // Anyone can subscribe to a public channel, so membership there doesn't authorize publishing.
            // As in the Pusher protocol, only authorized private and presence channels accept client events.
            if (! str_starts_with($event['channel'], 'private-') && ! str_starts_with($event['channel'], 'presence-')) {
                $connection->send(json_encode([
                    'event' => 'pusher:error',
                    'data' => json_encode([
                        'code' => 4301,
                        'message' => 'Client events are only supported on private and presence channels.',
                    ]),
                ], JSON_THROW_ON_ERROR));

                return;
            }

            $channel = app(ChannelManager::class)->for($connection->app())->find($event['channel']);

            $channelConnection = $channel?->find($connection);

            if (! $channelConnection) {
                $connection->send(json_encode([
                    'event' => 'pusher:error',
                    'data' => json_encode([
                        'code' => 4009,
                        'message' => 'The client is not a member of the specified channel.',
                    ]),
                ], JSON_THROW_ON_ERROR));

                return;
            }

            // Regenerate event payload, ensuring we only include the expected fields and the authenticated user_id
            $rebroadcastEvent = [
                'event' => $event['event'],
                'channel' => $event['channel'],
                'data' => $event['data'] ?? null,
            ];

            $userId = $channelConnection->data('user_id');

            if ($userId !== null && $userId !== '') {
                $rebroadcastEvent['user_id'] = (string) $userId;
            }
        }

        static::whisper(
            $connection,
            $rebroadcastEvent
        );

        $webhookData = [
            'event' => $event['event'],
            'channel' => $event['channel'],
            'data' => $event['data'] ?? null,
        ];

        if (isset($rebroadcastEvent['user_id'])) {
            $webhookData['user_id'] = $rebroadcastEvent['user_id'];
        }

        app(WebhookDispatcher::class)->dispatch($connection->app(), 'client_event', $webhookData, $connection);
    }

    /**
     * Whisper a message to all connections on the channel associated with the event.
     *
     * @param array<string, mixed> $payload
     */
    public static function whisper(Connection $connection, array $payload): void
    {
        EventDispatcher::dispatch(
            $connection->app(),
            $payload,
            $connection
        );
    }
}
