<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Grpc\Tenancy;

use Closure;
use Google\Protobuf\StringValue;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Engine\Http\V2\ClientFactory;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Testing\Concerns\InteractsWithServer;
use Hypervel\Grpc\Client\BaseClient;
use Hypervel\Grpc\Client\ServerStreamingCall;
use Hypervel\Grpc\Client\UnaryCall;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Integrations\Tenancy\Client\TenantAwareClient;
use Hypervel\Grpc\Metadata;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\Integration\Grpc\Fixtures\Tenancy\TenancyGrpcTenantRepository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Throwable;

class GrpcTenancyFeatureTest extends TestCase
{
    use InteractsWithServer;
    use VerifiesDoubles;

    protected int $serverPort = 19530;

    private TenancyManager $tenancy;

    /** @var list<BaseClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInteractsWithServer();

        $container = Container::setInstance(new Container);
        $container->instance(
            ClientFactoryInterface::class,
            new ClientFactory,
        );
        $container->instance(
            DispatcherContract::class,
            new Dispatcher($container),
        );
        $config = new ConfigRepository([
            'tenancy' => [
                'resolvers' => [
                    'header' => ['name' => 'x-tenant'],
                ],
            ],
        ]);
        $this->tenancy = new TenancyManager(
            Double::for(TenantRepository::class)->strict(),
            $config,
            $container,
        );
        $container->instance('config', $config);
        $container->instance(TenancyManager::class, $this->tenancy);
    }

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
     * Assert trusted header resolution precedes authentication and access.
     */
    public function testTrustedHeaderRoleUsesItsSelectedGuard(): void
    {
        $this->tenancy->setTenant($this->tenant(
            TenancyGrpcTenantRepository::TENANT_KEY,
        ));
        $client = $this->awareClient($this->target());
        $response = $client->headerUnary(
            $this->message('header'),
            ['x-tenancy-trusted' => 'yes'],
        )->wait();

        $this->assertSame(
            'header|'
            . TenancyGrpcTenantRepository::TENANT_KEY
            . '|grpc-header',
            $response->getValue(),
        );

        $this->assertRpcStatus(
            fn (): StringValue => $client
                ->headerUnary($this->message('untrusted'))
                ->wait(),
            StatusCode::NotFound,
        );
    }

    /**
     * Assert token resolution follows authentication and enforces access.
     */
    public function testTokenRoleUsesCredentialTenantAndSelectedGuard(): void
    {
        $client = $this->plainClient($this->target());
        $response = $client->tokenUnary(
            $this->message('token'),
            ['authorization' => 'Bearer tenant'],
        )->wait();

        $this->assertSame(
            'token|'
            . TenancyGrpcTenantRepository::TENANT_KEY
            . '|grpc-token',
            $response->getValue(),
        );

        $this->assertRpcStatus(
            fn (): StringValue => $client->tokenUnary(
                $this->message('denied'),
                ['authorization' => 'Bearer denied'],
            )->wait(),
            StatusCode::PermissionDenied,
        );
    }

    /**
     * Assert landlord resolution requires its configured endpoint authority.
     */
    public function testLandlordRoleRequiresLandlordAuthority(): void
    {
        $this->tenancy->setTenant(
            $this->tenant(Tenant::LANDLORD_KEY),
        );
        $client = $this->awareClient(
            'admin.localhost:' . $this->serverPort,
        );
        $response = $client
            ->landlordUnary($this->message('landlord'))
            ->wait();

        $this->assertSame(
            'landlord|' . Tenant::LANDLORD_KEY . '|grpc-landlord',
            $response->getValue(),
        );

        $this->assertRpcStatus(
            fn (): StringValue => $this->plainClient($this->target())
                ->landlordUnary($this->message('wrong-authority'))
                ->wait(),
            StatusCode::NotFound,
        );
    }

    /**
     * Assert later server-stream items retain the established tenant.
     */
    public function testLazyServerStreamRetainsTenantContext(): void
    {
        $this->tenancy->setTenant($this->tenant(
            TenancyGrpcTenantRepository::TENANT_KEY,
        ));
        $stream = $this->awareClient($this->target())->headerStream(
            $this->message('success'),
            ['x-tenancy-trusted' => 'yes'],
        );

        $this->assertSame(
            'stream:1|'
            . TenancyGrpcTenantRepository::TENANT_KEY
            . '|grpc-header',
            $stream->read()?->getValue(),
        );
        $this->assertSame(
            'stream:2|'
            . TenancyGrpcTenantRepository::TENANT_KEY
            . '|grpc-header',
            $stream->read()?->getValue(),
        );
        $this->assertNull($stream->read());
    }

    /**
     * Assert failed and expired streams cannot leak into another request.
     */
    public function testStreamFailureDeadlineAndCrossRequestIsolation(): void
    {
        $this->tenancy->setTenant($this->tenant(
            TenancyGrpcTenantRepository::TENANT_KEY,
        ));
        $client = $this->awareClient($this->target());
        $failure = $client->headerStream(
            $this->message('failure'),
            ['x-tenancy-trusted' => 'yes'],
        );

        $this->assertNotNull($failure->read());
        $this->assertRpcStatus(
            static fn (): ?StringValue => $failure->read(),
            StatusCode::Unavailable,
        );
        $this->assertSame(
            'none',
            $this->plainClient($this->target())
                ->plain($this->message('after-failure'))
                ->wait()
                ->getValue(),
        );

        $slow = $client->headerStream(
            $this->message('slow'),
            ['x-tenancy-trusted' => 'yes'],
            ['timeout' => 0.05],
        );

        $this->assertRpcStatus(
            static function () use ($slow): void {
                while ($slow->read() !== null) {
                    // Drain until the terminal status reports the deadline.
                }
            },
            StatusCode::DeadlineExceeded,
        );
        $this->assertSame(
            'none',
            $this->plainClient($this->target())
                ->plain($this->message('after-deadline'))
                ->wait()
                ->getValue(),
        );
    }

    /**
     * Create a tracked tenant-aware client.
     */
    private function awareClient(
        string $target,
    ): TenancyGrpcAwareClient {
        return $this->track(new TenancyGrpcAwareClient(
            $target,
            ['timeout' => 2.0],
        ));
    }

    /**
     * Create a tracked plain client.
     */
    private function plainClient(
        string $target,
    ): TenancyGrpcPlainClient {
        return $this->track(new TenancyGrpcPlainClient(
            $target,
            ['timeout' => 2.0],
        ));
    }

    /**
     * Track a client for exception-safe cleanup.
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
     * Return the ordinary test-server target.
     */
    private function target(): string
    {
        return $this->getServerHost() . ':' . $this->serverPort;
    }

    /**
     * Create an active tenant fixture.
     */
    private function tenant(string $key): Tenant
    {
        return (new Tenant)->setRawAttributes([
            'id' => $key,
            'name' => 'Tenant',
            'slug' => 'tenant',
            'status' => 'active',
            'settings' => [],
        ], true);
    }

    /**
     * Create a string request.
     */
    private function message(string $value): StringValue
    {
        return (new StringValue)->setValue($value);
    }

    /**
     * Assert an RPC fails with the expected status.
     */
    private function assertRpcStatus(
        Closure $callback,
        StatusCode $expected,
    ): void {
        try {
            $callback();
            $this->fail(
                "Expected gRPC status [{$expected->name}].",
            );
        } catch (RpcException $exception) {
            $this->assertSame($expected, $exception->status()->code());
        }
    }
}

class TenancyGrpcAwareClient extends TenantAwareClient
{
    /**
     * Start the header-role unary call.
     *
     * @param array<string, list<string>|string>|Metadata $metadata
     */
    public function headerUnary(
        StringValue $request,
        array|Metadata $metadata = [],
    ): UnaryCall {
        return $this->_simpleRequest(
            '/tenancy.grpc.testing.TenancyService/HeaderUnary',
            $request,
            [StringValue::class, 'decode'],
            $metadata,
        );
    }

    /**
     * Start the landlord-role unary call.
     */
    public function landlordUnary(StringValue $request): UnaryCall
    {
        return $this->_simpleRequest(
            '/tenancy.grpc.testing.TenancyService/LandlordUnary',
            $request,
            [StringValue::class, 'decode'],
        );
    }

    /**
     * Start the header-role server stream.
     *
     * @param array<string, list<string>|string>|Metadata $metadata
     * @param array<string, mixed> $options
     */
    public function headerStream(
        StringValue $request,
        array|Metadata $metadata = [],
        array $options = [],
    ): ServerStreamingCall {
        return $this->_serverStreamRequest(
            '/tenancy.grpc.testing.TenancyService/HeaderStream',
            $request,
            [StringValue::class, 'decode'],
            $metadata,
            $options,
        );
    }
}

class TenancyGrpcPlainClient extends BaseClient
{
    /**
     * Start the token-role unary call.
     *
     * @param array<string, list<string>|string>|Metadata $metadata
     */
    public function tokenUnary(
        StringValue $request,
        array|Metadata $metadata = [],
    ): UnaryCall {
        return $this->_simpleRequest(
            '/tenancy.grpc.testing.TenancyService/TokenUnary',
            $request,
            [StringValue::class, 'decode'],
            $metadata,
        );
    }

    /**
     * Start the landlord-role unary call.
     */
    public function landlordUnary(StringValue $request): UnaryCall
    {
        return $this->_simpleRequest(
            '/tenancy.grpc.testing.TenancyService/LandlordUnary',
            $request,
            [StringValue::class, 'decode'],
        );
    }

    /**
     * Start the unscoped unary call.
     */
    public function plain(StringValue $request): UnaryCall
    {
        return $this->_simpleRequest(
            '/tenancy.grpc.testing.TenancyService/Plain',
            $request,
            [StringValue::class, 'decode'],
        );
    }
}
