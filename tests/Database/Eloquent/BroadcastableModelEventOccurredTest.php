<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent;

use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\PrivateChannel;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;
use Hypervel\Database\Eloquent\BroadcastableModelEventOccurred;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tests\TestCase;

class BroadcastableModelEventOccurredTest extends TestCase
{
    public function testBroadcastOnWrapsNonModelHasBroadcastChannelInPrivateChannel(): void
    {
        $model = new class extends Model {};
        $source = new class implements HasBroadcastChannel {
            public function broadcastChannelRoute(): string
            {
                return 'custom.channel.{id}';
            }

            public function broadcastChannel(): string
            {
                return 'custom.channel.42';
            }
        };
        $channel = new Channel('public-channel');

        $event = (new BroadcastableModelEventOccurred($model, 'updated'))
            ->onChannels([$source, $channel, 'raw-channel']);

        $channels = $event->broadcastOn();

        $this->assertCount(3, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame('private-custom.channel.42', $channels[0]->name);
        $this->assertSame($channel, $channels[1]);
        $this->assertSame('raw-channel', $channels[2]);
    }
}
