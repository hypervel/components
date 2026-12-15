<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Auth\Authenticatable;
use Hypervel\Broadcasting\Broadcasters\Broadcaster;
use Hypervel\Broadcasting\BroadcastManager;
use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\PresenceChannel;
use Hypervel\Broadcasting\PrivateChannel;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Broadcasting\GlobalChannel;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function base64_encode;
use function json_decode;
use function str_repeat;
use function ucfirst;

class TenantBroadcastingTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.key' => 'base64:' . base64_encode(str_repeat('b', 32)),
            'broadcasting.default' => 'redis',
            'auth.providers.users.model' => TenantBroadcastingAuthUser::class,
            'tenancy.surfaces.central' => ['central.test', 'localhost'],
            'tenancy.roles.members' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    protected function setUpInCoroutine(): void
    {
        Schema::create('broadcast_test_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->timestamps();
        });
    }

    /**
     * Assert every outgoing channel shape carries the current tenant key.
     */
    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testProviderPrefixesEveryOutgoingChannelShape(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertSame(
            [
                "t1.{$tenant->id}.orders.5",
                "private-t1.{$tenant->id}.orders.5",
                "presence-t1.{$tenant->id}.team.5",
                "private-encrypted-t1.{$tenant->id}.secrets.5",
            ],
            $this->broadcaster()->formatOutgoing([
                new Channel('orders.5'),
                new PrivateChannel('orders.5'),
                new PresenceChannel('team.5'),
                'private-encrypted-secrets.5',
            ]),
        );
    }

    /**
     * Assert explicit global channels and tenantless broadcasts stay unprefixed.
     */
    public function testGlobalAndTenantlessChannelsRemainUnprefixed(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);

        $this->assertSame(
            [
                'private-system.status',
                "private-t1.{$tenant->id}.orders.5",
            ],
            $this->broadcaster()->formatOutgoing([
                new GlobalChannel(new PrivateChannel('system.status')),
                new PrivateChannel('orders.5'),
            ]),
        );

        $tenancy->forgetTenant();

        $this->assertSame(
            ['orders.5', 'private-orders.5'],
            $this->broadcaster()->formatOutgoing([
                new Channel('orders.5'),
                new PrivateChannel('orders.5'),
            ]),
        );
    }

    /**
     * Assert query bypass never removes tenant identity from a channel.
     */
    public function testBypassDoesNotRemoveTheTenantPrefix(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);

        $channels = $tenancy->withoutTenantScope(
            fn (): array => $this->broadcaster()
                ->formatOutgoing(['orders.5']),
        );

        $this->assertSame(
            ["t1.{$tenant->id}.orders.5"],
            $channels,
        );
    }

    /**
     * Assert queued broadcasts format channels after tenant restoration.
     */
    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testQueuedBroadcastUsesTheRestoredTenantPrefix(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        CapturingTenantBroadcaster::$channels = [];

        $this->app->make('config')->set([
            'broadcasting.default' => 'tenant-capture',
            'broadcasting.connections.tenant-capture' => [
                'driver' => 'tenant-capture',
            ],
        ]);

        $manager = $this->app->make(BroadcastManager::class);
        $manager->extend(
            'tenant-capture',
            static fn (
                Container $container,
                array $config,
            ): CapturingTenantBroadcaster => new CapturingTenantBroadcaster(
                $container,
            ),
        );
        $manager->queue(new TenantQueuedBroadcast);

        $this->assertSame(
            [["private-t1.{$tenant->id}.orders.5"]],
            CapturingTenantBroadcaster::$channels,
        );
    }

    /**
     * Assert standard Broadcast::channel() registration is tenant-scoped by default and preserves guards and model binding.
     */
    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testTenantChannelAuthorizesThroughItsCanonicalPattern(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $user = new TenantBroadcastingUser;
        $boundOrder = null;

        Broadcast::channel(
            'orders.{order}',
            function (
                TenantBroadcastingUser $authenticatedUser,
                TenantBroadcastingOrder $order,
            ) use ($user, &$boundOrder): bool {
                $boundOrder = $order;

                return $authenticatedUser === $user;
            },
            ['guards' => ['members']],
        );

        $request = Double::for(Request::class, override: true)->strict();
        $request->expects('user')
            ->times(1)
            ->with('members')
            ->returns($user);
        $request->expects('user')->never()->with();

        $broadcaster = $this->broadcaster();

        $this->assertTrue(
            $broadcaster->verifyAccess(
                $request->instance(),
                "t1.{$tenant->id}.orders.5",
                guarded: true,
            ),
        );
        $this->assertTrue(
            $broadcaster->getChannels()->has('orders.{order}'),
        );
        $this->assertInstanceOf(
            TenantBroadcastingOrder::class,
            $boundOrder,
        );
        $this->assertSame('5', $boundOrder->boundValue);
    }

    /**
     * Assert tenant and global registrations cannot authorize one another.
     */
    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testTenantAndGlobalRegistrationsRemainDisjoint(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $user = new TenantBroadcastingUser;
        $tenantCalls = 0;
        $globalCalls = 0;

        Broadcast::channel(
            'orders.{order}',
            function () use (&$tenantCalls): bool {
                ++$tenantCalls;

                return true;
            },
        );
        Broadcast::channel(
            'orders.{order}',
            function () use (&$globalCalls): bool {
                ++$globalCalls;

                return true;
            },
            ['global' => true],
        );

        $request = Double::for(Request::class, override: true)->strict();
        $request->expects('user')
            ->times(2)
            ->with()
            ->returns($user);

        $broadcaster = $this->broadcaster();

        $this->assertTrue(
            $broadcaster->verifyAccess(
                $request->instance(),
                "t1.{$tenant->id}.orders.5",
            ),
        );
        $this->assertSame(1, $tenantCalls);
        $this->assertSame(0, $globalCalls);

        $this->assertTrue(
            $broadcaster->verifyAccess($request->instance(), 'orders.5'),
        );
        $this->assertSame(1, $tenantCalls);
        $this->assertSame(1, $globalCalls);
    }

    public function testHasBroadcastChannelClassStringsAndInstancesFollowDefaultAndGlobalScopes(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $user = new TenantBroadcastingUser;

        Broadcast::channel(
            TenantBroadcastModel::class,
            static fn (TenantBroadcastingUser $authenticated, string $id): bool => $authenticated === $user && $id === '5',
        );
        Broadcast::channel(
            new TenantBroadcastModel,
            static fn (TenantBroadcastingUser $authenticated, string $id): bool => $authenticated === $user && $id === '9',
            ['global' => true],
        );

        $request = Double::for(Request::class, override: true)->strict();
        $request->expects('user')->times(2)->with()->returns($user);

        $broadcaster = $this->broadcaster();

        $this->assertTrue($broadcaster->verifyAccess($request->instance(), "t1.{$tenant->id}.broadcast-orders.5", guarded: true));
        $this->assertTrue($broadcaster->verifyAccess($request->instance(), 'broadcast-orders.9', guarded: true));

        $deniedRequest = Double::for(Request::class, override: true)->strict();
        $deniedRequest->expects('user')->times(1)->with()->returns($user);
        $this->assertThrows(
            static fn () => $broadcaster->verifyAccess($deniedRequest->instance(), 'broadcast-orders.5', guarded: true),
            AccessDeniedHttpException::class,
        );
    }

    /**
     * Assert malformed, missing, and foreign tenant segments fail before user code.
     */
    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testInvalidTenantSegmentsDenyBeforeGuardOrCallback(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $callbackCalls = 0;

        Broadcast::channel(
            'orders.{order}',
            function () use (&$callbackCalls): bool {
                ++$callbackCalls;

                return true;
            },
            ['guards' => ['members']],
        );

        $cases = [
            ["t1.{$other->id}.orders.5", $tenant],
            ['t1..orders.5', $tenant],
            ["t1.{$tenant->id}", $tenant],
            ["t1.{$tenant->id}.", $tenant],
            ["t1.{$tenant->id}.orders.5", null],
            ['orders.5', $tenant],
            ['orders.5', null],
        ];

        foreach ($cases as [$channel, $currentTenant]) {
            $tenancy->setTenant($currentTenant);
            $request = Double::for(Request::class, override: true)->strict();
            $request->expects('user')->never();

            try {
                $this->broadcaster()->verifyAccess(
                    $request->instance(),
                    $channel,
                    guarded: true,
                );
                $this->fail(
                    "Channel [{$channel}] should have been denied.",
                );
            } catch (AccessDeniedHttpException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, $callbackCalls);
    }

    public function testDefaultBroadcastRoutesResolveTenantHostsRejectSuspendedHostsAndAllowCentralHosts(): void
    {
        $acme = $this->tenant('acme');
        $other = $this->tenant('other');
        $suspended = $this->tenant('suspended');
        $this->servingDomain($acme, 'acme.example.test', 'app');
        $this->servingDomain($suspended, 'suspended.example.test', 'app');
        $this->app->make(SuspendTenant::class)->handle($suspended);

        $user = TenantBroadcastingAuthUser::create(['email' => 'alice@example.test']);
        $user->grantTenantAccess($acme);

        Broadcast::routes();
        Broadcast::userRoutes();
        Broadcast::channel('orders.{order}', static fn (TenantBroadcastingAuthUser $authenticated, string $order): bool => $authenticated->id === $user->id && $order === '5');
        Broadcast::channel('team.{team}', static fn (TenantBroadcastingAuthUser $authenticated, string $team): array => ['id' => $authenticated->id, 'team' => $team]);
        Broadcast::channel('status', static fn (TenantBroadcastingAuthUser $authenticated): bool => $authenticated->id === $user->id, ['global' => true]);

        $userAuthRoute = $this->app->make(Router::class)->getRoutes()->match(Request::create('/broadcasting/user-auth', 'POST'));
        $this->assertSame(
            ['web', 'tenancy.resolve-domain:optional', 'tenancy.session', 'tenancy.access:optional'],
            $userAuthRoute->middleware(),
        );

        // Active tenant host authorizes tenant private and presence Echo wire names.
        $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/auth', [
                'channel_name' => "private-t1.{$acme->id}.orders.5",
            ])
            ->assertOk();

        $presence = $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/auth', [
                'channel_name' => "presence-t1.{$acme->id}.team.7",
            ])
            ->assertOk();
        $this->assertSame([
            'channel_data' => [
                'user_id' => $user->id,
                'user_info' => ['id' => $user->id, 'team' => '7'],
            ],
        ], json_decode($presence->getContent(), true, 512, JSON_THROW_ON_ERROR));

        // Foreign tenant channel and tenant-prefixed access to a global-only channel are denied on active tenant host.
        $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/auth', [
                'channel_name' => "private-t1.{$other->id}.orders.5",
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/auth', [
                'channel_name' => "private-t1.{$acme->id}.status",
            ])
            ->assertForbidden();

        // Suspended tenant domain 404s instead of falling through as a central request!
        $this->actingAs($user)
            ->post('http://suspended.example.test/broadcasting/auth', [
                'channel_name' => 'private-status',
            ])
            ->assertNotFound();

        // Localhost and unknown registrable host pass as central and authorize global channels only.
        foreach (['localhost', 'central.test', 'unknown.example.test'] as $host) {
            $this->actingAs($user)
                ->post("http://{$host}/broadcasting/auth", [
                    'channel_name' => 'private-status',
                ])
                ->assertOk();

            $this->actingAs($user)
                ->post("http://{$host}/broadcasting/auth", [
                    'channel_name' => "private-t1.{$acme->id}.orders.5",
                ])
                ->assertForbidden();
        }
    }

    public function testBroadcastRoutesRespectExplicitAttributesAndPathGroupMounts(): void
    {
        $acme = $this->tenant('acme');
        $user = TenantBroadcastingAuthUser::create(['email' => 'bob@example.test']);
        $user->grantTenantAccess($acme);

        $router = $this->app->make(Router::class);

        // Explicit attributes bypass default tenancy middleware.
        Broadcast::routes(['prefix' => 'explicit', 'middleware' => ['web']]);
        $explicitRoute = $router->getRoutes()->match(Request::create('/explicit/broadcasting/auth', 'POST'));
        $this->assertNotContains('tenancy.resolve-domain:optional', $explicitRoute->middleware());

        // Path-group mount preserves path-resolved tenant without being overwritten by optional host resolution.
        $router->prefix('{tenant}')
            ->middleware('tenant.members')
            ->group(static function (): void {
                Broadcast::routes();
            });

        Broadcast::channel('orders.{order}', static fn (TenantBroadcastingAuthUser $authenticated, string $order): bool => $authenticated->id === $user->id && $order === '5');

        $this->actingAs($user)
            ->post('http://central.test/acme/broadcasting/auth', [
                'channel_name' => "private-t1.{$acme->id}.orders.5",
            ])
            ->assertOk();
    }

    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testBroadcastAuthDeniesRevokedMembersAndNonMembersOnDefaultRoutesAndExplicitGuards(): void
    {
        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app');

        $user = TenantBroadcastingAuthUser::create(['email' => 'revoked@example.test']);
        $user->grantTenantAccess($acme);

        Broadcast::routes();
        Broadcast::userRoutes();
        Broadcast::channel('orders.{order}', static fn (): bool => true);

        // Authorized member succeeds and binds the session to acme.
        $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/auth', [
                'channel_name' => "private-t1.{$acme->id}.orders.5",
            ])
            ->assertOk();

        // Revoking the grant immediately denies both /broadcasting/auth and /broadcasting/user-auth
        // even though the session remains active and bound to acme.
        $user->revokeTenantAccess($acme);

        $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/auth', [
                'channel_name' => "private-t1.{$acme->id}.orders.5",
            ])
            ->assertNotFound();

        $userAuthCallbackCalled = false;
        Broadcast::resolveAuthenticatedUserUsing(static function () use (&$userAuthCallbackCalled): array {
            $userAuthCallbackCalled = true;

            return ['id' => '1'];
        });

        $this->actingAs($user)
            ->post('http://acme.example.test/broadcasting/user-auth', [
                'socket_id' => '123.456',
            ])
            ->assertNotFound();
        $this->assertFalse($userAuthCallbackCalled);

        // Broadcaster-level check also enforces tenant membership for channel-specific guards.
        $this->app->make(TenancyManager::class)->setTenant($acme);
        $callbackCalled = false;
        Broadcast::channel(
            'admin.orders.{order}',
            static function () use (&$callbackCalled): bool {
                $callbackCalled = true;

                return true;
            },
            ['guards' => ['admin']],
        );

        $request = Double::for(Request::class, override: true)->strict();
        $request->expects('user')->times(1)->with('admin')->returns($user);

        $this->assertThrows(
            fn () => $this->broadcaster()->verifyAccess($request->instance(), "t1.{$acme->id}.admin.orders.5", guarded: true),
            AccessDeniedHttpException::class,
        );
        $this->assertFalse($callbackCalled);

        // Users lacking HasTenantAccess also fail closed cleanly before model binding or callbacks.
        $nonTenantUserRequest = Double::for(Request::class, override: true)->strict();
        $nonTenantUserRequest->expects('user')->times(1)->with('admin')->returns(new stdClass);

        $this->assertThrows(
            fn () => $this->broadcaster()->verifyAccess($nonTenantUserRequest->instance(), "t1.{$acme->id}.admin.orders.5", guarded: true),
            AccessDeniedHttpException::class,
        );
        $this->assertFalse($callbackCalled);
    }

    /**
     * Return an inspectable broadcaster.
     */
    protected function broadcaster(): InspectableTenantBroadcaster
    {
        return new InspectableTenantBroadcaster($this->app);
    }

    /**
     * Create a tenant fixture.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    protected function servingDomain(Tenant $tenant, string $hostname, string $role): TenantDomain
    {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            static fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->activated()
                ->primary()
                ->type($role)
                ->create(['domain' => $hostname]),
        );
    }
}

class InspectableTenantBroadcaster extends Broadcaster
{
    /**
     * Create an inspectable broadcaster.
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * Authenticate a broadcast request.
     */
    public function auth(Request $request): mixed
    {
        return null;
    }

    /**
     * Return the valid authentication response.
     */
    public function validAuthenticationResponse(
        Request $request,
        mixed $result,
    ): mixed {
        return $result;
    }

    /**
     * Broadcast an event.
     */
    public function broadcast(
        array $channels,
        string $event,
        array $payload = [],
    ): void {
    }

    /**
     * Format outgoing channels for inspection.
     */
    public function formatOutgoing(array $channels): array
    {
        return parent::formatChannels($channels);
    }

    /**
     * Verify channel access for inspection.
     */
    public function verifyAccess(
        Request $request,
        string $channel,
        bool $guarded = false,
    ): mixed {
        return parent::verifyUserCanAccessChannel(
            $request,
            $channel,
            $guarded,
        );
    }
}

class TenantBroadcastingOrder extends Model
{
    public string $boundValue = '';

    /**
     * Resolve the model for a bound channel parameter.
     */
    public function resolveRouteBinding(
        mixed $value,
        ?string $field = null,
    ): ?self {
        $instance = new static;
        $instance->boundValue = (string) $value;

        return $instance;
    }
}

class TenantBroadcastingUser implements HasTenantAccess
{
    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        return true;
    }
}

class CapturingTenantBroadcaster extends InspectableTenantBroadcaster
{
    /**
     * The formatted channels observed by the broadcaster.
     *
     * @var list<list<string>>
     */
    public static array $channels = [];

    /**
     * Capture a broadcast.
     */
    public function broadcast(
        array $channels,
        string $event,
        array $payload = [],
    ): void {
        self::$channels[] = $this->formatOutgoing($channels);
    }
}

class TenantQueuedBroadcast implements ShouldBroadcast
{
    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): Channel
    {
        return new PrivateChannel('orders.5');
    }
}

class TenantBroadcastModel implements HasBroadcastChannel
{
    public function broadcastChannelRoute(): string
    {
        return 'broadcast-orders.{id}';
    }

    public function broadcastChannel(): string
    {
        return 'broadcast-orders.1';
    }
}

class TenantBroadcastingAuthUser extends Model implements AuthenticatableContract, HasTenantAccess
{
    use Authenticatable;
    use HasTenantAccessGrants;

    protected ?string $table = 'broadcast_test_users';

    protected array $guarded = [];
}
