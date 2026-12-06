<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Broadcasting\Broadcasters\Broadcaster;
use Hypervel\Broadcasting\BroadcastManager;
use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\PresenceChannel;
use Hypervel\Broadcasting\PrivateChannel;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Broadcasting\GlobalChannel;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function ucfirst;

class TenantBroadcastingTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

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
     * Assert tenant channel registration preserves guards and model binding.
     */
    #[Group('tenancy-security-invariant-channel-authorization')]
    public function testTenantChannelAuthorizesThroughItsCanonicalPattern(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $user = new TenantBroadcastingUser;
        $boundOrder = null;

        tenant_channel(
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
            ->times(2)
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
            $broadcaster->getChannels()->has('t1.orders.{order}'),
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

        tenant_channel(
            'orders.{order}',
            function () use (&$tenantCalls): bool {
                ++$tenantCalls;

                return true;
            },
        );
        global_channel(
            'orders.{order}',
            function () use (&$globalCalls): bool {
                ++$globalCalls;

                return true;
            },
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

        tenant_channel(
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

class TenantBroadcastingUser
{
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
