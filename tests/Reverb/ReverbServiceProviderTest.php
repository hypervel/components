<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Redis\RedisProxy;
use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Contracts\Logger;
use Hypervel\Reverb\Jobs\PingInactiveConnections;
use Hypervel\Reverb\Jobs\PruneStaleConnections;
use Hypervel\Reverb\Loggers\NullLogger;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Hypervel\Reverb\ReverbServiceProvider;
use Hypervel\Reverb\Servers\Hypervel\Contracts\PubSubIncomingMessageHandler;
use Hypervel\Reverb\Webhooks\WebhookBatchBuffer;
use Hypervel\Support\Facades\Log;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Table;
use Throwable;

use function array_replace_recursive;
use function str_contains;

class ReverbServiceProviderTest extends TestCase
{
    public function testRegistersWebSocketServerWithoutTls(): void
    {
        $server = $this->registerReverbServer([
            'options' => [
                'tls' => [],
            ],
        ]);

        $this->assertSame(SWOOLE_SOCK_TCP, $server['sock_type']);
        $this->assertSame([
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
        ], $server['settings']);
    }

    public function testRegistersWebSocketServerWithTls(): void
    {
        $server = $this->registerReverbServer([
            'options' => [
                'tls' => [
                    'local_cert' => '/path/to/certificate.crt',
                    'local_pk' => '/path/to/private.key',
                    'passphrase' => 'secret',
                    'verify_peer' => false,
                    'allow_self_signed' => true,
                    'cafile' => '/path/to/ca.pem',
                    'ciphers' => 'HIGH:!aNULL:!MD5',
                    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER,
                ],
            ],
        ]);

        $this->assertSame(SWOOLE_SOCK_TCP | SWOOLE_SSL, $server['sock_type']);
        $this->assertSame('/path/to/certificate.crt', $server['settings']['ssl_cert_file']);
        $this->assertSame('/path/to/private.key', $server['settings']['ssl_key_file']);
        $this->assertSame('secret', $server['settings']['ssl_passphrase']);
        $this->assertFalse($server['settings']['ssl_verify_peer']);
        $this->assertTrue($server['settings']['ssl_allow_self_signed']);
        $this->assertSame('/path/to/ca.pem', $server['settings']['ssl_client_cert_file']);
        $this->assertSame('HIGH:!aNULL:!MD5', $server['settings']['ssl_ciphers']);
        $this->assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_SERVER, $server['settings']['ssl_protocols']);
    }

    public function testRegistersWebSocketServerWithSwooleTlsSettings(): void
    {
        $server = $this->registerReverbServer([
            'options' => [
                'tls' => [
                    'ssl_cert_file' => '/path/to/certificate.crt',
                    'ssl_key_file' => '/path/to/private.key',
                    'ssl_ciphers' => 'TLS_AES_256_GCM_SHA384',
                ],
            ],
        ]);

        $this->assertSame(SWOOLE_SOCK_TCP | SWOOLE_SSL, $server['sock_type']);
        $this->assertSame('/path/to/certificate.crt', $server['settings']['ssl_cert_file']);
        $this->assertSame('/path/to/private.key', $server['settings']['ssl_key_file']);
        $this->assertSame('TLS_AES_256_GCM_SHA384', $server['settings']['ssl_ciphers']);
    }

    public function testDoctorChecksRedisForScalingOrBatchedWebhooks(): void
    {
        config([
            'reverb.servers.reverb.scaling.connection' => 'realtime',
            'reverb.servers.reverb.scaling.enabled' => false,
            'reverb.apps.apps.0.webhooks.batching.enabled' => true,
            'reverb.apps.apps.0.webhooks.url' => null,
        ]);
        $this->assertNotContains('realtime', ActiveDrivers::redisConnections());

        config(['reverb.apps.apps.0.webhooks.url' => 'https://example.org/webhooks']);
        $this->assertContains('realtime', ActiveDrivers::redisConnections());

        config(['reverb.apps.apps.0.webhooks.batching.enabled' => false, 'reverb.servers.reverb.scaling.enabled' => true]);
        $this->assertContains('realtime', ActiveDrivers::redisConnections());
    }

    public function testWebhookBatchBufferDefaultsToReverbRedisConnection(): void
    {
        $buffer = $this->app->make(WebhookBatchBuffer::class);

        $this->assertSame('reverb', $this->bufferRedisConnection($buffer)->getName());
    }

    public function testWebhookBatchBufferUsesConfiguredScalingRedisConnection(): void
    {
        $this->app->make('config')->set('reverb.servers.reverb.scaling.connection', 'queue');

        $this->app->forgetInstance(WebhookBatchBuffer::class);

        $buffer = $this->app->make(WebhookBatchBuffer::class);

        $this->assertSame('queue', $this->bufferRedisConnection($buffer)->getName());
    }

    public function testPreservesCustomPusherBindings(): void
    {
        $channelManager = Double::for(ChannelManager::class)->strict();
        $channelConnectionManager = Double::for(ChannelConnectionManager::class)->strict();
        $messageHandler = Double::for(PubSubIncomingMessageHandler::class)->strict();
        $this->app->instance(ChannelManager::class, $channelManager);
        $this->app->instance(ChannelConnectionManager::class, $channelConnectionManager);
        $this->app->instance(PubSubIncomingMessageHandler::class, $messageHandler);

        (new ReverbServiceProvider($this->app))->register();

        $this->assertSame($channelManager, $this->app->make(ChannelManager::class));
        $this->assertSame($channelConnectionManager, $this->app->make(ChannelConnectionManager::class));
        $this->assertSame($messageHandler, $this->app->make(PubSubIncomingMessageHandler::class));
    }

    public function testConcreteAndContractChannelManagersShareOneRepository(): void
    {
        $application = $this->app->make(ApplicationProvider::class)->all()->first();
        $manager = $this->app->make(ArrayChannelManager::class);
        $channel = $manager->for($application)->findOrCreate('public-shared');

        $this->assertSame($manager, $this->app->make(ChannelManager::class));
        $this->assertSame($channel, $this->app->make(ChannelManager::class)->for($application)->find('public-shared'));
    }

    public function testChannelManagerBindingAfterRegistrationReplacesTheDefaultAlias(): void
    {
        $channelManager = Double::for(ChannelManager::class)->strict();

        $this->app->instance(ChannelManager::class, $channelManager);

        $this->assertSame($channelManager, $this->app->make(ChannelManager::class));
    }

    public function testRegistersTheDefaultLoggerOnlyWhenUnbound(): void
    {
        $this->assertInstanceOf(NullLogger::class, $this->app->make(Logger::class));

        $logger = Double::for(Logger::class)->strict();
        $this->app->instance(Logger::class, $logger);

        (new ReverbServiceProvider($this->app))->register();

        $this->assertSame($logger, $this->app->make(Logger::class));
    }

    #[TestWith([false], 'task cancellation')]
    #[TestWith([true], 'reporting cancellation')]
    public function testMaintenanceContinuesAfterFailureUntilCancelled(bool $fromReporting): void
    {
        $failure = new RuntimeException('Pruning failed');
        $cancellation = new CanceledException;
        $bus = Double::for(Dispatcher::class)->strict();
        $bus->expects('dispatch')->with(Argument::type(PruneStaleConnections::class))->throws($failure);

        if (! $fromReporting) {
            $bus->expects('dispatch')->with(Argument::type(PingInactiveConnections::class))->throws($cancellation);
        }

        $this->app->instance(Dispatcher::class, $bus);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $report = $handler->expects('report')->with(Argument::same($failure));

        if ($fromReporting) {
            $report->throws($cancellation);
        }

        $this->app->instance(ExceptionHandler::class, $handler);

        $provider = $this->app->getProvider(ReverbServiceProvider::class);
        $caught = null;
        try {
            (new ReflectionMethod($provider, 'runPeriodicTasks'))->invoke($provider);
        } catch (CanceledException $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
    }

    public function testTableCapacityWarningsUseTheFrameworkLogger(): void
    {
        $table = new Table(4);
        $table->column('count', Table::TYPE_INT);
        $table->create();
        $this->trackSwooleTable($table);

        for ($index = 0; $index < 100 && $table->stats()['available_slice_num'] > 2; ++$index) {
            try {
                $table->set((string) $index, ['count' => 1]);
            } catch (Throwable) {
            }
        }

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'swoole_shared_state.rows'));

        $method = new ReflectionMethod(ReverbServiceProvider::class, 'checkSwooleTableUsage');
        $method->invoke(new ReverbServiceProvider($this->app), $table, 'Increase reverb.servers.reverb.swoole_shared_state.rows.');
    }

    /**
     * Return the batch buffer Redis connection.
     */
    protected function bufferRedisConnection(WebhookBatchBuffer $buffer): RedisProxy
    {
        $property = new ReflectionProperty($buffer, 'redis');

        return $property->getValue($buffer);
    }

    /**
     * Register the WebSocket server with the given configuration.
     */
    protected function registerReverbServer(array $serverConfig): array
    {
        $config = $this->app->make('config');

        $config->set('server.servers', []);
        $config->set('reverb.servers.reverb', array_replace_recursive(
            $config->get('reverb.servers.reverb', []),
            $serverConfig
        ));

        $provider = new ReverbServiceProvider($this->app);

        $method = new ReflectionMethod($provider, 'registerWebSocketServer');
        $method->invoke($provider);

        return $config->get('server.servers')[0];
    }
}
