<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Protocols\Pusher;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Coroutine\Waiter;
use Hypervel\Reverb\Connection;
use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Contracts\WebSocketConnection;
use Hypervel\Reverb\Events\ChannelRemoved;
use Hypervel\Reverb\Events\ConnectionClosed;
use Hypervel\Reverb\Events\ConnectionEstablished;
use Hypervel\Reverb\Events\MessageReceived;
use Hypervel\Reverb\Events\MessageSent;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\EventHandler;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\InvalidMessageFormat;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\RateLimitExceeded;
use Hypervel\Reverb\Protocols\Pusher\Managers\ScopedChannelManager;
use Hypervel\Reverb\Protocols\Pusher\Server;
use Hypervel\Reverb\Servers\Hypervel\Connection as Socket;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Reverb\Fixtures\FakeConnection;
use Hypervel\Tests\Reverb\TestCase;
use Hypervel\WebSocketServer\Exceptions\WebSocketMessageException;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\WebSocket\Server as WebSocketServer;
use Throwable;

use function hash_hmac;
use function json_decode;
use function json_encode;
use function str_repeat;

class ServerTest extends TestCase
{
    protected Server $server;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $this->app->make(Server::class);
    }

    public function testCanHandleAConnection(): void
    {
        $this->server->open($connection = new FakeConnection);

        $this->assertNotNull($connection->lastSeenAt());
        $this->assertTrue($connection->isEstablished());

        $connection->assertReceived([
            'event' => 'pusher:connection_established',
            'data' => json_encode([
                'socket_id' => $connection->id(),
                'activity_timeout' => 30,
            ]),
        ]);
    }

    public function testRejectedHandshakeDoesNotEstablishTheConnectionOrSendAnotherFrame(): void
    {
        Event::fake([MessageSent::class, ConnectionEstablished::class]);
        $server = Double::for(WebSocketServer::class)->strict();
        $server->expects('isEstablished')->with(42)->returns(true);
        $server->expects('push')->with(42, Argument::type('string'), WEBSOCKET_OPCODE_TEXT)->returns(false);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::type(WebSocketMessageException::class));
        $this->app->instance(ExceptionHandler::class, $handler);
        $connection = new Connection(new Socket($server, 42), (new FakeConnection)->app(), null);

        $this->server->open($connection);

        $this->assertFalse($connection->isEstablished());
        Event::assertNotDispatched(MessageSent::class);
        Event::assertNotDispatched(ConnectionEstablished::class);
    }

    #[TestWith([null], 'canceled listener')]
    #[TestWith(['release'], 'canceled listener and failed release')]
    #[TestWith(['listener'], 'failed listener and canceled release')]
    public function testCanceledOpenReleasesItsSlotWithoutSendingAProtocolError(?string $failedStep): void
    {
        config()->set('reverb.apps.apps.0.max_connections', 1);
        $failure = new RuntimeException('Handshake failed.');
        $cancellation = $failedStep === 'listener'
            ? new RuntimeException('Release cleanup failed.', previous: new CanceledException)
            : new CanceledException;
        $listenerFailure = $failedStep === 'listener' ? $failure : $cancellation;
        Event::listen(ConnectionEstablished::class, static fn () => throw $listenerFailure);

        $state = Double::for(SharedState::class)->strict();
        $state->expects('acquireConnectionSlot')->with('123456', 1)->returns(true);
        $release = $state->expects('releaseConnectionSlot')->with('123456');
        $handler = Double::for(ExceptionHandler::class)->strict();

        if ($failedStep === null) {
            $handler->expects('report')->never();
        } else {
            $release->throws($failedStep === 'release' ? $failure : $cancellation);
            $handler->expects('report')->with(Argument::same($failure));
        }

        $this->app->instance(SharedState::class, $state);
        $this->app->instance(ExceptionHandler::class, $handler);
        $connection = new FakeConnection;
        $caught = null;

        try {
            $this->server->open($connection);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
        $this->assertFalse($connection->hasAcquiredConnectionSlot());
        $this->assertFalse($connection->isEstablished());
        $connection->assertReceivedCount(1);
        $this->assertSame('pusher:connection_established', json_decode($connection->messages[0], true)['event']);
    }

    #[TestWith([false], 'during the listener')]
    #[TestWith([true], 'while reporting the listener failure')]
    public function testTimedOutMessageDoesNotSendOrReportAProtocolError(bool $whileReporting): void
    {
        $handler = Double::for(ExceptionHandler::class)->strict();
        $wait = static function (): void {
            Coroutine::sleep(1);
        };

        if ($whileReporting) {
            $failure = new RuntimeException('Message listener failed.');
            Event::listen(MessageReceived::class, static fn () => throw $failure);
            $handler->expects('report')->with(Argument::same($failure))->resolves($wait);
        } else {
            Event::listen(MessageReceived::class, $wait);
            $handler->expects('report')->never();
        }

        $this->app->instance(ExceptionHandler::class, $handler);
        $connection = new FakeConnection;
        $caught = null;

        try {
            (new Waiter(0.01))->wait(fn () => $this->server->message($connection, '{"event":"pusher:ping"}'));
        } catch (WaitTimeoutException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(WaitTimeoutException::class, $caught);
        $this->assertSame(['{"event":"pusher:pong"}'], $connection->messages);
    }

    public function testCanHandleADisconnection(): void
    {
        $scopedManager = Double::for(ScopedChannelManager::class)->strict();
        $scopedManager->allows('unsubscribeFromAll');

        $channelManager = Double::for(ChannelManager::class)->strict();
        $channelManager->allows('for')->returns($scopedManager);

        $this->app->singleton(ChannelManager::class, fn () => $channelManager);
        $this->app->forgetInstance(Server::class);
        $server = $this->app->make(Server::class);

        $server->open($connection = new FakeConnection);
        $server->close($connection);

        $scopedManager->received('unsubscribeFromAll')->with(Argument::same($connection))->times(1);
    }

    public function testCanHandleANewMessage(): void
    {
        $this->server->open($connection = new FakeConnection);
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'test-channel',
                    'auth' => '123',
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:connection_established',
            'data' => json_encode([
                'socket_id' => $connection->id(),
                'activity_timeout' => 30,
            ]),
        ]);

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'test-channel',
        ]);
    }

    public function testDecodesJsonStringEventData(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => json_encode(['channel' => 'test-channel']),
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'test-channel',
        ]);
    }

    public function testKeepsEventDataThatIsNotJson(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:ping',
                'data' => '',
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:pong',
        ]);
        $connection->assertReceivedCount(1);
    }

    public function testSendsAnErrorIfSomethingFails(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            'Hi'
        );

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'private-test-channel',
                    'auth' => '123',
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4009,
                'message' => 'Connection is unauthorized',
            ]),
        ]);
    }

    public function testRejectsScalarSubscriptionDataBeforePublishingSharedMembership(): void
    {
        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')->never();
        $this->app->instance(ExceptionHandler::class, $exceptionHandler);

        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'public-channel',
                    'channel_data' => '1',
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);

        $this->assertSame(
            0,
            $this->app->make(SharedState::class)->getSubscriptionCount('123456', 'public-channel'),
        );
        $this->assertNull($this->channels()->find('public-channel'));
    }

    public function testReportsUnexpectedMessageFailuresWithoutChangingTheClientPayload(): void
    {
        $exception = new RuntimeException('Internal handler failure');
        $handler = Double::for(EventHandler::class)->strict();
        $handler->expects('handle')->throws($exception);

        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')->with(Argument::same($exception));
        $this->app->instance(ExceptionHandler::class, $exceptionHandler);

        $server = $this->app->makeWith(Server::class, ['handler' => $handler]);
        $server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:ping',
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testRejectedErrorFramesAreReportedWithoutLosingTheOriginalFailure(): void
    {
        $failure = new RuntimeException('Internal handler failure');
        $rejection = new WebSocketMessageException('Socket closed');
        $socket = Double::for(WebSocketConnection::class)->strict();
        $socket->allows('id')->returns(42);
        $socket->expects('send')->times(2)->throws($rejection);
        $connection = new Connection($socket, (new FakeConnection)->app(), null);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($failure));
        $handler->expects('report')->with(Argument::same($rejection))->times(2);
        $this->app->instance(ExceptionHandler::class, $handler);

        $this->server->error($connection, $failure);
        $this->server->error($connection, new InvalidMessageFormat);
    }

    public function testCanSubscribeAUserToAChannel(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'test-channel',
                    'auth' => '',
                ],
            ])
        );

        $this->assertNotNull($connection->lastSeenAt());

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'test-channel',
        ]);
    }

    public function testCanSubscribeAUserToAPrivateChannel(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'private-test-channel',
                    'auth' => 'app-key:' . hash_hmac('sha256', $connection->id() . ':private-test-channel', 'reverb-secret'),
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'private-test-channel',
        ]);
    }

    public function testCanSubscribeAUserToAPresenceChannel(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'presence-test-channel',
                    'auth' => 'app-key:' . hash_hmac('sha256', $connection->id() . ':presence-test-channel', 'reverb-secret'),
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => json_encode([
                'presence' => [
                    'count' => 0,
                    'ids' => [],
                    'hash' => [],
                ],
            ]),
            'channel' => 'presence-test-channel',
        ]);
    }

    public function testReceivesNoDataWhenNoPreviousEventTriggeredWhenJoiningACacheChannel(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'cache-test-channel',
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'cache-test-channel',
        ]);
        $connection->assertReceived([
            'event' => 'pusher:cache_miss',
            'channel' => 'cache-test-channel',
        ]);
        $connection->assertReceivedCount(2);
    }

    public function testReceivesLastTriggeredEventWhenJoiningACacheChannel(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'cache-test-channel',
                ],
            ])
        );

        $channel = $this->channels()->find('cache-test-channel');

        $channel->broadcast(['foo' => 'bar']);

        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'cache-test-channel',
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'cache-test-channel',
        ]);
        $connection->assertReceived(['foo' => 'bar']);
        $connection->assertReceivedCount(2);
    }

    public function testUnsubscribesAUserFromAChannelOnDisconnection(): void
    {
        $this->server->open($connection = new FakeConnection);
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel'],
            ])
        );

        $this->assertCount(1, $this->channels()->find('test-channel')->connections());

        $this->server->close($connection);

        $this->assertNull($this->channels()->find('test-channel'));
    }

    public function testUnsubscribesAUserFromAPrivateChannelOnDisconnection(): void
    {
        $connection = new FakeConnection;
        $this->server->open($connection);
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'private-test-channel',
                    'auth' => static::validAuth($connection->id(), 'private-test-channel'),
                ],
            ])
        );

        $this->assertCount(1, $this->channels()->find('private-test-channel')->connections());

        $this->server->close($connection);

        $this->assertNull($this->channels()->find('private-test-channel'));
    }

    public function testUnsubscribesAUserFromAPresenceChannelOnDisconnection(): void
    {
        $connection = new FakeConnection;
        $this->server->open($connection);
        $data = json_encode(['user_id' => 1, 'user_info' => ['name' => 'Test']]);
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'presence-test-channel',
                    'auth' => static::validAuth($connection->id(), 'presence-test-channel', $data),
                    'channel_data' => $data,
                ],
            ])
        );

        $this->assertCount(1, $this->channels()->find('presence-test-channel')->connections());

        $this->server->close($connection);

        $this->assertNull($this->channels()->find('presence-test-channel'));
    }

    public function testLimitsTheNumberOfChannelsAConnectionCanSubscribeTo(): void
    {
        config()->set('reverb.apps.apps.0.max_channels_per_connection', 3);

        $this->server->open($connection = new FakeConnection);

        for ($i = 0; $i < 3; ++$i) {
            $this->server->message(
                $connection,
                json_encode([
                    'event' => 'pusher:subscribe',
                    'data' => ['channel' => "test-channel-{$i}"],
                ])
            );
        }

        $connection->resetReceived();

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-3'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:subscription_error',
            'data' => json_encode([
                'type' => 'LimitReached',
                'error' => 'Connection is over channel quota',
                'status' => 4300,
            ]),
            'channel' => 'test-channel-3',
        ]);
        $this->assertNull($this->channels()->find('test-channel-3'));

        $connection->resetReceived();

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-0'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'test-channel-0',
        ]);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:unsubscribe',
                'data' => ['channel' => 'test-channel-0'],
            ])
        );

        $connection->resetReceived();

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-3'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'test-channel-3',
        ]);
    }

    public function testLimitsTheLengthOfChannelNames(): void
    {
        $this->server->open($connection = new FakeConnection);

        $validName = str_repeat('a', 164);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => $validName],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => $validName,
        ]);

        $tooLongName = str_repeat('b', 165);
        $connection->resetReceived();

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => $tooLongName],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:subscription_error',
            'data' => json_encode([
                'type' => 'InvalidChannelName',
                'error' => 'Channel name is too long',
                'status' => 4300,
            ]),
            'channel' => $tooLongName,
        ]);
        $this->assertNull($this->channels()->find($tooLongName));
    }

    #[DataProvider('invalidOriginProvider')]
    public function testRejectsAConnectionFromAnInvalidOrigin(string $origin, array $allowedOrigins): void
    {
        config()->set('reverb.apps.apps.0.allowed_origins', $allowedOrigins);
        config()->set('reverb.apps.apps.0.max_connections', 1);
        $state = Double::for(SharedState::class)->strict();
        $state->expects('acquireConnectionSlot')->never();
        $this->app->instance(SharedState::class, $state);

        $this->server->open($connection = new FakeConnection(origin: $origin));

        $this->assertFalse($connection->isEstablished());
        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4009,
                'message' => 'Origin not allowed',
            ]),
        ]);
    }

    /**
     * Provide disallowed connection origins.
     */
    public static function invalidOriginProvider(): array
    {
        return [
            'localhost' => ['http://localhost', ['laravel.com']],
            'subdomain' => ['http://sub.laravel.com', ['laravel.com']],
            'wildcard' => ['http://laravel.com', ['*.laravel.com']],
        ];
    }

    public function testRejectsAConnectionWithoutAnOrigin(): void
    {
        config()->set('reverb.apps.apps.0.allowed_origins', ['localhost']);

        $webSocket = Double::for(WebSocketConnection::class)->strict();
        $webSocket->expects('send');
        $application = $this->app->make(ApplicationProvider::class)
            ->findByKey('reverb-key');
        $connection = new Connection($webSocket, $application, null);

        $this->server->open($connection);

        $this->assertFalse($connection->isEstablished());
    }

    #[DataProvider('validOriginProvider')]
    public function testAcceptsAConnectionFromAValidOrigin(string $origin, array $allowedOrigins): void
    {
        config()->set('reverb.apps.apps.0.allowed_origins', $allowedOrigins);
        $this->server->open($connection = new FakeConnection(origin: $origin));

        $this->assertTrue($connection->isEstablished());
        $connection->assertReceived([
            'event' => 'pusher:connection_established',
            'data' => json_encode([
                'socket_id' => $connection->id(),
                'activity_timeout' => 30,
            ]),
        ]);
    }

    /**
     * Provide allowed connection origins.
     */
    public static function validOriginProvider(): array
    {
        return [
            'localhost' => ['http://localhost', ['localhost']],
            'wildcard' => ['http://sub.localhost', ['localhost', '*.localhost']],
        ];
    }

    public function testRejectsAConnectionWhenTheAppIsOverTheConnectionLimit(): void
    {
        config()->set('reverb.apps.apps.0.max_connections', 1);
        $this->server->open($connection = new FakeConnection);
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'my-channel',
                ],
            ])
        );
        $this->server->open($connectionTwo = new FakeConnection);

        $this->assertTrue($connection->isEstablished());
        $this->assertFalse($connectionTwo->isEstablished());
        $connectionTwo->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4004,
                'message' => 'Application is over connection quota',
            ]),
        ]);
    }

    public function testSendsAnErrorIfSomethingFailsForEventType(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => [],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testSendsAnErrorIfSomethingFailsForDataType(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => 'sfsfsfs',
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testSendsAnErrorIfSomethingFailsForDataChannelType(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => []],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);

        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => null],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testSendsAnErrorIfSomethingFailsForDataAuthType(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'presence-test-channel',
                    'auth' => [],
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testSendsAnErrorIfSomethingFailsForDataChannelDataType(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'presence-test-channel',
                    'auth' => '',
                    'channel_data' => [],
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);

        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => [
                    'channel' => 'presence-test-channel',
                    'auth' => '',
                    'channel_data' => 'Hello',
                ],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testSendsAnErrorIfSomethingFailsForChannelType(): void
    {
        $this->server->message(
            $connection = new FakeConnection,
            json_encode([
                'event' => 'client-start-typing',
                'channel' => [],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4200,
                'message' => 'Invalid message format',
            ]),
        ]);
    }

    public function testRejectsAMessageWhenTheRateLimitIsExceeded(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => 3,
            'decay_seconds' => 1,
            'terminate_on_limit' => false,
        ]);

        $this->server->open($connection = new FakeConnection);

        for ($i = 0; $i < 3; ++$i) {
            $this->server->message(
                $connection,
                json_encode([
                    'event' => 'pusher:subscribe',
                    'data' => ['channel' => 'test-channel-' . $i],
                ])
            );
        }

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-overflow'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'Rate limit exceeded',
            ]),
        ]);

        $this->assertFalse($connection->wasTerminated);
    }

    public function testEnforcesRateLimitConfiguredWithNumericStrings(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => '1',
            'decay_seconds' => '60',
            'terminate_on_limit' => false,
        ]);

        $this->server->open($connection = new FakeConnection);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel'],
            ])
        );

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-overflow'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'Rate limit exceeded',
            ]),
        ]);
    }

    #[DefineEnvironment('withInvalidRateLimiterConfiguration')]
    public function testMessageRateLimiterIsIndependentOfRateLimiterConfiguration(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => 1,
            'decay_seconds' => 60,
            'terminate_on_limit' => false,
        ]);

        $this->server->open($connection = new FakeConnection);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'test-channel',
        ]);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-overflow'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'Rate limit exceeded',
            ]),
        ]);

        $this->assertFalse($connection->wasTerminated);
    }

    /**
     * Remove the configured rate limiter store.
     */
    protected function withInvalidRateLimiterConfiguration(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $stores = $config->array('rate-limiter.stores');
        unset($stores['worker-array']);

        $config->set('rate-limiter.default', 'missing');
        $config->set('rate-limiter.stores', $stores);
    }

    public function testCloseClearsInitializedMessageRateLimiterState(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => 1,
            'decay_seconds' => 60,
            'terminate_on_limit' => false,
        ]);

        $this->server->open($connection = new FakeConnection);
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel'],
            ])
        );

        $this->assertTrue($connection->hasInitializedRateLimiter());

        $this->server->close($connection);

        $this->assertFalse($connection->hasInitializedRateLimiter());

        $connection->resetReceived();

        // Probe the cleared limiter state directly; production does not receive messages after close.
        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'fresh-channel'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher_internal:subscription_succeeded',
            'data' => '{}',
            'channel' => 'fresh-channel',
        ]);
    }

    public function testTerminatesTheConnectionWhenRateLimitIsExceededAndConfiguredToTerminate(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => 1,
            'decay_seconds' => 1,
            'terminate_on_limit' => true,
        ]);

        $this->server->open($connection = new FakeConnection);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel'],
            ])
        );

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel-2'],
            ])
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'Rate limit exceeded',
            ]),
        ]);

        $this->assertTrue($connection->wasTerminated);
    }

    public function testTerminatesTheConnectionWhenSendingTheRateLimitErrorFails(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => 1,
            'decay_seconds' => 1,
            'terminate_on_limit' => true,
        ]);

        $this->server->open($connection = new RateLimitErrorThrowingConnection);

        $this->server->message(
            $connection,
            json_encode([
                'event' => 'pusher:subscribe',
                'data' => ['channel' => 'test-channel'],
            ])
        );

        $this->assertThrows(
            fn () => $this->server->message(
                $connection,
                json_encode([
                    'event' => 'pusher:subscribe',
                    'data' => ['channel' => 'test-channel-2'],
                ])
            ),
            RuntimeException::class,
            'Rate limit error delivery failed.',
        );

        $this->assertTrue($connection->wasTerminated);
    }

    public function testEnabledPartialRateLimitingUsesItsDefaults(): void
    {
        config()->set('reverb.apps.apps.0.rate_limiting', [
            'enabled' => true,
            'max_attempts' => 1,
        ]);

        $connection = new FakeConnection;

        foreach (['test-channel', 'test-channel-overflow'] as $channel) {
            $this->server->message(
                $connection,
                json_encode([
                    'event' => 'pusher:subscribe',
                    'data' => ['channel' => $channel],
                ])
            );
        }

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'Rate limit exceeded',
            ]),
        ]);
        $this->assertFalse($connection->wasTerminated);
    }

    public function testAllowsUnlimitedMessagesWhenNoRateLimitIsConfigured(): void
    {
        $this->server->open($connection = new FakeConnection);

        for ($i = 0; $i < 10; ++$i) {
            $this->server->message(
                $connection,
                json_encode([
                    'event' => 'pusher:subscribe',
                    'data' => ['channel' => 'test-channel-' . $i],
                ])
            );
        }

        $connection->assertReceivedCount(11);
    }

    public function testAllowReceivingClientEventWithEmptyData(): void
    {
        $channel = $this->channels()->findOrCreate('private-chat.1');

        $connection = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => 1]))->first();
        $channel->subscribe(
            $connection->connection(),
            static::validAuth($connection->id(), 'private-chat.1', $data = json_encode($connection->data())),
            $data
        );

        $this->server->message(
            $connection->connection(),
            json_encode([
                'event' => 'client-start-typing',
                'channel' => 'private-chat.1',
            ])
        );

        $connection->connection()->assertNothingReceived();
    }

    public function testCloseDoesNotTerminateTheConnection(): void
    {
        $scopedManager = Double::for(ScopedChannelManager::class)->strict();
        $scopedManager->allows('unsubscribeFromAll');

        $channelManager = Double::for(ChannelManager::class)->strict();
        $channelManager->allows('for')->returns($scopedManager);

        $this->app->singleton(ChannelManager::class, fn () => $channelManager);
        $this->app->forgetInstance(Server::class);
        $server = $this->app->make(Server::class);

        $connection = new FakeConnection;
        $server->open($connection);
        $server->close($connection);

        // close() is the "client already disconnected" cleanup path.
        // It should not try to terminate/disconnect the connection again —
        // the fd is already gone.
        $this->assertFalse($connection->wasTerminated);
    }

    public function testCloseSetsDisconnectingFlag(): void
    {
        $scopedManager = Double::for(ScopedChannelManager::class)->strict();
        $scopedManager->allows('unsubscribeFromAll');

        $channelManager = Double::for(ChannelManager::class)->strict();
        $channelManager->allows('for')->returns($scopedManager);

        $this->app->singleton(ChannelManager::class, fn () => $channelManager);
        $this->app->forgetInstance(Server::class);
        $server = $this->app->make(Server::class);

        $connection = new FakeConnection;
        $this->assertFalse($connection->isDisconnecting());

        $server->open($connection);
        $server->close($connection);

        $this->assertTrue($connection->isDisconnecting());
    }

    public function testConnectionEstablishedEventIsDispatched(): void
    {
        Event::fake();

        $this->server->open($connection = new FakeConnection);

        Event::assertDispatched(ConnectionEstablished::class, function (ConnectionEstablished $event) use ($connection) {
            return $event->connection === $connection;
        });
    }

    public function testConnectionEstablishedEventNotDispatchedOnFailure(): void
    {
        Event::fake();

        config()->set('reverb.apps.apps.0.allowed_origins', ['laravel.com']);
        $this->server->open(new FakeConnection(origin: 'http://localhost'));

        Event::assertNotDispatched(ConnectionEstablished::class);
    }

    public function testCloseReportsAListenerFailureWithoutLosingTheChannelFailure(): void
    {
        $this->server->open($connection = new FakeConnection);
        $this->channels()->findOrCreate('test-channel')->subscribe($connection);
        $channelFailure = new RuntimeException('Channel removal failed.');
        $closeFailure = new RuntimeException('Close listener failed.');
        Event::listen(ChannelRemoved::class, static fn () => throw $channelFailure);
        Event::listen(ConnectionClosed::class, static fn () => throw $closeFailure);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($closeFailure));
        $this->app->instance(ExceptionHandler::class, $handler);

        try {
            $this->server->close($connection);
        } catch (RuntimeException $caught) {
        }

        $this->assertSame($channelFailure, $caught ?? null);
    }

    public function testConnectionClosedEventIsDispatched(): void
    {
        Event::fake();

        $connection = new FakeConnection;
        $this->server->open($connection);
        $this->server->close($connection);

        Event::assertDispatched(ConnectionClosed::class, function (ConnectionClosed $event) use ($connection) {
            return $event->connection === $connection;
        });
    }
}

class RateLimitErrorThrowingConnection extends FakeConnection
{
    /**
     * Send a message to the connection.
     */
    public function send(string $message): void
    {
        // The active check makes this fixture fail against terminate-before-send ordering.
        if (! $this->wasTerminated && $message === json_encode((new RateLimitExceeded)->payload())) {
            throw new RuntimeException('Rate limit error delivery failed.');
        }

        parent::send($message);
    }
}
