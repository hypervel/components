#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Engine\Channel;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Redis\Subscriber\Message;
use Hypervel\Redis\Subscriber\Subscriber;
use Hypervel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;
use Hypervel\Reverb\Servers\Hypervel\Scaling\RedisPubSubProvider;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class BufferedSubscriber extends Subscriber
{
    /**
     * Supply buffered messages without opening a Redis socket.
     */
    public function __construct(private Channel $messages)
    {
    }

    /**
     * Return the message channel.
     */
    public function channel(): Channel
    {
        return $this->messages;
    }
}

class BenchmarkProvider extends RedisPubSubProvider
{
    /**
     * Consume one burst through the subscriber's normal delivery loop.
     */
    public function consume(Channel $messages): void
    {
        $this->consumeMessages(new BufferedSubscriber($messages), $this->channel);
    }
}

Bootstrapper::bootstrap();
$app = Application::create(options: ['load_environment_variables' => false]);

try {
    $app->make('config')->set('database.connections.subscriber', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'pool' => ['testing_enabled' => true, 'max_connections' => 1],
    ]);
    $provider = new BenchmarkProvider(new PusherPubSubIncomingMessageHandler, $app->make('redis')->connection(), 'reverb');
    $database = $app->make('db');
    $handled = 0;
    $provider->listen('plain', static function () use (&$handled): void {
        ++$handled;
    });
    $provider->listen('query', static function () use ($database, &$handled): void {
        $handled += $database->connection('subscriber')->selectOne('select 1 as n')->n;
    });

    $scenarios = [];
    foreach (['plain', 'query'] as $type) {
        $message = new Message('reverb', json_encode(['type' => $type], JSON_THROW_ON_ERROR));

        foreach ([1, 100] as $count) {
            $scenarios["{$type}-{$count}"] = static function (int $operations) use ($count, $message, $provider, &$handled): void {
                $flags = Runtime::getHookFlags();
                Runtime::setHookFlags($flags & ~SWOOLE_HOOK_PDO_SQLITE);
                $handled = 0;

                try {
                    for ($index = 0; $index < $operations; ++$index) {
                        $messages = new Channel(100);
                        for ($number = 0; $number < $count; ++$number) {
                            $messages->push($message);
                        }

                        // A closed channel drains its buffer and then ends the loop without a network wait.
                        $messages->close();
                        $provider->consume($messages);
                    }
                } finally {
                    Runtime::setHookFlags($flags);
                }

                if ($handled !== $operations * $count) {
                    throw new RuntimeException('Unexpected number of messages handled.');
                }
            };
        }
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $app->terminate();
    } finally {
        HandleExceptions::release($app);
    }
}
