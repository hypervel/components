<?php

declare(strict_types=1);

use Hypervel\Broadcasting\AnonymousEvent;
use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\PrivateChannel;
use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Contracts\Broadcasting\Factory;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Support\Facades\Broadcast;

use function PHPStan\Testing\assertType;

/**
 * Mixed flat channel list allowed by ShouldBroadcast::broadcastOn().
 */
class MixedChannelsEvent implements ShouldBroadcast
{
    public function broadcastOn(): array
    {
        return ['stats', new PrivateChannel('orders.1')];
    }
}

/**
 * Connection-keyed channel map allowed by ShouldBroadcast::broadcastOn().
 */
class ConnectionKeyedChannelsEvent implements ShouldBroadcast
{
    public function broadcastOn(): array
    {
        return [
            'pusher' => [new PrivateChannel('orders.1')],
            'mercure' => ['orders.1'],
        ];
    }
}

/**
 * Check Broadcasting contract PHPDoc shapes and generics.
 */
function assertBroadcastingContractTypes(
    Broadcaster $broadcaster,
    Factory $factory,
    AnonymousEvent $anonymousEvent,
): void {
    // Broadcaster::broadcast() accepts Channel|string arrays and integer-keyed payloads.
    $broadcaster->broadcast(['stats', new PrivateChannel('orders.1')], 'OrderUpdated', [1, 'ok']);
    Broadcast::broadcast(['stats', new PrivateChannel('orders.1')], 'OrderUpdated', [1, 'ok']);

    // Broadcaster::getChannels() and Broadcast::getChannels() carry the channel map generic.
    assertType('Hypervel\Support\Collection<(int|string), (callable(): mixed)|string>', $broadcaster->getChannels());
    assertType('Hypervel\Support\Collection<(int|string), (callable(): mixed)|string>', Broadcast::getChannels());

    // Factory::on() and AnonymousEvent::broadcastOn() accept and return mixed Channel|string arrays.
    $factory->on(['stats', new Channel('orders.1')]);
    Broadcast::on(['stats', new Channel('orders.1')]);
    assertType('array<Hypervel\Broadcasting\Channel|string>|Hypervel\Broadcasting\Channel', $anonymousEvent->broadcastOn());
}
