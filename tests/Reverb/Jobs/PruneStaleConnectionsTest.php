<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Jobs;

use Hypervel\Reverb\Connection;
use Hypervel\Reverb\Events\ConnectionPruned;
use Hypervel\Reverb\Jobs\PruneStaleConnections;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Hypervel\Reverb\Servers\Hypervel\Connection as Socket;
use Hypervel\Tests\Reverb\Fixtures\FakeConnection;
use Hypervel\Tests\Reverb\TestCase;
use Hypervel\WebSocketServer\Exceptions\WebSocketMessageException;
use JMac\Testing\Double;
use Swoole\WebSocket\Server;

use function range;
use function time;

class PruneStaleConnectionsTest extends TestCase
{
    public function testCleansUpStaleConnectionsIncludingConnectionsWithoutSubscriptions(): void
    {
        $connections = static::factory(5);

        collect($connections)->each(function ($connection, int $index): void {
            $connection->setLastSeenAt(time() - 60 * 10);
            $connection->setHasBeenPinged();
            $this->addToWebSocketHandler($index + 1, $connection->connection());
        });

        (new PruneStaleConnections)->handle($this->app->make(ChannelManager::class));

        // Verify all stale connections were disconnected
        collect($connections)->each(function ($connection): void {
            $connection->connection()->assertHasBeenTerminated();
        });
    }

    public function testDoesNotCallUnsubscribeFromAllDirectly(): void
    {
        $connections = static::factory(1);

        $channelManager = Double::for(ChannelManager::class)->strict();
        $this->app->singleton(ChannelManager::class, fn () => $channelManager);

        collect($connections)->each(function ($connection): void {
            $connection->setLastSeenAt(time() - 60 * 10);
            $connection->setHasBeenPinged();
            $this->addToWebSocketHandler(1, $connection->connection());
        });

        (new PruneStaleConnections)->handle($channelManager);

        // PruneStaleConnections should NOT call unsubscribeFromAll directly.
        // It should only disconnect the connection, and the onClose → Server::close()
        // path handles the unsubscribe. Calling it directly causes double-unsubscribe
        // which decrements SharedState counters twice.
        $channelManager->received('for')->never();
    }

    public function testRejectedDisconnectOnlyReportsLaterSuccessfulPrunes(): void
    {
        $server = Double::for(Server::class)->strict();
        $server->allows('isEstablished')->returns(true);
        $server->allows('push')->returns(true);
        $server->expects('disconnect')->with(1)->returns(false);
        $later = new FakeConnection;
        $failed = new Connection(new Socket($server, 1), $later->app(), null);
        foreach ([$failed, $later] as $index => $connection) {
            $connection->setLastSeenAt(time() - 600);
            $connection->ping();
            $this->addToWebSocketHandler($index + 1, $connection);
        }

        $pruned = [];
        $this->app->make('events')->listen(ConnectionPruned::class, static function (ConnectionPruned $event) use (&$pruned): void {
            $pruned[] = $event->connection->connection();
        });

        $this->assertThrows(
            fn () => (new PruneStaleConnections)->handle($this->app->make(ChannelManager::class)),
            WebSocketMessageException::class,
        );
        $this->assertSame([$later], $pruned);
    }

    public function testDispatchesConnectionPrunedWithTheStaleConnection(): void
    {
        $connections = [];

        foreach (range(1, 5) as $fd) {
            // The presence subscription comes second, so the event must prefer it over the first match.
            $connection = $this->subscribeConnection('test-channel');
            $this->subscribeConnection('presence-test-channel', ['user_id' => 1, 'user_info' => ['name' => 'Taylor']], $connection);
            $connection->setLastSeenAt(time() - 60 * 10);
            $connection->setHasBeenPinged();
            $this->addToWebSocketHandler($fd, $connection);
            $connections[] = $connection;
        }

        $events = [];
        $this->app->make('events')->listen(ConnectionPruned::class, function (ConnectionPruned $event) use (&$events): void {
            $events[] = $event;
        });

        (new PruneStaleConnections)->handle($this->app->make(ChannelManager::class));

        $this->assertCount(5, $events);

        foreach ($events as $index => $event) {
            $this->assertSame($connections[$index], $event->connection->connection());
            $this->assertSame(1, $event->connection->data('user_id'));
        }

        // The onClose path owns unsubscribing, even when listeners need the subscriptions.
        $this->assertCount(5, $this->channels()->find('presence-test-channel')->connections());
    }

    public function testOnlyReadsTheChannelsAStaleConnectionIsSubscribedTo(): void
    {
        $connection = new FakeConnection;
        $connection->setLastSeenAt(time() - 60 * 10);
        $connection->setHasBeenPinged();
        $this->addToWebSocketHandler(1, $connection);

        $subscribed = Double::for(new ArrayChannelConnectionManager)->passthru();
        $unrelated = Double::for(new ArrayChannelConnectionManager)->passthru();

        $channelConnectionManager = Double::for(ChannelConnectionManager::class)->strict();
        $channelConnectionManager->allows('for')->with('private-test-channel-1')->returns($subscribed);
        $channelConnectionManager->allows('for')->with('test-channel-2')->returns($unrelated);
        $this->app->instance(ChannelConnectionManager::class, $channelConnectionManager);

        $this->subscribeConnection('private-test-channel-1', ['user_id' => 1], $connection);
        $this->subscribeConnection('test-channel-2');

        $unrelated->expects('all')->never();
        $unrelated->expects('find')->never();
        $unrelated->expects('findById')->never();

        $pruned = [];
        $this->app->make('events')->listen(ConnectionPruned::class, function (ConnectionPruned $event) use (&$pruned): void {
            $pruned[] = $event->connection->data('user_id');
        });

        (new PruneStaleConnections)->handle($this->app->make(ChannelManager::class));

        $this->assertSame([1], $pruned);
    }

    public function testPrefersTheVerifiedUserOverTheUserDataOfAPublicChannel(): void
    {
        $connection = $this->subscribeConnection('test-channel', ['user_id' => 2]);
        $this->subscribeConnection('presence-test-channel', ['user_id' => 1], $connection);
        $connection->setLastSeenAt(time() - 60 * 10);
        $connection->setHasBeenPinged();
        $this->addToWebSocketHandler(1, $connection);

        $pruned = [];
        $this->app->make('events')->listen(ConnectionPruned::class, function (ConnectionPruned $event) use (&$pruned): void {
            $pruned[] = $event->connection->data('user_id');
        });

        (new PruneStaleConnections)->handle($this->app->make(ChannelManager::class));

        $this->assertSame([1], $pruned);
    }
}
