<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc;

use Closure;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Engine\Http\V2\ClientInterface;
use Hypervel\Contracts\Engine\Http\V2\RequestInterface;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Http\V2\ClientFactory;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Grpc\Client\BaseClient;
use Hypervel\Grpc\Client\BidiStreamingCall;
use Hypervel\Grpc\Client\ClientStreamingCall;
use Hypervel\Grpc\Client\RetryPolicy;
use Hypervel\Grpc\Client\ServerStreamingCall;
use Hypervel\Grpc\Client\UnaryCall;
use Hypervel\Grpc\ClientGrpcOperation;
use Hypervel\Grpc\Compression;
use Hypervel\Grpc\Contracts\GrpcOperationObserver;
use Hypervel\Grpc\Exceptions\ConnectionException;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\GrpcOperation;
use Hypervel\Grpc\GrpcOperationResult;
use Hypervel\Grpc\GrpcOperationRunner;
use Hypervel\Grpc\Metadata;
use Hypervel\Grpc\Protocol\FrameDecoder;
use Hypervel\Grpc\Protocol\FrameEncoder;
use Hypervel\Grpc\Protocol\MessageSerializer;
use Hypervel\Grpc\Protocol\Timeout;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\Grpc\Fixtures\ClientCallClient;
use Hypervel\Tests\Grpc\Fixtures\ClientCallClientFactory;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Socket;
use Throwable;

use function array_keys;
use function array_map;
use function chr;
use function count;
use function Hypervel\Coroutine\parallel;
use function in_array;
use function iterator_to_array;
use function ord;
use function pack;
use function preg_quote;
use function str_repeat;
use function strlen;
use function substr;
use function unpack;
use function usleep;

class BaseClientTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    /** @var list<TestingBaseClient> */
    private array $clients = [];

    protected function tearDownInCoroutine(): void
    {
        $failure = null;

        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        $this->clients = [];

        if ($failure !== null) {
            throw $failure;
        }
    }

    public function testBuildsAnExactUnaryRequestFromGeneratedStyleArguments(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(
            new ClientCallClientFactory($engineClient),
            [
                'timeout' => 5.0,
                'compression' => Compression::Gzip,
                'metadata' => ['x-default' => ['first', 'second']],
            ],
            'https://Example.test:8443',
        );
        $requestMessage = (new StringValue)->setValue('request');

        $call = $client->unary(
            '/testing.Service/Unary',
            $requestMessage,
            [StringValue::class, 'decode'],
            ['x-call' => 'value'],
        );

        $this->assertInstanceOf(UnaryCall::class, $call);
        $this->assertSame('https://Example.test:8443', $client->target());
        $this->assertSame('example.test:8443', $call->peer());
        $this->assertCount(1, $engineClient->sentRequests);
        $request = $engineClient->sentRequests[0];
        $headers = $request->getHeaders();

        $this->assertSame('/testing.Service/Unary', $request->getPath());
        $this->assertSame('POST', $request->getMethod());
        $this->assertFalse($request->isPipeline());
        $this->assertTrue($request->usesPipelineRead());
        $this->assertSame('application/grpc+proto', $headers['content-type']);
        $this->assertSame('trailers', $headers['te']);
        $this->assertSame('identity,gzip', $headers['grpc-accept-encoding']);
        $this->assertSame('gzip', $headers['grpc-encoding']);
        $this->assertSame('example.test:8443', $headers['host']);
        $this->assertSame('first,second', $headers['x-default']);
        $this->assertSame('value', $headers['x-call']);
        $this->assertMatchesRegularExpression('/^[0-9]{1,8}[HMSmun]$/', $headers['grpc-timeout']);
        $this->assertMatchesRegularExpression(
            '#^grpc-php-hypervel/.+ \(PHP/' . preg_quote(PHP_VERSION, '#')
            . '; Swoole/' . preg_quote(SWOOLE_VERSION, '#') . '\)$#',
            $headers['user-agent'],
        );

        $decoder = new FrameDecoder(Compression::Gzip, 1024);
        $payloads = iterator_to_array($decoder->push($request->getBody()), false);
        $decoder->finish();

        $this->assertCount(1, $payloads);
        $decoded = MessageSerializer::deserialize([StringValue::class, 'decode'], $payloads[0]);
        $this->assertSame('request', $decoded->getValue());
    }

    public function testStartsEveryCallShapeWithIndependentRequestAndResponseFlags(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient));
        $argument = (new StringValue)->setValue('request');
        $deserialize = [StringValue::class, 'decode'];

        $unary = $client->unary('/testing.Service/Unary', $argument, $deserialize);
        $serverStream = $client->serverStream('/testing.Service/ServerStream', $argument, $deserialize);
        $clientStream = $client->clientStream('/testing.Service/ClientStream', $deserialize);
        $bidi = $client->bidi('/testing.Service/BidiStream', $deserialize);

        $this->assertInstanceOf(UnaryCall::class, $unary);
        $this->assertInstanceOf(ServerStreamingCall::class, $serverStream);
        $this->assertInstanceOf(ClientStreamingCall::class, $clientStream);
        $this->assertInstanceOf(BidiStreamingCall::class, $bidi);
        $this->assertSame(
            [false, false, true, true],
            array_map(
                static fn ($request): bool => $request->isPipeline(),
                $engineClient->sentRequests,
            ),
        );
        $this->assertSame(
            [true, true, true, true],
            array_map(
                static fn ($request): bool => $request->usesPipelineRead(),
                $engineClient->sentRequests,
            ),
        );
        $this->assertNotSame('', $engineClient->sentRequests[0]->getBody());
        $this->assertNotSame('', $engineClient->sentRequests[1]->getBody());
        $this->assertSame('', $engineClient->sentRequests[2]->getBody());
        $this->assertSame('', $engineClient->sentRequests[3]->getBody());
    }

    public function testMetadataPreparationRunsOnceForEveryCallShape(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(
            new ClientCallClientFactory($engineClient),
            ['metadata' => ['x-shared' => 'default']],
        );
        $client->prepareMetadataUsing = static function (
            array|Metadata $metadata,
            Metadata $prepared,
        ): Metadata {
            return $prepared->with('x-prepared', 'yes');
        };
        $argument = new StringValue;
        $deserialize = [StringValue::class, 'decode'];
        $metadata = ['x-shared' => 'call'];

        $client->unary('/testing.Service/Unary', $argument, $deserialize, $metadata);
        $client->serverStream('/testing.Service/ServerStream', $argument, $deserialize, $metadata);
        $client->clientStream('/testing.Service/ClientStream', $deserialize, $metadata);
        $client->bidi('/testing.Service/BidiStream', $deserialize, $metadata);

        $this->assertSame(4, $client->prepareMetadataCalls);

        foreach ($engineClient->sentRequests as $request) {
            $this->assertSame('default,call', $request->getHeaders()['x-shared']);
            $this->assertSame('yes', $request->getHeaders()['x-prepared']);
        }
    }

    public function testDefaultMetadataAccessorReturnsTheConfiguredImmutableInstance(): void
    {
        $metadata = Metadata::make(['x-default' => 'value']);
        $client = $this->client(
            new ClientCallClientFactory(new ClientCallClient),
            ['metadata' => $metadata],
        );

        $this->assertSame($metadata, $client->defaultMetadataForTest());
    }

    public function testMetadataPreparationCanInspectInputAndReturnReplacement(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(
            new ClientCallClientFactory($engineClient),
            ['metadata' => ['x-default' => 'default']],
        );
        $inspectedMetadata = null;
        $client->prepareMetadataUsing = static function (
            array|Metadata $metadata,
            Metadata $prepared,
        ) use (&$inspectedMetadata): Metadata {
            $inspectedMetadata = $metadata;

            return Metadata::make(['x-replacement' => 'replacement']);
        };

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
            ['x-call' => 'call'],
        );

        $headers = $engineClient->sentRequests[0]->getHeaders();

        $this->assertSame(['x-call' => 'call'], $inspectedMetadata);
        $this->assertSame('replacement', $headers['x-replacement']);
        $this->assertArrayNotHasKey('x-default', $headers);
        $this->assertArrayNotHasKey('x-call', $headers);
        $this->assertSame(1, $client->prepareMetadataCalls);
    }

    public function testLogicalObserversCoverEveryCallShapeAndInjectFinalMetadata(): void
    {
        $engineClient = new ClientCallClient;
        $this->bindFactory(new ClientCallClientFactory($engineClient));
        $started = [];
        $finished = [];
        Container::getInstance()->make(GrpcOperationRunner::class)->observe(
            new BaseClientGrpcOperationObserverStub(
                function (GrpcOperation $operation) use (&$started): int {
                    $this->assertInstanceOf(ClientGrpcOperation::class, $operation);
                    $started[] = $operation;
                    $operation->withMetadata($operation->metadata()->with('traceparent', 'injected'));

                    return count($started);
                },
                static function (
                    GrpcOperation $operation,
                    mixed $token,
                    GrpcOperationResult $result,
                ) use (&$finished): void {
                    $finished[] = [$operation, $token, $result];
                },
            ),
        );
        $client = $this->newClient();
        $argument = new StringValue;
        $deserialize = [StringValue::class, 'decode'];
        $calls = [
            $client->unary('/testing.Service/Unary', $argument, $deserialize),
            $client->clientStream('/testing.Service/ClientStream', $deserialize),
            $client->serverStream('/testing.Service/ServerStream', $argument, $deserialize),
            $client->bidi('/testing.Service/BidiStream', $deserialize),
        ];

        foreach ($calls as $call) {
            $call->cancel();
            $call->cancel();
        }

        $this->assertCount(4, $started);
        $this->assertCount(4, $finished);
        $this->assertSame(
            ['Unary', 'ClientStream', 'ServerStream', 'BidiStream'],
            array_map(
                static fn (ClientGrpcOperation $operation): string => $operation->serviceMethod()->method,
                $started,
            ),
        );

        foreach ($engineClient->sentRequests as $request) {
            $this->assertSame('injected', $request->getHeaders()['traceparent']);
        }

        foreach ($finished as [$operation, $token, $result]) {
            $this->assertContains($operation, $started);
            $this->assertIsInt($token);
            $this->assertSame(StatusCode::Cancelled, $result->status?->code());
            $this->assertNull($result->exception);
            $this->assertSame(1, $result->attemptCount);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationWhileReleasingAnIdleConnectionFinishesTheOperationWithIt(bool $cleanupThrows): void
    {
        $engineClient = new ClientCallClient;
        $this->bindFactory(new ClientCallClientFactory($engineClient));
        $finishedResult = null;
        Container::getInstance()->make(GrpcOperationRunner::class)->observe(
            new BaseClientGrpcOperationObserverStub(
                static fn (): null => null,
                static function (
                    GrpcOperation $operation,
                    mixed $token,
                    GrpcOperationResult $result,
                ) use (&$finishedResult): void {
                    $finishedResult = $result;
                },
            ),
        );
        $client = $this->newClient();
        $cancellation = new CanceledException;
        $failure = $cleanupThrows ? new RuntimeException('Release cleanup failed.', previous: $cancellation) : $cancellation;
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('releaseIfIdle')->throws($failure);
        $leaseState = new ConnectionLeaseState;
        $leaseState->leases['grpc'] = $lease;
        CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $leaseState);

        try {
            $client->unary('/testing.Service/Unary', new StringValue, [StringValue::class, 'decode']);
            $this->fail('Expected cancellation before the transport starts.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        } finally {
            CoroutineContext::forget(ConnectionLeaseState::CONTEXT_KEY);
        }

        $this->assertInstanceOf(GrpcOperationResult::class, $finishedResult);
        $this->assertNull($finishedResult->status);
        $this->assertSame($failure, $finishedResult->exception);
        $this->assertSame(1, $finishedResult->attemptCount);
        $this->assertSame([], $engineClient->sentRequests);
    }

    public function testPreTransportFailureFinishesTheLogicalOperationWithoutAnAttempt(): void
    {
        $engineClient = new ClientCallClient;
        $this->bindFactory(new ClientCallClientFactory($engineClient));
        $finishedResult = null;
        Container::getInstance()->make(GrpcOperationRunner::class)->observe(
            new BaseClientGrpcOperationObserverStub(
                function (GrpcOperation $operation): null {
                    $this->assertInstanceOf(ClientGrpcOperation::class, $operation);
                    $operation->withMetadata($operation->metadata()->with(
                        'x-large',
                        str_repeat('x', 1024),
                    ));

                    return null;
                },
                static function (
                    GrpcOperation $operation,
                    mixed $token,
                    GrpcOperationResult $result,
                ) use (&$finishedResult): void {
                    $finishedResult = $result;
                },
            ),
        );
        $client = $this->newClient(options: ['max_metadata_size' => 256]);

        try {
            $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
            $this->fail('Expected oversized observed metadata to fail before transport start.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::ResourceExhausted, $exception->status()->code());
        }

        $this->assertInstanceOf(GrpcOperationResult::class, $finishedResult);
        $this->assertSame(StatusCode::ResourceExhausted, $finishedResult->status?->code());
        $this->assertInstanceOf(RpcException::class, $finishedResult->exception);
        $this->assertSame(0, $finishedResult->attemptCount);
        $this->assertSame([], $engineClient->sentRequests);
    }

    public function testUnaryRetryReusesPreparedMetadataSnapshot(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient), [
            'retry' => new RetryPolicy(maxAttempts: 2),
        ]);
        $client->ambientMetadata = 'first';
        $call = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );
        $client->ambientMetadata = 'second';

        $results = parallel([
            'wait' => static fn (): Message => $call->wait(),
            'responses' => function () use ($engineClient): null {
                $engineClient->respond($this->trailersOnly(
                    1,
                    StatusCode::Unavailable,
                    ['grpc-retry-pushback-ms' => '0'],
                ));

                while (count($engineClient->sentRequests) < 2) {
                    usleep(100);
                }

                $this->respondSuccessfully($engineClient, 3, 'retried');

                return null;
            },
        ]);

        $this->assertSame('retried', $results['wait']->getValue());
        $this->assertSame(1, $client->prepareMetadataCalls);
        $this->assertSame(
            ['first', 'first'],
            array_map(
                static fn ($request): string => $request->getHeaders()['x-ambient'],
                $engineClient->sentRequests,
            ),
        );
    }

    public function testServerStreamingRetryReusesPreparedMetadataSnapshot(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient), [
            'retry' => new RetryPolicy(maxAttempts: 2),
        ]);
        $client->ambientMetadata = 'first';
        $call = $client->serverStream(
            '/testing.Service/ServerStream',
            new StringValue,
            [StringValue::class, 'decode'],
        );
        $client->ambientMetadata = 'second';

        $results = parallel([
            'read' => static fn (): ?Message => $call->read(),
            'responses' => function () use ($engineClient): null {
                $engineClient->respond($this->trailersOnly(
                    1,
                    StatusCode::Unavailable,
                    ['grpc-retry-pushback-ms' => '0'],
                ));

                while (count($engineClient->sentRequests) < 2) {
                    usleep(100);
                }

                $this->respondSuccessfully($engineClient, 3, 'retried');

                return null;
            },
        ]);

        $this->assertSame('retried', $results['read']?->getValue());
        $this->assertSame(1, $client->prepareMetadataCalls);
        $this->assertSame(
            ['first', 'first'],
            array_map(
                static fn ($request): string => $request->getHeaders()['x-ambient'],
                $engineClient->sentRequests,
            ),
        );
    }

    public function testTranslatesTlsOptionsBeforeTheLazyEngineConnection(): void
    {
        $engineClient = new ClientCallClient;
        $factory = new ClientCallClientFactory($engineClient);
        $client = $this->client($factory, [
            'connect_timeout' => 2.5,
            'tls' => [
                'verify_peer' => false,
                'ca_file' => __FILE__,
                'certificate' => __FILE__,
                'private_key' => __FILE__,
                'passphrase' => 'secret',
                'server_name' => 'peer.example.test.',
            ],
            'swoole' => [
                'write_timeout' => 9.0,
                'socket_buffer_size' => 4096,
            ],
        ], 'https://example.test:8443');

        $this->assertSame([], $factory->calls);

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertSame([[
            'host' => 'example.test',
            'port' => 8443,
            'ssl' => true,
            'settings' => [
                'connect_timeout' => 2.5,
                'write_timeout' => 9.0,
                'ssl_verify_peer' => false,
                'ssl_cafile' => __FILE__,
                'ssl_cert_file' => __FILE__,
                'ssl_key_file' => __FILE__,
                'ssl_passphrase' => 'secret',
                'ssl_host_name' => 'peer.example.test.',
                'socket_buffer_size' => 4096,
            ],
        ]], $factory->calls);
    }

    public function testAbsoluteDnsTargetPreservesAuthorityAndNormalizesOnlyDefaultSni(): void
    {
        $engineClient = new ClientCallClient;
        $factory = new ClientCallClientFactory($engineClient);
        $client = $this->client($factory, target: 'https://Example.Test.');

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertSame('example.test.', $factory->calls[0]['host']);
        $this->assertSame('example.test', $factory->calls[0]['settings']['ssl_host_name']);
        $this->assertSame('example.test.:443', $engineClient->sentRequests[0]->getHeaders()['host']);
    }

    #[DataProvider('invalidClientOptions')]
    public function testRejectsInvalidClientOptions(array $options, string $message): void
    {
        $this->bindFactory(new ClientCallClientFactory(new ClientCallClient));

        try {
            new TestingBaseClient('example.test:50051', $options);
            $this->fail('Expected invalid gRPC client options to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * Return invalid client options and their diagnostic fragments.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidClientOptions(): iterable
    {
        yield 'unknown' => [['unknown' => true], 'unknown'];
        yield 'connections' => [['connections' => 0], 'positive integer'];
        yield 'connect timeout' => [['connect_timeout' => INF], 'positive finite'];
        yield 'timeout' => [['timeout' => 0], 'positive finite'];
        yield 'receive size' => [['max_receive_message_size' => 0], 'positive integer'];
        yield 'send frame range' => [['max_send_message_size' => 0x100000000], 'unsigned 32-bit'];
        yield 'metadata size' => [['max_metadata_size' => '8192'], 'positive integer'];
        yield 'buffer messages' => [['max_buffered_messages' => 0], 'positive integer'];
        yield 'buffer bytes' => [[
            'max_receive_message_size' => 1024,
            'max_buffered_bytes' => 512,
        ], 'cannot be smaller'];
        yield 'compression' => [['compression' => 'deflate'], 'identity, gzip'];
        yield 'retry' => [['retry' => true], 'RetryPolicy'];
        yield 'metadata' => [['metadata' => null], 'array or Metadata'];
        yield 'tls shape' => [['tls' => null], 'must be an array'];
        yield 'tls unknown' => [['tls' => ['unknown' => true]], 'unknown'];
        yield 'tls enabled' => [['tls' => ['enabled' => 1]], 'boolean or null'];
        yield 'tls verify' => [['tls' => ['verify_peer' => null]], 'must be a boolean'];
        yield 'tls pair' => [['tls' => ['certificate' => __FILE__]], 'supplied together'];
        yield 'tls passphrase without key' => [[
            'tls' => ['passphrase' => 'secret'],
        ], 'passphrase requires a certificate and private key'];
        yield 'tls file' => [['tls' => ['ca_file' => '/missing/grpc-ca.pem']], 'not readable'];
        yield 'tls server name' => [['tls' => ['server_name' => '']], 'cannot be empty'];
        yield 'swoole shape' => [['swoole' => null], 'must be an array'];
        yield 'swoole key' => [['swoole' => [0 => true]], 'keys must be strings'];
        yield 'duplicate native connect timeout' => [[
            'swoole' => ['connect_timeout' => 1.0],
        ], 'connect_timeout setting is owned'];
        yield 'zero native write timeout' => [[
            'swoole' => ['write_timeout' => 0],
        ], 'write_timeout setting must be a positive finite'];
        yield 'infinite native write timeout' => [[
            'swoole' => ['write_timeout' => INF],
        ], 'write_timeout setting must be a positive finite'];
        yield 'invalid native timeout fallback' => [[
            'swoole' => ['timeout' => -1],
        ], 'timeout setting must be a positive finite'];
    }

    public function testOptionsAndMetadataAreHiddenFromExceptionTraces(): void
    {
        $this->bindFactory(new ClientCallClientFactory(new ClientCallClient));

        $this->assertTraceArgumentsHide(
            'secret-passphrase',
            fn () => new TestingBaseClient('example.test:50051', ['tls' => ['passphrase' => 'secret-passphrase']]),
        );
        $this->assertTraceArgumentsHide(
            'secret-token',
            fn () => new TestingBaseClient('example.test:50051', ['metadata' => ['authorization' => "secret-token\n"]]),
        );
    }

    #[DataProvider('reservedSwooleTlsSettingProvider')]
    public function testRejectsRawSwooleTlsSettingsForPlaintextAndTlsTargets(string $setting): void
    {
        foreach (['example.test:50051', 'https://example.test:50051'] as $target) {
            $this->bindFactory(new ClientCallClientFactory(new ClientCallClient));

            try {
                new TestingBaseClient($target, [
                    'swoole' => [$setting => 'override'],
                ]);
                $this->fail("Expected raw Swoole TLS setting [{$setting}] to be rejected.");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(
                    "The gRPC Swoole {$setting} setting is owned by the first-class tls option.",
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * Return Swoole settings reserved by first-class TLS options.
     *
     * @return iterable<string, array{string}>
     */
    public static function reservedSwooleTlsSettingProvider(): iterable
    {
        yield 'verify peer' => ['ssl_verify_peer'];
        yield 'CA file' => ['ssl_cafile'];
        yield 'certificate' => ['ssl_cert_file'];
        yield 'private key' => ['ssl_key_file'];
        yield 'passphrase' => ['ssl_passphrase'];
        yield 'server name' => ['ssl_host_name'];
    }

    public function testNativeTimeoutSuppliesTheBaselineWriteTimeout(): void
    {
        $factory = new ClientCallClientFactory(new ClientCallClient);
        $client = $this->client($factory, [
            'swoole' => ['timeout' => 7.5],
        ]);

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertSame(7.5, $factory->calls[0]['settings']['write_timeout']);
        $this->assertSame(7.5, $factory->calls[0]['settings']['timeout']);
    }

    public function testSpecificNativeWriteTimeoutTakesPrecedenceOverTheGeneralTimeout(): void
    {
        $factory = new ClientCallClientFactory(new ClientCallClient);
        $client = $this->client($factory, [
            'swoole' => [
                'timeout' => 7.5,
                'write_timeout' => 2.5,
            ],
        ]);

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertSame(2.5, $factory->calls[0]['settings']['write_timeout']);
        $this->assertSame(7.5, $factory->calls[0]['settings']['timeout']);
    }

    public function testDeadlineCapsLazyConnectionAndRefreshesTheTimeoutBeforeSend(): void
    {
        $engineClient = new ClientCallClient;
        $factory = new DelayedClientCallClientFactory(50_000, $engineClient);
        $client = $this->client($factory, [
            'connect_timeout' => 2.5,
            'swoole' => ['write_timeout' => 0.75],
        ]);

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
            options: ['timeout' => 0.2],
        );

        $settings = $factory->calls[0]['settings'];
        $sendTimeout = $engineClient->sendTimeouts[0];
        $headerTimeout = Timeout::decode(
            $engineClient->sentRequests[0]->getHeaders()['grpc-timeout'],
        );

        $this->assertGreaterThan(0, $settings['connect_timeout']);
        $this->assertLessThanOrEqual(0.2, $settings['connect_timeout']);
        $this->assertGreaterThan(0, $settings['write_timeout']);
        $this->assertLessThanOrEqual(0.2, $settings['write_timeout']);
        $this->assertNotNull($sendTimeout);
        $this->assertGreaterThan(0, $sendTimeout);
        $this->assertLessThan($settings['connect_timeout'], $sendTimeout);
        $this->assertGreaterThanOrEqual($sendTimeout, $headerTimeout);
        $this->assertLessThanOrEqual($sendTimeout + 0.001, $headerTimeout);
    }

    public function testDeadlineExpiringAfterAHealthyConnectKeepsTheConnectionReusable(): void
    {
        $engineClient = new ClientCallClient;
        $factory = new DelayedClientCallClientFactory(30_000, $engineClient);
        $client = $this->client($factory);
        $expired = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
            options: ['timeout' => 0.01],
        );

        $this->assertSame(StatusCode::DeadlineExceeded, $expired->status()->code());
        $this->assertSame([], $engineClient->sentRequests);
        $this->assertSame(0, $engineClient->closeCount);

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertCount(1, $factory->calls);
        $this->assertCount(1, $engineClient->sentRequests);
    }

    public function testRejectsExplicitTlsOnlyOptionsForAPlaintextTarget(): void
    {
        $this->bindFactory(new ClientCallClientFactory(new ClientCallClient));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('plaintext target: verify_peer');

        new TestingBaseClient('http://example.test:50051', [
            'tls' => ['verify_peer' => false],
        ]);
    }

    public function testExplicitNullCallOptionsDisableEveryNullableClientDefault(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient), [
            'timeout' => 5.0,
            'compression' => Compression::Gzip,
            'retry' => new RetryPolicy(maxAttempts: 2),
        ]);
        $call = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
            options: [
                'timeout' => null,
                'compression' => null,
                'retry' => null,
            ],
        );
        $headers = $engineClient->sentRequests[0]->getHeaders();

        $this->assertArrayNotHasKey('grpc-timeout', $headers);
        $this->assertArrayNotHasKey('grpc-encoding', $headers);

        $engineClient->respond($this->trailersOnly(1, StatusCode::Unavailable));

        $this->assertSame(StatusCode::Unavailable, $call->status()->code());
        $this->assertCount(1, $engineClient->sentRequests);
    }

    public function testConstructorRetryIsInheritedByUnaryCallsAndReportsPreviousAttempts(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient), [
            'retry' => new RetryPolicy(maxAttempts: 2),
        ]);
        $call = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $results = parallel([
            'wait' => static fn (): Message => $call->wait(),
            'responses' => function () use ($engineClient): null {
                $engineClient->respond($this->trailersOnly(
                    1,
                    StatusCode::Unavailable,
                    ['grpc-retry-pushback-ms' => '0'],
                ));

                while (count($engineClient->sentRequests) < 2) {
                    usleep(100);
                }

                $this->respondSuccessfully($engineClient, 3, 'retried');

                return null;
            },
        ]);

        $this->assertSame('retried', $results['wait']->getValue());
        $this->assertArrayNotHasKey(
            'grpc-previous-rpc-attempts',
            $engineClient->sentRequests[0]->getHeaders(),
        );
        $this->assertSame(
            '1',
            $engineClient->sentRequests[1]->getHeaders()['grpc-previous-rpc-attempts'],
        );
    }

    public function testStreamingRequestShapesIgnoreTheConstructorRetryAndRejectCallRetryKeys(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient), [
            'retry' => new RetryPolicy(maxAttempts: 2),
        ]);
        $clientStreaming = $client->clientStream(
            '/testing.Service/ClientStream',
            [StringValue::class, 'decode'],
        );
        $engineClient->respond($this->trailersOnly(1, StatusCode::Unavailable));

        $this->assertSame(StatusCode::Unavailable, $clientStreaming->status()->code());
        $this->assertCount(1, $engineClient->sentRequests);

        foreach (['client', 'bidi'] as $shape) {
            try {
                $shape === 'client'
                    ? $client->clientStream(
                        '/testing.Service/ClientStream',
                        [StringValue::class, 'decode'],
                        options: ['retry' => null],
                    )
                    : $client->bidi(
                        '/testing.Service/BidiStream',
                        [StringValue::class, 'decode'],
                        options: ['retry' => null],
                    );
                $this->fail("Expected {$shape} retry options to fail.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('do not support retries', $exception->getMessage());
            }
        }

        $this->assertCount(1, $engineClient->sentRequests);
    }

    public function testConnectionRoundRobinStateBelongsToEachClientInstance(): void
    {
        $engineClients = [
            new ClientCallClient,
            new ClientCallClient,
            new ClientCallClient,
            new ClientCallClient,
        ];
        $this->bindFactory(new ClientCallClientFactory(...$engineClients));
        $first = $this->newClient(options: ['connections' => 2]);
        $second = $this->newClient(options: ['connections' => 2]);
        $calls = [];

        for ($index = 0; $index < 3; ++$index) {
            $calls[] = $first->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
            $calls[] = $second->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
        }

        $this->assertCount(6, $calls);
        $this->assertSame(
            [2, 2, 1, 1],
            array_map(static fn (ClientCallClient $client): int => count($client->sentRequests), $engineClients),
        );
    }

    public function testRetiringConnectionIsReplacedWithoutAbandoningHealthyAcceptedCalls(): void
    {
        $retiringClient = new ClientCallClient;
        $replacementClient = new ClientCallClient;
        $client = $this->client(
            new ClientCallClientFactory($retiringClient, $replacementClient),
            [
                'max_receive_message_size' => 64,
                'max_buffered_bytes' => 1024,
            ],
        );
        $streaming = $client->serverStream(
            '/testing.Service/ServerStream',
            new StringValue,
            [StringValue::class, 'decode'],
        );
        $healthy = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );
        $encoder = new FrameEncoder(2048);
        $retiringClient->respond(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-encoding' => 'gzip',
            ],
            $encoder->encode(
                $this->serialized(str_repeat('x', 1_000)),
                Compression::Gzip,
            ),
            true,
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $streaming->status()->code());

        $replacement = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertCount(2, $retiringClient->sentRequests);
        $this->assertCount(1, $replacementClient->sentRequests);

        $this->respondSuccessfully($retiringClient, 3, 'healthy');
        $this->respondSuccessfully($replacementClient, 1, 'replacement');

        $this->assertSame('healthy', $healthy->wait()->getValue());
        $this->assertSame('replacement', $replacement->wait()->getValue());

        $client->close();

        $this->assertSame(1, $retiringClient->closeCount);
        $this->assertSame(1, $replacementClient->closeCount);
    }

    public function testLocalSendAndMetadataLimitFailuresAreSynchronous(): void
    {
        $sendFactory = new ClientCallClientFactory(new ClientCallClient);
        $sendClient = $this->client($sendFactory, ['max_send_message_size' => 1]);

        try {
            $sendClient->unary(
                '/testing.Service/Unary',
                (new StringValue)->setValue('large'),
                [StringValue::class, 'decode'],
            );
            $this->fail('Expected the outbound message limit to fail synchronously.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::ResourceExhausted, $exception->status()->code());
        }

        $this->assertSame([], $sendFactory->calls);

        $metadataFactory = new ClientCallClientFactory(new ClientCallClient);
        $metadataClient = $this->client($metadataFactory, ['max_metadata_size' => 1]);

        try {
            $metadataClient->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
            $this->fail('Expected the outbound metadata limit to fail synchronously.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::ResourceExhausted, $exception->status()->code());
        }

        $this->assertSame([], $metadataFactory->calls);
    }

    public function testCloseIsIdempotentTerminalAndRequiresNoDestructor(): void
    {
        $engineClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($engineClient));
        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $client->close();
        $client->close();

        $this->assertSame(1, $engineClient->closeCount);
        $this->assertFalse((new ReflectionClass(BaseClient::class))->hasMethod('__destruct'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('client is closed');

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );
    }

    public function testCloseDrainsEveryConnectionAndPreservesTheFirstCancellation(): void
    {
        $firstCancellation = new CanceledException;
        $secondCancellation = new CanceledException;
        $engineClients = [
            $this->clientThatFailsToClose(new LogicException('ordinary close failure')),
            $this->clientThatFailsToClose($firstCancellation),
            $this->clientThatFailsToClose($secondCancellation),
            new ClientCallClient,
        ];
        $client = $this->client(
            new ClientCallClientFactory(...$engineClients),
            ['connections' => count($engineClients)],
        );

        foreach ($engineClients as $_) {
            $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
        }

        try {
            $client->close();
            $this->fail('Expected cancellation to propagate after every connection was closed.');
        } catch (CanceledException $exception) {
            $this->assertSame($firstCancellation, $exception);
        }

        $this->assertSame(
            [1, 1, 1, 1],
            array_map(static fn (ClientCallClient $engineClient): int => $engineClient->closeCount, $engineClients),
        );
    }

    public function testReselectsFreshConnectionWhenDrainingSlotRejectsStart(): void
    {
        $drainingClient = new ClientCallClient;
        $freshClient = new ClientCallClient;
        $client = $this->client(new ClientCallClientFactory($drainingClient, $freshClient));

        $first = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $drainingClient->draining = true;

        $second = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertCount(1, $drainingClient->sentRequests);
        $this->assertCount(1, $freshClient->sentRequests);

        $this->respondSuccessfully($drainingClient, 1, 'drained');
        $this->respondSuccessfully($freshClient, 1, 'fresh');

        $this->assertSame('drained', $first->wait()->getValue());
        $this->assertSame('fresh', $second->wait()->getValue());
        $this->assertSame(1, $drainingClient->closeCount);

        $client->close();
        $this->assertSame(1, $freshClient->closeCount);
    }

    public function testLoopbackTransparentlyRetriesRefusedStreamAndDrainsGoawayAcrossConnections(): void
    {
        $clientDone = new Channel(1);
        $secondConnectionStreams = [];

        try {
            $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use (&$secondConnectionStreams, $clientDone): array {
                return parallel([
                    'server' => function () use ($server, &$secondConnectionStreams, $clientDone): void {
                        $first = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $first);

                        try {
                            $this->acceptHttp2Connection($first);
                            $this->waitForHttp2Streams($first, [1, 3, 5], endStream: true);

                            // Stream 3 receives :status: 200-only HEADERS then REFUSED_STREAM (must not retry).
                            // GOAWAY(NO_ERROR, last=1) refuses stream 5 without headers while stream 1 drains.
                            $first->sendAll(
                                $this->http2Frame(0x01, 0x04, 3, "\x88")
                                . $this->http2Frame(0x03, 0x00, 3, pack('N', SWOOLE_HTTP2_ERROR_REFUSED_STREAM))
                                . $this->http2Frame(0x07, 0x00, 0, pack('NN', 1, SWOOLE_HTTP2_ERROR_NO_ERROR))
                            );

                            $second = $server->accept(2.0);
                            $this->assertInstanceOf(Socket::class, $second);

                            try {
                                $this->acceptHttp2Connection($second);
                                $secondConnectionStreams = $this->waitForHttp2Streams($second, [1], endStream: true);
                                $this->sendGrpcUnaryResponse($second, 1, 'recovered');
                                $this->sendGrpcUnaryResponse($first, 1, 'healthy');
                                $clientDone->pop(2.0);
                            } finally {
                                $second->close();
                            }
                        } finally {
                            $first->close();
                        }
                    },
                    'client' => static function () use ($client, $clientDone): array {
                        try {
                            $healthy = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('one'), [StringValue::class, 'decode']);
                            $statusOnly = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('two'), [StringValue::class, 'decode']);
                            $refused = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('three'), [StringValue::class, 'decode']);

                            $statusOnlyCode = null;

                            try {
                                $statusOnly->wait();
                            } catch (RpcException $exception) {
                                $statusOnlyCode = $exception->status()->code();
                            }

                            return [
                                'recovered' => $refused->wait()->getValue(),
                                'healthy' => $healthy->wait()->getValue(),
                                'status_only' => $statusOnlyCode,
                            ];
                        } finally {
                            $clientDone->push(true);
                        }
                    },
                ]);
            });
        } finally {
            $clientDone->close();
        }

        $this->assertSame('healthy', $results['client']['healthy']);
        $this->assertSame('recovered', $results['client']['recovered']);
        $this->assertSame(StatusCode::Unavailable, $results['client']['status_only']);
        $this->assertSame([1], $secondConnectionStreams);
    }

    public function testLoopbackGoawayLastZeroRefusesMultipleStreamsAndTransparentlyRetriesBoth(): void
    {
        $clientDone = new Channel(1);

        try {
            $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use ($clientDone): array {
                return parallel([
                    'server' => function () use ($server, $clientDone): void {
                        $first = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $first);

                        try {
                            $this->acceptHttp2Connection($first);
                            $this->waitForHttp2Streams($first, [1, 3], endStream: true);
                            $first->sendAll($this->http2Frame(0x07, 0x00, 0, pack('NN', 0, SWOOLE_HTTP2_ERROR_NO_ERROR)));
                            // Wait for Swoole to close the socket after reading GOAWAY so close() does not send TCP RST.
                            $first->recv(1024, 1.0);
                        } finally {
                            $first->close();
                        }

                        $second = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $second);

                        try {
                            $this->acceptHttp2Connection($second);
                            $streamPayloads = [];
                            $this->waitForHttp2Streams($second, [1, 3], endStream: true, streamPayloads: $streamPayloads);

                            foreach ([1, 3] as $streamId) {
                                $decoder = new FrameDecoder(Compression::Identity, 1024 * 1024);
                                $messages = iterator_to_array($decoder->push($streamPayloads[$streamId] ?? ''), false);
                                $decoder->finish();
                                $this->assertCount(1, $messages);
                                $decoded = MessageSerializer::deserialize([StringValue::class, 'decode'], $messages[0]);
                                $this->assertInstanceOf(StringValue::class, $decoded);
                                $this->sendGrpcUnaryResponse($second, $streamId, 'retried-' . $decoded->getValue());
                            }

                            $clientDone->pop(2.0);
                        } finally {
                            $second->close();
                        }
                    },
                    'client' => static function () use ($client, $clientDone): array {
                        try {
                            $first = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('a'), [StringValue::class, 'decode']);
                            $second = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('b'), [StringValue::class, 'decode']);

                            return parallel([
                                'first' => static fn (): string => $first->wait()->getValue(),
                                'second' => static fn (): string => $second->wait()->getValue(),
                            ]);
                        } finally {
                            $clientDone->push(true);
                        }
                    },
                ]);
            });
        } finally {
            $clientDone->close();
        }

        $this->assertSame(['first' => 'retried-a', 'second' => 'retried-b'], $results['client']);
    }

    public function testLoopbackFlowControlledUploadPreservesQueuedPipelineChunksAndRefusedStream(): void
    {
        $largePayload = str_repeat('x', 90_000);
        $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use ($largePayload): array {
            return parallel([
                'server' => function () use ($server): void {
                    $socket = $server->accept(2.0);
                    $this->assertInstanceOf(Socket::class, $socket);

                    try {
                        // Restrict peer stream window to 16 KiB so the 90 KiB upload blocks in native send().
                        $this->acceptHttp2Connection($socket, [0x04 => 16_384]);
                        $this->waitForHttp2Streams($socket, [1, 3]);

                        $encoder = new FrameEncoder(1024);
                        $chunkA = $encoder->encode($this->serialized('chunk-a'));
                        $chunkB = $encoder->encode($this->serialized('chunk-b'));

                        // Queue two non-final pipeline DATA chunks on stream 1 ahead of stream 3's REFUSED_STREAM.
                        $socket->sendAll(
                            $this->http2Frame(0x01, 0x04, 1, $this->hpackHeaders([':status' => '200', 'content-type' => 'application/grpc+proto']))
                            . $this->http2Frame(0x00, 0x00, 1, $chunkA)
                            . $this->http2Frame(0x00, 0x00, 1, $chunkB)
                            . $this->http2Frame(0x03, 0x00, 3, pack('N', SWOOLE_HTTP2_ERROR_REFUSED_STREAM))
                            . $this->http2Frame(0x04, 0x00, 0, pack('nN', 0x04, 262_144))
                            . $this->http2Frame(0x08, 0x00, 0, pack('N', 262_144))
                        );

                        $this->waitForHttp2Streams($socket, [5], endStream: true);
                        $this->sendGrpcUnaryResponse($socket, 5, 'uploaded');
                        $socket->sendAll($this->http2Frame(0x01, 0x05, 1, $this->hpackHeaders(['grpc-status' => '0'])));
                    } finally {
                        $socket->close();
                    }
                },
                'client' => static function () use ($client, $largePayload): array {
                    $sibling = $client->serverStream('/testing.Service/ServerStream', (new StringValue)->setValue('watch'), [StringValue::class, 'decode']);
                    $upload = $client->unary('/testing.Service/Unary', (new StringValue)->setValue($largePayload), [StringValue::class, 'decode']);

                    return parallel([
                        'upload' => static fn (): string => $upload->wait()->getValue(),
                        'chunks' => static function () use ($sibling): array {
                            $values = [];

                            foreach ($sibling->responses() as $message) {
                                $values[] = $message->getValue();
                            }

                            return $values;
                        },
                    ]);
                },
            ]);
        });

        $this->assertSame(['chunk-a', 'chunk-b'], $results['client']['chunks']);
        $this->assertSame('uploaded', $results['client']['upload']);
    }

    public function testLoopbackMaxConcurrentStreamsLimitIsolatesActiveSibling(): void
    {
        $settingsApplied = new Channel(1);
        $overflowChecked = new Channel(1);

        try {
            $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use ($settingsApplied, $overflowChecked): array {
                return parallel([
                    'server' => function () use ($server, $settingsApplied, $overflowChecked): void {
                        $socket = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $socket);

                        try {
                            $this->acceptHttp2Connection($socket, [0x03 => 1]);
                            $this->waitForHttp2Streams($socket, [1], endStream: true, requireSettingsAck: true);
                            $settingsApplied->push(true);
                            $this->assertTrue($overflowChecked->pop(2.0));
                            $this->sendGrpcUnaryResponse($socket, 1, 'allowed');
                        } finally {
                            $socket->close();
                        }
                    },
                    'client' => function () use ($client, $settingsApplied, $overflowChecked): array {
                        $first = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('one'), [StringValue::class, 'decode']);
                        $this->assertTrue($settingsApplied->pop(2.0));
                        $overflow = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('two'), [StringValue::class, 'decode']);

                        $overflowCode = null;

                        try {
                            $overflow->wait();
                        } catch (ConnectionException $exception) {
                            $overflowCode = $exception->transportCode();
                        }

                        $overflowChecked->push(true);

                        return [
                            'first' => $first->wait()->getValue(),
                            'overflow_code' => $overflowCode,
                        ];
                    },
                ]);
            });
        } finally {
            $settingsApplied->close();
            $overflowChecked->close();
        }

        $this->assertSame('allowed', $results['client']['first']);
        $this->assertSame(SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS, $results['client']['overflow_code']);
    }

    public function testLoopbackFlowControlledClientStreamWriteSurfacesEarlyStatusAndPreservesSibling(): void
    {
        $largeChunk = str_repeat('z', 90_000);
        $clientDone = new Channel(1);

        try {
            $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use ($largeChunk, $clientDone): array {
                return parallel([
                    'server' => function () use ($server, $clientDone): void {
                        $socket = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $socket);

                        try {
                            $this->acceptHttp2Connection($socket, [0x04 => 16_384]);
                            $this->waitForHttp2Streams($socket, [1, 3]);
                            // Wait for the client's first flow-controlled DATA frame on stream 3 before responding.
                            $this->waitForHttp2FrameType($socket, 3, 0x00);

                            // Terminate client-streaming stream 3 with trailers-only PermissionDenied while write() is blocked.
                            $socket->sendAll(
                                $this->http2Frame(0x01, 0x05, 3, $this->hpackHeaders([
                                    ':status' => '200',
                                    'content-type' => 'application/grpc+proto',
                                    'grpc-status' => (string) StatusCode::PermissionDenied->value,
                                    'grpc-message' => 'denied',
                                    'x-reason' => 'quota',
                                ]))
                                . $this->http2Frame(0x03, 0x00, 3, pack('N', SWOOLE_HTTP2_ERROR_NO_ERROR))
                            );

                            $this->sendGrpcUnaryResponse($socket, 1, 'sibling-ok');
                            $clientDone->pop(2.0);
                        } finally {
                            $socket->close();
                        }
                    },
                    'client' => static function () use ($client, $largeChunk, $clientDone): array {
                        try {
                            $sibling = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('stay'), [StringValue::class, 'decode']);
                            $upload = $client->clientStream('/testing.Service/ClientStream', [StringValue::class, 'decode']);

                            $writeStatus = null;
                            $writeReason = null;

                            try {
                                $upload->write((new StringValue)->setValue($largeChunk));
                            } catch (RpcException $exception) {
                                $writeStatus = $exception->status()->code();
                                $writeReason = $exception->trailers()->first('x-reason');
                            }

                            return [
                                'sibling' => $sibling->wait()->getValue(),
                                'write_status' => $writeStatus,
                                'write_reason' => $writeReason,
                            ];
                        } finally {
                            $clientDone->push(true);
                        }
                    },
                ]);
            });
        } finally {
            $clientDone->close();
        }

        $this->assertSame('sibling-ok', $results['client']['sibling']);
        $this->assertSame(StatusCode::PermissionDenied, $results['client']['write_status']);
        $this->assertSame('quota', $results['client']['write_reason']);
    }

    public function testLoopbackEarlyClientStreamCompletionRetiresSlotAndAdmitsSubsequentCalls(): void
    {
        $clientDone = new Channel(1);

        try {
            $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use ($clientDone): array {
                return parallel([
                    'server' => function () use ($server, $clientDone): void {
                        $first = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $first);

                        try {
                            $this->acceptHttp2Connection($first, [0x03 => 1]);
                            $this->waitForHttp2Streams($first, [1], requireSettingsAck: true);

                            // Complete stream 1 while its request half is still open, then reset it.
                            $first->sendAll(
                                $this->http2Frame(0x01, 0x05, 1, $this->hpackHeaders([
                                    ':status' => '200',
                                    'content-type' => 'application/grpc+proto',
                                    'grpc-status' => (string) StatusCode::PermissionDenied->value,
                                    'grpc-message' => 'denied',
                                ]))
                                . $this->http2Frame(0x03, 0x00, 1, pack('N', SWOOLE_HTTP2_ERROR_NO_ERROR))
                            );

                            $second = $server->accept(2.0);
                            $this->assertInstanceOf(Socket::class, $second);

                            try {
                                $this->acceptHttp2Connection($second, [0x03 => 1]);

                                foreach ([1 => 'first', 3 => 'second', 5 => 'third'] as $streamId => $reply) {
                                    $this->waitForHttp2Streams($second, [$streamId], endStream: true);
                                    $this->sendGrpcUnaryResponse($second, $streamId, $reply);
                                }

                                $clientDone->pop(2.0);
                            } finally {
                                $second->close();
                            }
                        } finally {
                            $first->close();
                        }
                    },
                    'client' => static function () use ($client, $clientDone): array {
                        try {
                            $early = $client->clientStream('/testing.Service/ClientStream', [StringValue::class, 'decode']);
                            $earlyCode = $early->status()->code();

                            $replies = [];
                            foreach (['one', 'two', 'three'] as $request) {
                                $replies[] = $client->unary(
                                    '/testing.Service/Unary',
                                    (new StringValue)->setValue($request),
                                    [StringValue::class, 'decode'],
                                )->wait()->getValue();
                            }

                            return [
                                'early_code' => $earlyCode,
                                'replies' => $replies,
                            ];
                        } finally {
                            $clientDone->push(true);
                        }
                    },
                ]);
            });
        } finally {
            $clientDone->close();
        }

        $this->assertSame(StatusCode::PermissionDenied, $results['client']['early_code']);
        $this->assertSame(['first', 'second', 'third'], $results['client']['replies']);
    }

    #[TestWith([false], 'transparent retry')]
    #[TestWith([true], 'policy retry')]
    public function testLoopbackCanceledWaiterDuringRetriedUploadDoesNotReplayUncertainSend(bool $usePolicy): void
    {
        $observedResults = [];
        $largePayload = str_repeat('r', 90_000);
        $retryUploadBlocked = new Channel(1);
        $clientDone = new Channel(1);

        try {
            $results = $this->withLoopbackClient(
                function (Socket $server, TestingBaseClient $client) use (
                    $largePayload,
                    $usePolicy,
                    $retryUploadBlocked,
                    $clientDone,
                    &$observedResults,
                ): array {
                    Container::getInstance()->make(GrpcOperationRunner::class)->observe(
                        new BaseClientGrpcOperationObserverStub(
                            static fn (): null => null,
                            static function (GrpcOperation $operation, mixed $token, GrpcOperationResult $result) use (&$observedResults): void {
                                $observedResults[] = $result;
                            },
                        ),
                    );

                    return parallel([
                        'server' => function () use ($server, $usePolicy, $retryUploadBlocked, $clientDone): array {
                            $first = $server->accept(2.0);
                            $this->assertInstanceOf(Socket::class, $first);

                            try {
                                $this->acceptHttp2Connection($first);
                                $this->waitForHttp2FrameType($first, 1, 0x00);

                                $rejection = $usePolicy
                                    ? $this->http2Frame(0x01, 0x05, 1, $this->hpackHeaders([
                                        ':status' => '200',
                                        'content-type' => 'application/grpc+proto',
                                        'grpc-status' => (string) StatusCode::Unavailable->value,
                                        'grpc-retry-pushback-ms' => '0',
                                    ])) . $this->http2Frame(0x03, 0x00, 1, pack('N', SWOOLE_HTTP2_ERROR_NO_ERROR))
                                    : $this->http2Frame(0x03, 0x00, 1, pack('N', SWOOLE_HTTP2_ERROR_REFUSED_STREAM));

                                $first->sendAll(
                                    $this->http2Frame(0x04, 0x00, 0, pack('nN', 0x04, 16_384))
                                    . $rejection
                                    . $this->http2Frame(0x08, 0x00, 0, pack('N', 262_144))
                                );

                                $retryBytes = 0;
                                while ($retryBytes < 16_384) {
                                    $frame = $this->readHttp2Frame($first);

                                    if ($frame['stream_id'] === 3 && $frame['type'] === 0x00) {
                                        $retryBytes += strlen($frame['payload']);
                                    }
                                }

                                $retryUploadBlocked->push(true);
                                $this->assertTrue($clientDone->pop(2.0));
                                $extraConnection = $server->accept(0.05);

                                if ($extraConnection instanceof Socket) {
                                    $extraConnection->close();
                                }

                                return [
                                    'retry_bytes' => $retryBytes,
                                    'extra_connection' => $extraConnection !== false,
                                ];
                            } finally {
                                $first->close();
                            }
                        },
                        'client' => function () use ($client, $largePayload, $usePolicy, $retryUploadBlocked, $clientDone): array {
                            try {
                                $options = $usePolicy
                                    ? ['retry' => new RetryPolicy(maxAttempts: 3)]
                                    : [];
                                $call = $client->unary(
                                    '/testing.Service/Unary',
                                    (new StringValue)->setValue($largePayload),
                                    [StringValue::class, 'decode'],
                                    options: $options,
                                );

                                $ownerException = null;
                                $waiter = null;
                                $waiterCanceled = false;

                                try {
                                    $waiter = EngineCoroutine::create(static function () use ($call, &$ownerException): void {
                                        try {
                                            $call->wait();
                                        } catch (Throwable $throwable) {
                                            $ownerException = $throwable;
                                        }
                                    });
                                    $this->assertTrue($retryUploadBlocked->pop(2.0));
                                    $this->assertTrue(EngineCoroutine::cancelById($waiter->getId(), throwException: true));
                                    $waiterCanceled = true;
                                } finally {
                                    if ($waiter !== null) {
                                        if (! $waiterCanceled && EngineCoroutine::exists($waiter->getId())) {
                                            EngineCoroutine::cancelById($waiter->getId(), throwException: true);
                                        }

                                        $this->assertTrue(FrameworkCoroutine::joinUninterruptibly([$waiter->getId()], 2.0));
                                    }
                                }

                                $secondWaitException = null;

                                try {
                                    $call->wait();
                                } catch (Throwable $throwable) {
                                    $secondWaitException = $throwable;
                                }

                                return [
                                    'owner_exception' => $ownerException,
                                    'second_wait_exception' => $secondWaitException,
                                ];
                            } finally {
                                $clientDone->push(true);
                            }
                        },
                    ]);
                },
            );
        } finally {
            $retryUploadBlocked->close();
            $clientDone->close();
        }

        $this->assertSame(16_384, $results['server']['retry_bytes']);
        $this->assertFalse($results['server']['extra_connection']);
        $this->assertInstanceOf(CanceledException::class, $results['client']['owner_exception']);
        $this->assertInstanceOf(ConnectionException::class, $results['client']['second_wait_exception']);
        $this->assertInstanceOf(
            ForeignCancellationException::class,
            $results['client']['second_wait_exception']->getPrevious(),
        );
        $this->assertCount(1, $observedResults);
        $this->assertSame(2, $observedResults[0]->attemptCount);
        $this->assertSame($results['client']['second_wait_exception'], $observedResults[0]->exception);
    }

    #[TestWith(['connect', false, false], 'stalled connect')]
    #[TestWith(['send', false, false], 'stalled send')]
    #[TestWith(['send', true, false], 'stalled send with throwing observer')]
    #[TestWith(['send', false, true], 'stalled send with owner canceled')]
    public function testLogicalCancelDuringStalledRetryWakesUnaryWaitersAndPreventsReplay(
        string $stallPhase,
        bool $observerThrowsCancellation,
        bool $cancelOwner,
    ): void {
        $firstClient = new ClientCallClient;
        $gateStarted = new Channel(1);
        $releaseGate = new Channel(1);
        $gateReleased = false;
        $waitForGate = static function () use ($gateStarted, $releaseGate, &$gateReleased): void {
            $gateStarted->push(EngineCoroutine::id());
            $gateReleased = $releaseGate->pop(2.0) === true;
        };

        if ($stallPhase === 'send') {
            $secondClient = new class($waitForGate) extends ClientCallClient {
                /** @param Closure(): void $waitForGate */
                public function __construct(private readonly Closure $waitForGate)
                {
                    parent::__construct();
                }

                public function send(RequestInterface $request, ?float $timeout = null): int
                {
                    ($this->waitForGate)();

                    return parent::send($request, $timeout);
                }
            };
            $factory = new ClientCallClientFactory($firstClient, $secondClient);
        } else {
            $secondClient = new ClientCallClient;
            $factory = new class($firstClient, $secondClient, $waitForGate) extends ClientCallClientFactory {
                /** @param Closure(): void $waitForGate */
                public function __construct(
                    ClientCallClient $first,
                    ClientCallClient $second,
                    private readonly Closure $waitForGate,
                ) {
                    parent::__construct($first, $second);
                }

                public function make(
                    string $host,
                    int $port = 80,
                    bool $ssl = false,
                    array $settings = [],
                ): ClientInterface {
                    if (count($this->calls) === 1) {
                        ($this->waitForGate)();
                    }

                    return parent::make($host, $port, $ssl, $settings);
                }
            };
        }

        $this->bindFactory($factory);
        $observedResults = [];
        $observerCancellation = $observerThrowsCancellation
            ? new CanceledException('Observer canceled.')
            : null;
        Container::getInstance()->make(GrpcOperationRunner::class)->observe(
            new BaseClientGrpcOperationObserverStub(
                static fn (): null => null,
                static function (GrpcOperation $operation, mixed $token, GrpcOperationResult $result) use (
                    $observerCancellation,
                    &$observedResults,
                ): void {
                    $observedResults[] = $result;

                    if ($observerCancellation !== null) {
                        throw $observerCancellation;
                    }
                },
            ),
        );
        $client = $this->newClient('example.test:50051', ['connections' => 2]);
        $call = $client->unary(
            '/testing.Service/Unary',
            (new StringValue)->setValue('cancel-me'),
            [StringValue::class, 'decode'],
        );
        $firstClient->respond(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: false));
        $queuedDone = new Channel(1);
        $waitForException = function () use ($call): RpcException|CanceledException {
            try {
                $call->wait();
            } catch (RpcException|CanceledException $exception) {
                return $exception;
            }

            $this->fail('Expected the unary call to fail.');
        };

        try {
            $results = parallel([
                'owner' => $waitForException,
                'queued' => static function () use ($waitForException, $queuedDone): void {
                    try {
                        $queuedDone->push($waitForException());
                    } catch (Throwable $throwable) {
                        $queuedDone->close();

                        throw $throwable;
                    }
                },
                'cancel' => function () use (
                    $call,
                    $gateStarted,
                    $releaseGate,
                    $queuedDone,
                    $observerCancellation,
                    $cancelOwner,
                    $waitForException,
                ): RpcException {
                    try {
                        $ownerId = $gateStarted->pop(2.0);
                        $this->assertIsInt($ownerId);
                        $cancelException = null;

                        try {
                            $call->cancel();
                        } catch (CanceledException $exception) {
                            $cancelException = $exception;
                        }

                        $this->assertSame($observerCancellation, $cancelException);

                        $queuedException = $queuedDone->pop(1.0);
                        $this->assertInstanceOf(RpcException::class, $queuedException);
                        $this->assertSame(StatusCode::Cancelled, $queuedException->status()->code());
                        $this->assertSame($queuedException, $waitForException());

                        if ($cancelOwner) {
                            $this->assertTrue(EngineCoroutine::cancelById($ownerId, throwException: true));
                        } else {
                            $releaseGate->push(true);
                        }

                        return $queuedException;
                    } finally {
                        $releaseGate->close();
                    }
                },
            ]);
        } finally {
            $gateStarted->close();
            $releaseGate->close();
            $queuedDone->close();
        }

        if ($cancelOwner) {
            $this->assertInstanceOf(CanceledException::class, $results['owner']);
        } else {
            $this->assertTrue($gateReleased);
            $this->assertSame($results['cancel'], $results['owner']);
        }

        $this->assertSame(StatusCode::Cancelled, $call->status()->code());
        $this->assertCount(1, $firstClient->sentRequests);
        $this->assertCount($stallPhase === 'connect' || $cancelOwner ? 0 : 1, $secondClient->sentRequests);

        if ($stallPhase === 'send') {
            $this->assertSame(1, $secondClient->closeCount);
        }

        $this->assertCount(1, $observedResults);
        $this->assertSame(StatusCode::Cancelled, $observedResults[0]->status?->code());
        $this->assertSame(1, $observedResults[0]->attemptCount);
    }

    public function testLoopbackNumericWireHeaderInTrailersOnlyResponsePreservesStatusAndHealthySibling(): void
    {
        $clientDone = new Channel(1);

        try {
            $results = $this->withLoopbackClient(function (Socket $server, TestingBaseClient $client) use ($clientDone): array {
                return parallel([
                    'server' => function () use ($server, $clientDone): void {
                        $socket = $server->accept(2.0);
                        $this->assertInstanceOf(Socket::class, $socket);

                        try {
                            $this->acceptHttp2Connection($socket);
                            $this->waitForHttp2Streams($socket, [1, 3], endStream: true);

                            $socket->sendAll(
                                $this->http2Frame(0x01, 0x05, 1, $this->hpackHeaders([
                                    ':status' => '200',
                                    'content-type' => 'application/grpc+proto',
                                    'grpc-status' => (string) StatusCode::PermissionDenied->value,
                                    123 => 'foo',
                                    'x-keep' => 'yes',
                                ]))
                                . $this->http2Frame(0x01, 0x05, 3, $this->hpackHeaders([
                                    ':status' => '200',
                                    'content-type' => 'application/grpc+proto',
                                    'grpc-status' => (string) StatusCode::PermissionDenied->value,
                                    'x-sibling' => 'ok',
                                ]))
                            );

                            $clientDone->pop(2.0);
                        } finally {
                            $socket->close();
                        }
                    },
                    'client' => static function () use ($client, $clientDone): array {
                        try {
                            $first = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('one'), [StringValue::class, 'decode']);
                            $second = $client->unary('/testing.Service/Unary', (new StringValue)->setValue('two'), [StringValue::class, 'decode']);

                            return [
                                'first_code' => $first->status()->code(),
                                'first_trailers' => $first->trailers()->all(),
                                'second_code' => $second->status()->code(),
                                'second_trailers' => $second->trailers()->all(),
                            ];
                        } finally {
                            $clientDone->push(true);
                        }
                    },
                ]);
            });
        } finally {
            $clientDone->close();
        }

        $this->assertSame(StatusCode::PermissionDenied, $results['client']['first_code']);
        $this->assertSame(['x-keep' => ['yes']], $results['client']['first_trailers']);
        $this->assertSame(StatusCode::PermissionDenied, $results['client']['second_code']);
        $this->assertSame(['x-sibling' => ['ok']], $results['client']['second_trailers']);
    }

    public function testNextConnectionDoesNotBlockNewRpcBehindRetiringBlockedWrite(): void
    {
        $firstClient = new ClientCallClient;
        $secondClient = new ClientCallClient;
        $this->bindFactory(new ClientCallClientFactory($firstClient, $secondClient));
        $client = $this->newClient('example.test:50051', ['connections' => 1]);

        $upload = $client->clientStream('/testing.Service/ClientStream', [StringValue::class, 'decode']);
        $writeEntered = new Channel(1);
        $releaseWrite = new Channel(1);
        $writeReleased = false;
        $firstClient->writeUsing(static function () use ($writeEntered, $releaseWrite, &$writeReleased): void {
            $writeEntered->push(true);
            $writeReleased = $releaseWrite->pop(2.0) === true;
        });

        try {
            $results = parallel([
                'blocked_writer' => static function () use ($upload): void {
                    $upload->write((new StringValue)->setValue('blocked'));
                },
                'new_rpc' => function () use (
                    $client,
                    $upload,
                    $firstClient,
                    $secondClient,
                    $writeEntered,
                    $releaseWrite,
                    &$writeReleased,
                ): array {
                    try {
                        $this->assertTrue($writeEntered->pop(1.0));
                        $upload->cancel();

                        $fresh = $client->unary(
                            '/testing.Service/Unary',
                            (new StringValue)->setValue('fast'),
                            [StringValue::class, 'decode'],
                            options: ['timeout' => 0.25],
                        );
                        $this->respondSuccessfully($secondClient, 1, 'fresh-ok');
                        $reply = $fresh->wait()->getValue();
                        $stateBeforeRelease = [
                            'reply' => $reply,
                            'released_before_reply' => $writeReleased,
                            'close_count_while_writing' => $firstClient->closeCount,
                        ];
                        $releaseWrite->push(true);

                        return $stateBeforeRelease;
                    } finally {
                        $releaseWrite->close();
                    }
                },
            ]);
        } finally {
            $writeEntered->close();
            $releaseWrite->close();
        }

        $this->assertTrue($writeReleased);
        $this->assertSame('fresh-ok', $results['new_rpc']['reply']);
        $this->assertFalse($results['new_rpc']['released_before_reply']);
        $this->assertSame(0, $results['new_rpc']['close_count_while_writing']);
        $this->assertSame(1, $firstClient->closeCount);
        $this->assertFalse($firstClient->isConnected());
        $this->assertCount(1, $secondClient->sentRequests);

        $client->close();

        $this->assertSame(1, $firstClient->closeCount);
    }

    #[TestWith([false], 'yielding observer')]
    #[TestWith([true], 'throwing observer')]
    public function testLogicalCancelWakesQueuedRetryWaiterHoldingUnaryCompletionSemaphore(bool $observerThrows): void
    {
        $engineClient = new ClientCallClient;
        $this->bindFactory(new ClientCallClientFactory($engineClient));

        $siblingWriteEntered = new Channel(1);
        $releaseSiblingWrite = new Channel(1);
        $observedResults = [];
        $observerFailure = new RuntimeException('Observer failed.');

        if ($observerThrows) {
            $handler = Double::for(ExceptionHandler::class)->strict();
            $handler->expects('report')->with($observerFailure);
            Container::getInstance()->instance(ExceptionHandler::class, $handler);
        }

        Container::getInstance()->make(GrpcOperationRunner::class)->observe(
            new BaseClientGrpcOperationObserverStub(
                static fn (): null => null,
                static function (GrpcOperation $operation, mixed $token, GrpcOperationResult $result) use (
                    $observerThrows,
                    $observerFailure,
                    $releaseSiblingWrite,
                    &$observedResults,
                ): void {
                    if ($operation->serviceMethod()?->path() !== '/testing.Service/Unary') {
                        return;
                    }

                    $observedResults[] = $result;

                    if ($observerThrows) {
                        throw $observerFailure;
                    }

                    // Release the sibling while the observer yields to prove no canceled retry sends.
                    $releaseSiblingWrite->push(true);
                    usleep(10_000);
                },
            ),
        );

        $client = $this->newClient('example.test:50051', ['connections' => 1]);
        $sibling = $client->clientStream('/testing.Service/ClientStream', [StringValue::class, 'decode']);
        $call = $client->unary(
            '/testing.Service/Unary',
            (new StringValue)->setValue('retry-me'),
            [StringValue::class, 'decode'],
        );

        $siblingReleased = false;
        $engineClient->writeUsing(static function () use ($siblingWriteEntered, $releaseSiblingWrite, &$siblingReleased): void {
            $siblingWriteEntered->push(true);
            $siblingReleased = $releaseSiblingWrite->pop(2.0) === true;
        });

        try {
            $results = parallel([
                'sibling' => static function () use ($sibling): void {
                    $sibling->write((new StringValue)->setValue('chunk'));
                },
                'retry_cancel' => function () use (
                    $engineClient,
                    $call,
                    $siblingWriteEntered,
                    $releaseSiblingWrite,
                    $observerThrows,
                    &$siblingReleased,
                ): array {
                    $firstException = null;
                    $firstIsCanceled = null;
                    $secondException = null;
                    $releasedDuringCancel = null;
                    $waiterIds = [];
                    $joined = false;

                    try {
                        $this->assertTrue($siblingWriteEntered->pop(1.0));
                        $engineClient->respond(new Response(3, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: false));

                        $firstWaiter = EngineCoroutine::create(static function () use (
                            $call,
                            &$firstException,
                            &$firstIsCanceled,
                        ): void {
                            try {
                                $call->wait();
                            } catch (Throwable $throwable) {
                                $firstException = $throwable;
                            } finally {
                                $firstIsCanceled = EngineCoroutine::isCanceled();
                            }
                        });
                        $waiterIds[] = $firstWaiter->getId();

                        $secondWaiter = EngineCoroutine::create(static function () use (
                            $call,
                            &$secondException,
                        ): void {
                            try {
                                $call->wait();
                            } catch (Throwable $throwable) {
                                $secondException = $throwable;
                            }
                        });
                        $waiterIds[] = $secondWaiter->getId();

                        $call->cancel();

                        if ($observerThrows) {
                            $joined = FrameworkCoroutine::joinUninterruptibly($waiterIds, 1.0);
                            $this->assertTrue($joined);
                            $releasedDuringCancel = $siblingReleased;
                            $releaseSiblingWrite->push(true);
                        }
                    } finally {
                        $releaseSiblingWrite->close();

                        if ($waiterIds !== [] && ! $joined) {
                            $this->assertTrue(FrameworkCoroutine::joinUninterruptibly($waiterIds, 2.0));
                        }
                    }

                    return [
                        'first_exception' => $firstException,
                        'first_is_canceled' => $firstIsCanceled,
                        'second_exception' => $secondException,
                        'released_during_cancel' => $releasedDuringCancel,
                    ];
                },
            ]);
        } finally {
            $siblingWriteEntered->close();
            $releaseSiblingWrite->close();
        }

        $this->assertTrue($siblingReleased);
        $this->respondSuccessfully($engineClient, 1, 'sibling-done');
        $this->assertSame('sibling-done', $sibling->wait()->getValue());

        $this->assertInstanceOf(RpcException::class, $results['retry_cancel']['first_exception']);
        $this->assertSame(StatusCode::Cancelled, $results['retry_cancel']['first_exception']->status()->code());
        $this->assertInstanceOf(RpcException::class, $results['retry_cancel']['second_exception']);
        $this->assertSame(StatusCode::Cancelled, $results['retry_cancel']['second_exception']->status()->code());

        if ($observerThrows) {
            $this->assertFalse($results['retry_cancel']['released_during_cancel']);
        }

        $this->assertFalse($results['retry_cancel']['first_is_canceled']);
        $this->assertCount(2, $engineClient->sentRequests);
        $this->assertCount(1, $observedResults);
        $this->assertSame(StatusCode::Cancelled, $observedResults[0]->status?->code());
        $this->assertSame(1, $observedResults[0]->attemptCount);
    }

    public function testQueuedClientStreamWritePreservesSettledTrailersOnRetirement(): void
    {
        $retireClient = new class extends ClientCallClient {
            /** @var array<int, true> */
            public array $keepStreamOpenOnEnd = [];

            public function isStreamOpen(int $streamId): bool
            {
                return isset($this->keepStreamOpenOnEnd[$streamId]) || parent::isStreamOpen($streamId);
            }
        };
        $retireClient->keepStreamOpenOnEnd[1] = true;
        $client = $this->client(new ClientCallClientFactory($retireClient), ['connections' => 1]);
        $upload = $client->clientStream('/testing.Service/ClientStream', [StringValue::class, 'decode']);
        $sibling = $client->clientStream('/testing.Service/Sibling', [StringValue::class, 'decode']);

        $siblingEntered = new Channel(1);
        $releaseSibling = new Channel(1);
        $siblingReleased = false;
        $retireClient->writeUsing(static function () use ($siblingEntered, $releaseSibling, &$siblingReleased): void {
            $siblingEntered->push(true);
            $siblingReleased = $releaseSibling->pop(2.0) === true;
        });

        try {
            $results = parallel([
                'sibling' => static function () use ($sibling): void {
                    $sibling->write((new StringValue)->setValue('hold'));
                },
                'upload' => static function () use ($upload): ?Throwable {
                    try {
                        $upload->write((new StringValue)->setValue('queued'));
                    } catch (Throwable $throwable) {
                        return $throwable;
                    }

                    return null;
                },
                'deliver' => function () use ($retireClient, $upload, $sibling, $siblingEntered, $releaseSibling): void {
                    try {
                        $this->assertTrue($siblingEntered->pop(1.0));
                        $retireClient->respond(new Response(1, 200, [
                            'content-type' => 'application/grpc+proto',
                            'grpc-status' => (string) StatusCode::PermissionDenied->value,
                            'grpc-message' => 'denied',
                            'x-reason' => 'quota',
                        ], '', false));
                        $this->respondSuccessfully($retireClient, 3, 'sibling-ok');
                        $this->assertSame(StatusCode::PermissionDenied, $upload->status()->code());
                        $this->assertSame(StatusCode::Ok, $sibling->status()->code());
                        $releaseSibling->push(true);
                    } finally {
                        $releaseSibling->close();
                    }
                },
            ]);
        } finally {
            $siblingEntered->close();
            $releaseSibling->close();
        }

        $this->assertTrue($siblingReleased);
        $this->assertSame('sibling-ok', $sibling->wait()->getValue());
        $this->assertSame(1, $retireClient->closeCount);
        $this->assertInstanceOf(RpcException::class, $results['upload']);
        $this->assertSame(StatusCode::PermissionDenied, $results['upload']->status()->code());
        $this->assertSame('quota', $results['upload']->trailers()->first('x-reason'));
        $this->assertSame(StatusCode::PermissionDenied, $upload->status()->code());
    }

    #[TestWith(['write'])]
    #[TestWith(['writesDone'])]
    public function testClientStreamWritePropagatesWrappedLogicCancellationAfterStreamSettles(string $operation): void
    {
        $cancelClient = new ClientCallClient;
        $cancelGrpc = $this->client(new ClientCallClientFactory($cancelClient), ['connections' => 1]);
        $stream = $cancelGrpc->clientStream('/testing.Service/ClientStream', [StringValue::class, 'decode']);
        $wrapped = new LogicException('wrapped logic cancel', previous: new CanceledException('cancel'));
        $cancelClient->writeUsing(function () use ($cancelClient, $stream, $wrapped): never {
            $this->respondSuccessfully($cancelClient, 1, 'early-ok');
            $this->assertSame(StatusCode::Ok, $stream->status()->code());

            throw $wrapped;
        });
        $caught = null;

        try {
            if ($operation === 'write') {
                $stream->write((new StringValue)->setValue('payload'));
            } else {
                $stream->writesDone();
            }
        } catch (Throwable $throwable) {
            $caught = $throwable;
        }

        $this->assertSame($wrapped, $caught);
    }

    public function testGeneratedRequestMethodsRetainTheirProtectedNamesAndArgumentOrder(): void
    {
        foreach ([
            '_simpleRequest' => ['method', 'argument', 'deserialize', 'metadata', 'options'],
            '_clientStreamRequest' => ['method', 'deserialize', 'metadata', 'options'],
            '_serverStreamRequest' => ['method', 'argument', 'deserialize', 'metadata', 'options'],
            '_bidiRequest' => ['method', 'deserialize', 'metadata', 'options'],
        ] as $method => $parameters) {
            $reflection = new ReflectionMethod(BaseClient::class, $method);

            $this->assertTrue($reflection->isProtected());
            $this->assertSame(
                $parameters,
                array_map(static fn ($parameter): string => $parameter->getName(), $reflection->getParameters()),
            );
        }
    }

    /**
     * Bind the engine factory and create a tracked client.
     *
     * @param array<string, mixed> $options
     */
    private function client(
        ClientCallClientFactory $factory,
        array $options = [],
        string $target = 'example.test:50051',
    ): TestingBaseClient {
        $this->bindFactory($factory);

        return $this->newClient($target, $options);
    }

    /**
     * Bind an engine factory in an isolated container.
     */
    private function bindFactory(ClientCallClientFactory $factory): void
    {
        $container = Container::setInstance(new Container);
        $container->instance(ClientFactoryInterface::class, $factory);
    }

    /**
     * Bind the real Swoole HTTP/2 engine factory in an isolated container.
     */
    private function bindNativeEngineFactory(): void
    {
        $container = Container::setInstance(new Container);
        $container->instance(ClientFactoryInterface::class, new ClientFactory);
    }

    /**
     * Run a callback against a loopback HTTP/2 server and native gRPC client.
     *
     * @template T
     * @param callable(Socket, TestingBaseClient): T $callback
     * @return T
     */
    private function withLoopbackClient(callable $callback): mixed
    {
        $server = $this->loopbackServer();
        $client = null;

        try {
            $port = $server->getsockname()['port'];
            $this->bindNativeEngineFactory();
            $client = $this->newClient("http://127.0.0.1:{$port}", ['timeout' => 5.0]);

            return $callback($server, $client);
        } finally {
            try {
                $client?->close();
            } finally {
                $server->close();
            }
        }
    }

    /**
     * Open a bound TCP loopback listener on an ephemeral port.
     */
    private function loopbackServer(): Socket
    {
        $server = new Socket(AF_INET, SOCK_STREAM, 0);

        try {
            $this->assertTrue($server->bind('127.0.0.1', 0));
            $this->assertTrue($server->listen(16));
        } catch (Throwable $throwable) {
            $server->close();

            throw $throwable;
        }

        return $server;
    }

    /**
     * Read the client HTTP/2 preface and send server SETTINGS.
     *
     * @param array<int, int> $settings
     */
    private function acceptHttp2Connection(Socket $socket, array $settings = []): void
    {
        $preface = $socket->recvAll(24, 2.0);
        $this->assertSame("PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n", $preface);

        $payload = '';
        foreach ($settings as $id => $value) {
            $payload .= pack('nN', $id, $value);
        }

        $socket->sendAll($this->http2Frame(0x04, 0x00, 0, $payload));
    }

    /**
     * Read one HTTP/2 frame while automatically acknowledging peer SETTINGS frames.
     *
     * @return array{type: int, flags: int, stream_id: int, payload: string}
     */
    private function readHttp2Frame(Socket $socket): array
    {
        while (true) {
            $header = $socket->recvAll(9, 2.0);
            $this->assertIsString($header);
            $this->assertSame(9, strlen($header));

            $length = (ord($header[0]) << 16) | (ord($header[1]) << 8) | ord($header[2]);
            $type = ord($header[3]);
            $flags = ord($header[4]);
            $streamId = unpack('N', substr($header, 5, 4))[1] & 0x7FFFFFFF;
            $payload = '';

            if ($length > 0) {
                $payload = $socket->recvAll($length, 2.0);
                $this->assertIsString($payload);
                $this->assertSame($length, strlen($payload));
            }

            if ($type === 0x04 && ($flags & 0x01) === 0) {
                $socket->sendAll($this->http2Frame(0x04, 0x01, 0, ''));

                continue;
            }

            return [
                'type' => $type,
                'flags' => $flags,
                'stream_id' => $streamId,
                'payload' => $payload,
            ];
        }
    }

    /**
     * Read HTTP/2 frames until every expected stream ID (and optional SETTINGS ACK) has arrived.
     *
     * @param list<int> $expectedStreamIds
     * @param null|array<int, string> $streamPayloads
     * @return list<int>
     */
    private function waitForHttp2Streams(
        Socket $socket,
        array $expectedStreamIds,
        bool $endStream = false,
        bool $requireSettingsAck = false,
        ?array &$streamPayloads = null,
    ): array {
        $matched = [];
        $observed = [];
        $settingsAcknowledged = ! $requireSettingsAck;

        while (count($matched) < count($expectedStreamIds) || ! $settingsAcknowledged) {
            $frame = $this->readHttp2Frame($socket);
            $type = $frame['type'];
            $flags = $frame['flags'];
            $streamId = $frame['stream_id'];

            if ($type === 0x04 && ($flags & 0x01) !== 0) {
                $settingsAcknowledged = true;

                continue;
            }

            if ($type === 0x01 && $streamId > 0) {
                $observed[$streamId] = true;
            }

            if ($type === 0x00 && $streamId > 0 && $streamPayloads !== null) {
                $streamPayloads[$streamId] = ($streamPayloads[$streamId] ?? '') . $frame['payload'];
            }

            if (in_array($streamId, $expectedStreamIds, true)) {
                if (! $endStream && $type === 0x01) {
                    $matched[$streamId] = true;
                } elseif ($endStream && ($type === 0x00 || $type === 0x01) && ($flags & 0x01) !== 0) {
                    $matched[$streamId] = true;
                }
            }
        }

        return array_keys($observed);
    }

    /**
     * Read HTTP/2 frames until a frame of the expected type arrives on the given stream.
     */
    private function waitForHttp2FrameType(Socket $socket, int $expectedStreamId, int $expectedType): void
    {
        while (true) {
            $frame = $this->readHttp2Frame($socket);

            if ($frame['stream_id'] === $expectedStreamId && $frame['type'] === $expectedType) {
                return;
            }
        }
    }

    /**
     * Send one complete unary gRPC response over raw HTTP/2 frames.
     */
    private function sendGrpcUnaryResponse(Socket $socket, int $streamId, string $value): void
    {
        $frame = (new FrameEncoder(1024))->encode($this->serialized($value));
        $socket->sendAll(
            $this->http2Frame(0x01, 0x04, $streamId, $this->hpackHeaders([
                ':status' => '200',
                'content-type' => 'application/grpc+proto',
            ]))
            . $this->http2Frame(0x00, 0x00, $streamId, $frame)
            . $this->http2Frame(0x01, 0x05, $streamId, $this->hpackHeaders([
                'grpc-status' => '0',
            ]))
        );
    }

    /**
     * Build one raw HTTP/2 frame.
     */
    private function http2Frame(int $type, int $flags, int $streamId, string $payload): string
    {
        $length = strlen($payload);

        return chr(($length >> 16) & 0xFF)
            . chr(($length >> 8) & 0xFF)
            . chr($length & 0xFF)
            . chr($type)
            . chr($flags)
            . pack('N', $streamId & 0x7FFFFFFF)
            . $payload;
    }

    /**
     * Encode an uncompressed HPACK header block for loopback tests.
     *
     * @param array<array-key, string> $headers
     */
    private function hpackHeaders(array $headers): string
    {
        $encoded = '';

        foreach ($headers as $name => $value) {
            $name = (string) $name;

            if ($name === ':status' && $value === '200') {
                $encoded .= "\x88";

                continue;
            }

            $encoded .= "\x00" . chr(strlen($name)) . $name . chr(strlen($value)) . $value;
        }

        return $encoded;
    }

    /**
     * Create a tracked client from the currently bound engine factory.
     *
     * @param array<string, mixed> $options
     */
    private function newClient(
        string $target = 'example.test:50051',
        array $options = [],
    ): TestingBaseClient {
        $client = new TestingBaseClient($target, $options);
        $this->clients[] = $client;

        return $client;
    }

    /**
     * Deliver one successful unary response.
     */
    private function respondSuccessfully(
        ClientCallClient $client,
        int $streamId,
        string $value,
    ): void {
        $encoder = new FrameEncoder(1024);
        $client->respond(new Response(
            $streamId,
            200,
            ['content-type' => 'application/grpc+proto'],
            $encoder->encode($this->serialized($value)),
            true,
        ));
        $client->respond($this->trailersOnly($streamId, StatusCode::Ok));
    }

    /**
     * Build a trailers-only response event.
     *
     * @param array<string, string> $headers
     */
    private function trailersOnly(
        int $streamId,
        StatusCode $status,
        array $headers = [],
    ): Response {
        return new Response(
            $streamId,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => (string) $status->value,
                ...$headers,
            ],
            '',
            false,
        );
    }

    /**
     * Serialize a string wrapper fixture.
     */
    private function serialized(string $value): string
    {
        return (new StringValue)->setValue($value)->serializeToString();
    }

    /**
     * Create an engine client that fails after completing native close cleanup.
     */
    private function clientThatFailsToClose(Throwable $failure): ClientCallClient
    {
        return new class($failure) extends ClientCallClient {
            public function __construct(private readonly Throwable $failure)
            {
                parent::__construct();
            }

            public function close(): void
            {
                parent::close();

                throw $this->failure;
            }
        };
    }
}

class TestingBaseClient extends BaseClient
{
    public int $prepareMetadataCalls = 0;

    public ?string $ambientMetadata = null;

    /** @var null|Closure(array<string, list<string>|string>|Metadata, Metadata): Metadata */
    public ?Closure $prepareMetadataUsing = null;

    /**
     * Return configured default metadata for testing.
     */
    public function defaultMetadataForTest(): Metadata
    {
        return $this->defaultMetadata();
    }

    /**
     * Start a unary fixture call.
     *
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     * @param array<string, list<string>|string>|Metadata $metadata
     * @param array<string, mixed> $options
     */
    public function unary(
        string $method,
        Message $argument,
        array|callable $deserialize,
        array|Metadata $metadata = [],
        array $options = [],
    ): UnaryCall {
        return $this->_simpleRequest($method, $argument, $deserialize, $metadata, $options);
    }

    /**
     * Start a client-streaming fixture call.
     *
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     * @param array<string, list<string>|string>|Metadata $metadata
     * @param array<string, mixed> $options
     */
    public function clientStream(
        string $method,
        array|callable $deserialize,
        array|Metadata $metadata = [],
        array $options = [],
    ): ClientStreamingCall {
        return $this->_clientStreamRequest($method, $deserialize, $metadata, $options);
    }

    /**
     * Start a server-streaming fixture call.
     *
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     * @param array<string, list<string>|string>|Metadata $metadata
     * @param array<string, mixed> $options
     */
    public function serverStream(
        string $method,
        Message $argument,
        array|callable $deserialize,
        array|Metadata $metadata = [],
        array $options = [],
    ): ServerStreamingCall {
        return $this->_serverStreamRequest($method, $argument, $deserialize, $metadata, $options);
    }

    /**
     * Start a bidirectional-streaming fixture call.
     *
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     * @param array<string, list<string>|string>|Metadata $metadata
     * @param array<string, mixed> $options
     */
    public function bidi(
        string $method,
        array|callable $deserialize,
        array|Metadata $metadata = [],
        array $options = [],
    ): BidiStreamingCall {
        return $this->_bidiRequest($method, $deserialize, $metadata, $options);
    }

    /**
     * Prepare metadata for a fixture RPC.
     *
     * @param array<string, list<string>|string>|Metadata $metadata
     */
    protected function prepareMetadata(array|Metadata $metadata): Metadata
    {
        ++$this->prepareMetadataCalls;
        $prepared = parent::prepareMetadata($metadata);

        if ($this->prepareMetadataUsing !== null) {
            return ($this->prepareMetadataUsing)($metadata, $prepared);
        }

        return $this->ambientMetadata === null
            ? $prepared
            : $prepared->with('x-ambient', $this->ambientMetadata);
    }
}

class DelayedClientCallClientFactory extends ClientCallClientFactory
{
    private bool $delayed = false;

    public function __construct(
        private readonly int $delayMicroseconds,
        ClientCallClient ...$clients,
    ) {
        parent::__construct(...$clients);
    }

    public function make(
        string $host,
        int $port = 80,
        bool $ssl = false,
        array $settings = [],
    ): ClientInterface {
        if (! $this->delayed) {
            $this->delayed = true;
            usleep($this->delayMicroseconds);
        }

        return parent::make($host, $port, $ssl, $settings);
    }
}

class BaseClientGrpcOperationObserverStub implements GrpcOperationObserver
{
    public function __construct(
        private readonly Closure $startingCallback,
        private readonly Closure $finishedCallback,
    ) {
    }

    public function starting(GrpcOperation $operation): mixed
    {
        return ($this->startingCallback)($operation);
    }

    public function finished(
        GrpcOperation $operation,
        mixed $token,
        GrpcOperationResult $result,
    ): void {
        ($this->finishedCallback)($operation, $token, $result);
    }
}
