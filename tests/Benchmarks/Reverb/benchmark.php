#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Reverb\Application as ReverbApplication;
use Hypervel\Reverb\Connection;
use Hypervel\Reverb\Contracts\Logger;
use Hypervel\Reverb\Events\MessageSent;
use Hypervel\Reverb\Jobs\PruneStaleConnections;
use Hypervel\Reverb\Loggers\NullLogger;
use Hypervel\Reverb\Protocols\Pusher\Channels\Channel;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\EventDispatcher;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Hypervel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;
use Hypervel\Reverb\Servers\Hypervel\Connection as Socket;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\WebSocketServer\Sender;
use Swoole\Server;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server as WebSocketServer;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

/**
 * Count accepted frames without including network latency.
 */
final class CountingServer extends WebSocketServer
{
    public int $sent = 0;

    public function __construct()
    {
    }

    public function connection_info(int $fd, int $reactor_id = -1, bool $ignoreError = false): array|false
    {
        return ['websocket_status' => WEBSOCKET_STATUS_ACTIVE];
    }

    public function isEstablished(int $fd): bool
    {
        return true;
    }

    public function push(int $fd, Frame|string $data, int $opcode = 1, int $flags = 1): bool
    {
        ++$this->sent;

        return true;
    }
}

Bootstrapper::bootstrap();
$app = Application::create(options: ['load_environment_variables' => false]);

try {
    $app->instance(Logger::class, new NullLogger);
    $app->bind(ChannelConnectionManager::class, ArrayChannelConnectionManager::class);
    $app->instance(ChannelManager::class, $manager = new ArrayChannelManager);
    $app->instance(Server::class, $server = new CountingServer);
    $application = new ReverbApplication('1', 'key', 'secret', 60, 30, [], 10000);
    $channels = $manager->for($application);
    // Older revisions pass the native server through Sender.
    $transport = property_exists(Socket::class, 'sender') ? new Sender($app) : $server;
    $members = new ReflectionProperty(Channel::class, 'connections');
    $subscribe = static function (string $name, int $fd) use ($channels, $application, $members, $transport): Connection {
        $connection = new Connection(new Socket($transport, $fd), $application, null);
        $members->getValue($channels->findOrCreate($name))->add($connection, []);
        $connection->addChannel($name);

        return $connection;
    };

    $observed = 0;
    $observe = getenv('REVERB_BENCHMARK_LISTENER') === '1';
    if ($observe) {
        $app->make('events')->listen(MessageSent::class, static function () use (&$observed): void {
            ++$observed;
        });
    }

    $scenarios = [];
    $measure = static function (string $name, int $recipients, Closure $send) use (&$scenarios, $server, $observe, &$observed): void {
        $scenarios[$name] = static function (int $operations) use ($server, $send, $recipients, $observe, &$observed): void {
            $server->sent = $observed = 0;
            for ($index = 0; $index < $operations; ++$index) {
                $send();
            }

            if ($server->sent !== $operations * $recipients || ($observe && $observed !== $server->sent)) {
                throw new RuntimeException('Unexpected number of frames or events.');
            }
        };
    };

    $payload = ['event' => 'item.added', 'data' => '{"item":15}'];
    foreach ([1, 100, 1000] as $count) {
        $name = "team.{$count}";
        for ($fd = 1; $fd <= $count; ++$fd) {
            $origin = $subscribe($name, $fd);
        }
        $channel = $channels->find($name);
        $event = $payload + ['channel' => $name];
        $measure("all-{$count}", $count, static fn () => $channel->broadcast($event));
        $measure("except-{$count}", $count - 1, static fn () => $channel->broadcast($event, $origin));
    }

    $names = [];
    for ($index = 0; $index < 5000; ++$index) {
        $last = $subscribe("feed.{$index}", 1001 + $index);
        if ($index >= 4900) {
            $names[] = "feed.{$index}";
        }
    }

    $single = $payload + ['channel' => 'feed.4999'];
    $multi = $payload + ['channels' => $names];
    $measure('single', 1, static fn () => EventDispatcher::dispatchSynchronously($application, $single, fanOut: false));
    $measure('multi', 100, static fn () => EventDispatcher::dispatchSynchronously($application, $multi, fanOut: false));

    $receiver = new class($application) extends PusherPubSubIncomingMessageHandler {
        public function __construct(private ReverbApplication $application)
        {
        }

        protected function resolveApplication(string $appId): ReverbApplication
        {
            return $this->application;
        }
    };

    foreach (['remote' => '0.0', 'last' => $last->id()] as $name => $socketId) {
        $message = json_encode(['type' => 'message', 'app_id' => '1', 'socket_id' => $socketId, 'payload' => $single], JSON_THROW_ON_ERROR);
        $measure($name, $name === 'remote' ? 1 : 0, static fn () => $receiver->handle($message));
    }

    $lookup = (new ReflectionMethod(PruneStaleConnections::class, 'channelConnection'))->getClosure(new PruneStaleConnections);
    $scenarios['pruned'] = static function (int $operations) use ($lookup, $channels, $last): void {
        for ($index = 0; $index < $operations; ++$index) {
            $subscription = $lookup($channels, $last);
        }

        if ($subscription !== $channels->find('feed.4999')->find($last)) {
            throw new RuntimeException('Expected the existing subscription.');
        }
    };

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $app->terminate();
    } finally {
        HandleExceptions::release($app);
    }
}
