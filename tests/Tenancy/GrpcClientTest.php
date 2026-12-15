<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Grpc\Client\BaseClient;
use Hypervel\Grpc\Client\BidiStreamingCall;
use Hypervel\Grpc\Client\ClientStreamingCall;
use Hypervel\Grpc\Client\RetryPolicy;
use Hypervel\Grpc\Client\ServerStreamingCall;
use Hypervel\Grpc\Client\UnaryCall;
use Hypervel\Grpc\Metadata;
use Hypervel\Grpc\Protocol\FrameEncoder;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Integrations\Grpc\Client\TenantAwareClient;
use Hypervel\Tenancy\Integrations\Grpc\Client\TenantRequiredClient;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\Tenancy\Fixtures\Grpc\ClientCallClient;
use Hypervel\Tests\Tenancy\Fixtures\Grpc\ClientCallClientFactory;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

use function array_map;
use function count;
use function Hypervel\Coroutine\parallel;
use function usleep;

class GrpcClientTest extends TestCase
{
    use VerifiesDoubles;

    private const string TENANT_A = '019c1234-5678-7abc-8def-0123456789ab';

    private const string TENANT_B = '019c9876-5432-7abc-8def-0123456789ab';

    /** @var list<BaseClient> */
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

    /**
     * Assert every outbound call shape carries ambient tenant metadata.
     */
    #[Group('tenancy-security-invariant-grpc-metadata-tenancy')]
    public function testEveryCallShapeCarriesAmbientTenant(): void
    {
        $engine = new ClientCallClient;
        $this->environment(
            new ClientCallClientFactory($engine),
            $this->tenant(self::TENANT_A),
        );
        $client = $this->awareClient();
        $argument = new StringValue;
        $deserialize = [StringValue::class, 'decode'];

        $calls = [
            $client->unary(
                '/testing.Service/Unary',
                $argument,
                $deserialize,
            ),
            $client->serverStream(
                '/testing.Service/ServerStream',
                $argument,
                $deserialize,
            ),
            $client->clientStream(
                '/testing.Service/ClientStream',
                $deserialize,
            ),
            $client->bidi(
                '/testing.Service/Bidi',
                $deserialize,
            ),
        ];

        $this->assertInstanceOf(UnaryCall::class, $calls[0]);
        $this->assertInstanceOf(ServerStreamingCall::class, $calls[1]);
        $this->assertInstanceOf(ClientStreamingCall::class, $calls[2]);
        $this->assertInstanceOf(BidiStreamingCall::class, $calls[3]);

        $this->assertCount(4, $engine->sentRequests);

        foreach ($engine->sentRequests as $request) {
            $this->assertSame(
                self::TENANT_A,
                $request->getHeaders()['x-tenant'],
            );
        }
    }

    /**
     * Assert matching caller metadata passes without duplication.
     */
    public function testAcceptsExactlyOneMatchingCallerValue(): void
    {
        $engine = new ClientCallClient;
        $this->environment(
            new ClientCallClientFactory($engine),
            $this->tenant(self::TENANT_A),
        );
        $client = $this->awareClient();

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
            ['x-tenant' => self::TENANT_A],
        );

        $this->assertSame(
            self::TENANT_A,
            $engine->sentRequests[0]->getHeaders()['x-tenant'],
        );
    }

    /**
     * Assert conflicting and repeated metadata fail before transport.
     *
     * @param list<string> $values
     */
    #[DataProvider('conflictingMetadata')]
    public function testRejectsConflictingCallerMetadata(
        array $values,
        string $message,
    ): void {
        $engine = new ClientCallClient;
        $this->environment(
            new ClientCallClientFactory($engine),
            $this->tenant(self::TENANT_A),
        );
        $client = $this->awareClient();

        try {
            $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
                ['x-tenant' => $values],
            );
            $this->fail('Expected conflicting gRPC metadata to fail.');
        } catch (TenantMismatchException $exception) {
            $this->assertStringContainsString(
                '[x-tenant]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '[tenancy.resolvers.header.name]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                $message,
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $engine->sentRequests);
    }

    /**
     * Return conflicting caller metadata.
     *
     * @return iterable<string, array{list<string>, string}>
     */
    public static function conflictingMetadata(): iterable
    {
        yield 'one mismatch' => [[self::TENANT_B], self::TENANT_B];
        yield 'multiple' => [[
            self::TENANT_A,
            self::TENANT_A,
        ], 'multiple tenant values'];
    }

    /**
     * Assert an optional client may make a tenantless call.
     */
    public function testOptionalClientAllowsAbsentTenantAndMetadata(): void
    {
        $engine = new ClientCallClient;
        $this->environment(new ClientCallClientFactory($engine));
        $client = $this->awareClient();

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertArrayNotHasKey(
            'x-tenant',
            $engine->sentRequests[0]->getHeaders(),
        );
    }

    /**
     * Assert caller metadata cannot establish tenancy on any client.
     *
     * @param class-string<TestingTenantAwareClient|TestingTenantRequiredClient> $clientClass
     */
    #[DataProvider('tenantAwareClientClasses')]
    public function testRejectsCallerMetadataWithoutAmbientContext(
        string $clientClass,
    ): void {
        $engine = new ClientCallClient;
        $this->environment(new ClientCallClientFactory($engine));
        $client = $this->track(new $clientClass('example.test:50051'));

        try {
            $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
                ['x-tenant' => self::TENANT_A],
            );
            $this->fail(
                'Expected context-free gRPC metadata to fail.',
            );
        } catch (TenantMismatchException $exception) {
            $this->assertStringContainsString(
                '[x-tenant]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '[tenancy.resolvers.header.name]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'Tenancy::forTenant()',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString(
                self::TENANT_A,
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $engine->sentRequests);
    }

    /**
     * Return tenant-aware client classes.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function tenantAwareClientClasses(): iterable
    {
        yield 'optional' => [TestingTenantAwareClient::class];
        yield 'required' => [TestingTenantRequiredClient::class];
    }

    /**
     * Assert a required client rejects missing tenant context.
     */
    public function testRequiredClientRejectsAbsentTenantContext(): void
    {
        $engine = new ClientCallClient;
        $this->environment(new ClientCallClientFactory($engine));
        $client = $this->requiredClient();

        $this->expectException(TenantContextMissingException::class);
        $this->expectExceptionMessage('tenant-required gRPC client');

        try {
            $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
        } finally {
            $this->assertSame([], $engine->sentRequests);
        }
    }

    /**
     * Assert worker-lifetime client defaults cannot carry tenant identity.
     */
    #[DataProvider('tenantDefaultMetadata')]
    public function testRejectsTenantConstructorDefault(
        array|Metadata $metadata,
    ): void {
        $this->environment(
            new ClientCallClientFactory(new ClientCallClient),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[x-tenant]');
        $this->expectExceptionMessage(
            '[tenancy.resolvers.header.name]',
        );

        new TestingTenantAwareClient(
            'example.test:50051',
            ['metadata' => $metadata],
        );
    }

    /**
     * Return tenant-bearing constructor defaults.
     *
     * @return iterable<string, array{array<string, string>|Metadata}>
     */
    public static function tenantDefaultMetadata(): iterable
    {
        yield 'array' => [[
            'x-tenant' => self::TENANT_A,
        ]];
        yield 'metadata' => [Metadata::make([
            'x-tenant' => self::TENANT_A,
        ])];
    }

    /**
     * Assert the configured metadata name owns injection and diagnostics.
     */
    public function testUsesConfiguredMetadataName(): void
    {
        $engine = new ClientCallClient;
        $this->environment(
            new ClientCallClientFactory($engine),
            $this->tenant(self::TENANT_A),
            'x-account',
        );
        $client = $this->awareClient();

        $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $headers = $engine->sentRequests[0]->getHeaders();
        $this->assertSame(self::TENANT_A, $headers['x-account']);
        $this->assertArrayNotHasKey('x-tenant', $headers);
    }

    /**
     * Assert explicit tenant switching changes the complete RPC frame.
     */
    public function testForTenantSuppliesAndRestoresClientContext(): void
    {
        $engine = new ClientCallClient;
        $manager = $this->environment(
            new ClientCallClientFactory($engine),
            $this->tenant(self::TENANT_A),
        );
        $client = $this->awareClient();

        $tenantBCall = $manager->forTenant(
            $this->tenant(self::TENANT_B),
            fn (): UnaryCall => $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            ),
        );
        $tenantACall = $client->unary(
            '/testing.Service/Unary',
            new StringValue,
            [StringValue::class, 'decode'],
        );

        $this->assertInstanceOf(UnaryCall::class, $tenantBCall);
        $this->assertInstanceOf(UnaryCall::class, $tenantACall);

        $this->assertSame([
            self::TENANT_B,
            self::TENANT_A,
        ], array_map(
            static fn ($request): string => $request
                ->getHeaders()['x-tenant'],
            $engine->sentRequests,
        ));
    }

    /**
     * Assert unary retries retain the RPC-creation tenant snapshot.
     */
    public function testUnaryRetryRetainsTenantSnapshot(): void
    {
        $this->assertRetryRetainsTenantSnapshot(serverStream: false);
    }

    /**
     * Assert server-stream retries retain the RPC-creation tenant snapshot.
     */
    public function testServerStreamRetryRetainsTenantSnapshot(): void
    {
        $this->assertRetryRetainsTenantSnapshot(serverStream: true);
    }

    /**
     * Configure an isolated client environment.
     */
    private function environment(
        ClientCallClientFactory $factory,
        ?Tenant $tenant = null,
        string $metadataName = 'x-tenant',
    ): TenancyManager {
        $container = Container::setInstance(new Container);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->never();
        $container->instance(Dispatcher::class, $events);
        $config = new ConfigRepository([
            'tenancy' => [
                'resolvers' => [
                    'header' => ['name' => $metadataName],
                ],
            ],
        ]);
        $manager = new TenancyManager(
            Double::for(TenantRepository::class)->strict(),
            $config,
            $container,
        );
        $manager->setTenant($tenant);
        $container->instance('config', $config);
        $container->instance(TenancyManager::class, $manager);
        $container->instance(ClientFactoryInterface::class, $factory);

        return $manager;
    }

    /**
     * Create and track an optional tenant-aware client.
     *
     * @param array<string, mixed> $options
     */
    private function awareClient(
        array $options = [],
    ): TestingTenantAwareClient {
        return $this->track(
            new TestingTenantAwareClient(
                'example.test:50051',
                $options,
            ),
        );
    }

    /**
     * Create and track a tenant-required client.
     *
     * @param array<string, mixed> $options
     */
    private function requiredClient(
        array $options = [],
    ): TestingTenantRequiredClient {
        return $this->track(
            new TestingTenantRequiredClient(
                'example.test:50051',
                $options,
            ),
        );
    }

    /**
     * Track a client for exception-safe connection cleanup.
     *
     * @template TClient of BaseClient
     * @param TClient $client
     * @return TClient
     */
    private function track(BaseClient $client): BaseClient
    {
        $this->clients[] = $client;

        return $client;
    }

    /**
     * Assert one retryable call retains its creation-time tenant.
     */
    private function assertRetryRetainsTenantSnapshot(
        bool $serverStream,
    ): void {
        $engine = new ClientCallClient;
        $manager = $this->environment(
            new ClientCallClientFactory($engine),
            $this->tenant(self::TENANT_A),
        );
        $client = $this->awareClient([
            'retry' => new RetryPolicy(maxAttempts: 2),
        ]);
        $call = $serverStream
            ? $client->serverStream(
                '/testing.Service/ServerStream',
                new StringValue,
                [StringValue::class, 'decode'],
            )
            : $client->unary(
                '/testing.Service/Unary',
                new StringValue,
                [StringValue::class, 'decode'],
            );
        $manager->setTenant($this->tenant(self::TENANT_B));

        $results = parallel([
            'read' => static fn (): ?Message => $serverStream
                ? $call->read()
                : $call->wait(),
            'responses' => function () use ($engine): null {
                $engine->respond($this->trailersOnly(
                    1,
                    StatusCode::Unavailable,
                    ['grpc-retry-pushback-ms' => '0'],
                ));

                while (count($engine->sentRequests) < 2) {
                    usleep(100);
                }

                $this->respondSuccessfully($engine, 3);

                return null;
            },
        ]);

        $this->assertInstanceOf(StringValue::class, $results['read']);
        $this->assertSame([
            self::TENANT_A,
            self::TENANT_A,
        ], array_map(
            static fn ($request): string => $request
                ->getHeaders()['x-tenant'],
            $engine->sentRequests,
        ));
    }

    /**
     * Deliver one successful response.
     */
    private function respondSuccessfully(
        ClientCallClient $client,
        int $streamId,
    ): void {
        $encoder = new FrameEncoder(1024);
        $client->respond(new Response(
            $streamId,
            200,
            ['content-type' => 'application/grpc+proto'],
            $encoder->encode(
                (new StringValue)
                    ->setValue('response')
                    ->serializeToString(),
            ),
            true,
        ));
        $client->respond($this->trailersOnly(
            $streamId,
            StatusCode::Ok,
        ));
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
     * Create a tenant fixture.
     */
    private function tenant(string $key): Tenant
    {
        $tenant = new Tenant;
        $tenant->setRawAttributes([
            'id' => $key,
            'name' => 'Tenant',
            'slug' => 'tenant',
            'status' => 'active',
            'settings' => [],
        ], true);

        return $tenant;
    }
}

class TestingTenantAwareClient extends TenantAwareClient
{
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
        return $this->_simpleRequest(
            $method,
            $argument,
            $deserialize,
            $metadata,
            $options,
        );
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
        return $this->_clientStreamRequest(
            $method,
            $deserialize,
            $metadata,
            $options,
        );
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
        return $this->_serverStreamRequest(
            $method,
            $argument,
            $deserialize,
            $metadata,
            $options,
        );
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
        return $this->_bidiRequest(
            $method,
            $deserialize,
            $metadata,
            $options,
        );
    }
}

class TestingTenantRequiredClient extends TenantRequiredClient
{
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
        return $this->_simpleRequest(
            $method,
            $argument,
            $deserialize,
            $metadata,
            $options,
        );
    }
}
