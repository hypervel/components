<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantNotificationTest;

use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Notifications\DatabaseNotification;
use Hypervel\Notifications\Notifiable;
use Hypervel\Notifications\Notification;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantNotification;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Tenancy\Fixtures\BootsIsolatedApplications;
use Hypervel\Tests\Tenancy\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function dirname;
use function glob;
use function str_repeat;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class TenantNotificationTest extends TestCase
{
    use BootsIsolatedApplications;
    use RefreshDatabase;

    /**
     * Get package providers, honoring isolated app overrides.
     */
    protected function getPackageProviders(Application $app): array
    {
        if ($this->overridePackageProviders !== null) {
            return $this->overridePackageProviders;
        }

        return parent::getPackageProviders($app);
    }

    /**
     * Define environment configuration, forwarding isolated app callbacks when active.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->isolatedEnvironment !== null) {
            ($this->isolatedEnvironment)($app);
        }
    }

    /**
     * Prepare notification fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_notification_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $this->runTestbenchNotificationsMigration();
    }

    /**
     * Assert ordinary Notifiable models create, order, read, and mutate database notifications inside their tenant.
     */
    public function testDatabaseNotificationsAreTenantOwnedAndIsolatedOnSharedNotifiable(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);

        $this->travelTo(now()->startOfSecond());

        $tenancy->setTenant($tenantA);
        $user->notify(new TenantDatabaseNotification('first-a'));
        $this->travel(5)->seconds();
        $user->notify(new TenantDatabaseNotification('second-a'));

        $tenancy->setTenant($tenantB);
        $user->notify(new TenantDatabaseNotification('only-b'));

        $tenancy->setTenant($tenantA);
        $notificationsA = $user->notifications()->get();
        $this->assertCount(2, $notificationsA);
        $this->assertContainsOnlyInstancesOf(TenantNotification::class, $notificationsA);
        $this->assertSame(['second-a', 'first-a'], $notificationsA->pluck('data.message')->all());
        $this->assertSame([$tenantA->id, $tenantA->id], $notificationsA->pluck('tenant_id')->all());
        $this->assertTrue(Str::isUuid((string) $notificationsA->first()?->getKey()));

        // Mark one notification read under A and verify read/unread relations + property reads.
        $notificationsA->first()->markAsRead();
        $this->assertSame(['first-a'], $user->unreadNotifications()->get()->pluck('data.message')->all());
        $this->assertSame(['second-a'], $user->readNotifications()->get()->pluck('data.message')->all());
        $this->assertSame(['second-a', 'first-a'], $user->notifications->pluck('data.message')->all());
        $this->assertSame(['first-a'], $user->unreadNotifications->pluck('data.message')->all());
        $this->assertSame(['second-a'], $user->readNotifications->pluck('data.message')->all());

        // Base DatabaseNotification queries route to TenantNotification and stay scoped to the active tenant.
        $this->assertSame(['second-a', 'first-a'], DatabaseNotification::query()->latest()->get()->pluck('data.message')->all());

        $tenancy->setTenant($tenantB);
        // After switching tenants on an already-loaded model, unloading cached relations reads the new tenant's inbox.
        $user->unsetRelations();
        $this->assertSame(['only-b'], $user->notifications->pluck('data.message')->all());
        $this->assertSame(['only-b'], $user->unreadNotifications->pluck('data.message')->all());
        $this->assertSame([], $user->readNotifications->pluck('data.message')->all());

        $idA = $notificationsA->first()->getKey();
        $this->assertNull(DatabaseNotification::find($idA));
        $this->assertSame(['only-b'], DatabaseNotification::query()->get()->pluck('data.message')->all());

        $tenancy->setTenant($tenantA);
        $this->assertSame($idA, DatabaseNotification::find($idA)?->getKey());
    }

    /**
     * Assert DatabaseNotification::newQuery() preserves connection/table overrides and direct saves are guarded.
     */
    public function testDatabaseNotificationQueryRoutingPreservesOverridesAndGuardsDirectSaves(): void
    {
        $tenant = $this->tenant('acme');
        $archived = $this->tenant('archived', TenantStatus::Archived);
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);

        config()->set('database.connections.notifications_secondary', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $onBuilder = DatabaseNotification::on('notifications_secondary');
        $this->assertInstanceOf(TenantNotification::class, $onBuilder->getModel());
        $this->assertSame('notifications_secondary', $onBuilder->getModel()->getConnectionName());

        $customTableBuilder = (new DatabaseNotification)->setTable('custom_notifications')->newQuery();
        $this->assertInstanceOf(TenantNotification::class, $customTableBuilder->getModel());
        $this->assertSame('custom_notifications', $customTableBuilder->getModel()->getTable());

        $makeDirectNotification = static function () use ($user): DatabaseNotification {
            $notification = new DatabaseNotification;
            $notification->id = (string) Str::uuid7();
            $notification->type = TenantDatabaseNotification::class;
            $notification->notifiable_type = $user->getMorphClass();
            $notification->notifiable_id = $user->getKey();
            $notification->data = ['message' => 'direct'];

            return $notification;
        };

        $this->assertThrows(
            static fn (): bool => $makeDirectNotification()->save(),
            TenantContextMissingException::class,
        );

        $tenancy->setTenant($archived);
        $this->assertThrows(
            static fn (): bool => $makeDirectNotification()->save(),
            TenantArchivedException::class,
        );

        $tenancy->setTenant($tenant);
        $saved = $makeDirectNotification();
        $this->assertTrue($saved->save());
        $this->assertSame($tenant->id, $saved->tenant_id);
        $this->assertSame([$saved->id], $user->notifications()->pluck('id')->all());
    }

    /**
     * Assert notification reads and writes fail closed without tenant context and reject read-only tenant lifecycles.
     */
    public function testNotificationReadsAndWritesFailClosedAndEnforceLifecycleWriteFreeze(): void
    {
        $tenant = $this->tenant('acme');
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);

        $this->assertThrows(
            static fn () => $user->notifications()->get(),
            TenantContextMissingException::class,
        );
        $this->assertThrows(
            static fn () => DatabaseNotification::query()->get(),
            TenantContextMissingException::class,
        );
        $this->assertThrows(
            static fn () => $user->notify(new TenantDatabaseNotification('no-tenant')),
            TenantContextMissingException::class,
        );

        $tenancy->setTenant($tenant);
        $user->notify(new TenantDatabaseNotification('before-freeze'));

        // Archived tenant blocks writes while reads stay available.
        $archived = $this->tenant('archived', TenantStatus::Archived);
        $tenancy->setTenant($archived);
        $this->assertSame([], $user->notifications()->get()->all());
        $this->assertThrows(
            static fn () => $user->notify(new TenantDatabaseNotification('blocked-archived')),
            TenantArchivedException::class,
        );

        // Import shell blocks writes while reads stay available.
        $importing = $this->tenant('importing', importShell: true);
        $tenancy->setTenant($importing);
        $this->assertSame([], $user->notifications()->get()->all());
        $this->assertThrows(
            static fn () => $user->notify(new TenantDatabaseNotification('blocked-importing')),
            TenantLifecycleException::class,
        );
    }

    /**
     * Assert platform notifications can be sent and read through forLandlord() outside tenant routes.
     */
    public function testForLandlordSendsAndReadsPlatformNotificationsOutsideTenantRoutes(): void
    {
        $tenant = $this->tenant('acme');
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->setTenant($tenant);
        $user->notify(new TenantDatabaseNotification('tenant-notice'));
        $tenancy->forgetTenant();

        $tenancy->forLandlord(static function () use ($user): void {
            $user->notify(new TenantDatabaseNotification('platform-notice'));
        });

        $this->assertNull($tenancy->tenant());

        $landlordMessages = $tenancy->forLandlord(
            static fn (): array => $user->notifications()->get()->pluck('data.message')->all(),
        );
        $this->assertSame(['platform-notice'], $landlordMessages);
        $this->assertNull($tenancy->tenant());

        $tenancy->setTenant($tenant);
        $this->assertSame(['tenant-notice'], $user->notifications()->get()->pluck('data.message')->all());
    }

    /**
     * Assert queued database notifications preserve tenant and landlord context and non-database channels work centrally.
     */
    #[WithMigration('queue')]
    public function testQueuedNotificationsPreserveContextAndNonDatabaseChannelsWorkCentrally(): void
    {
        $tenant = $this->tenant('acme');
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->setTenant($tenant);
        $user->notify(new QueuedTenantDatabaseNotification('queued-tenant'));
        $tenancy->forgetTenant();

        $tenancy->forLandlord(static function () use ($user): void {
            $user->notify(new QueuedTenantDatabaseNotification('queued-landlord'));
        });

        $this->workDatabaseQueue();
        $this->workDatabaseQueue();

        $this->assertNull($tenancy->tenant());

        $tenancy->setTenant($tenant);
        $this->assertSame(['queued-tenant'], $user->notifications()->get()->pluck('data.message')->all());
        $tenancy->forgetTenant();

        $landlordMessages = $tenancy->forLandlord(
            static fn (): array => $user->notifications()->get()->pluck('data.message')->all(),
        );
        $this->assertSame(['queued-landlord'], $landlordMessages);

        // Non-database channels continue to work centrally without a tenant.
        RecordingNotificationChannel::$delivered = [];
        $user->notify(new CentralCustomChannelNotification('central-ping'));
        $this->assertSame(['central-ping'], RecordingNotificationChannel::$delivered);
    }

    /**
     * Assert an explicit routeNotificationForDatabase() custom global inbox still works centrally.
     */
    public function testExplicitRouteNotificationForDatabaseSupportsCustomGlobalInbox(): void
    {
        Schema::create('custom_global_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->jsonb('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        $user = CustomGlobalInboxUser::create(['name' => 'Global User']);

        $user->notify(new TenantDatabaseNotification('global-inbox'));

        $this->assertSame(
            ['global-inbox'],
            $user->globalNotifications()->get()->pluck('data.message')->all(),
        );
        $this->assertSame(0, DB::table('notifications')->count());
    }

    /**
     * Assert an explicit TenantScoped notification model registered via DatabaseNotification::useModel() is preserved.
     */
    #[DefineEnvironment('configureCustomTenantNotificationModel')]
    public function testExplicitCustomTenantNotificationModelIsPreservedAcrossBoot(): void
    {
        $this->assertSame(CustomTenantDatabaseNotification::class, DatabaseNotification::model());

        $tenant = $this->tenant('acme');
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $user->notify(new TenantDatabaseNotification('custom-model'));

        $loaded = $user->notifications()->get();
        $this->assertCount(1, $loaded);
        $this->assertInstanceOf(CustomTenantDatabaseNotification::class, $loaded->first());
        $this->assertInstanceOf(CustomTenantDatabaseNotification::class, DatabaseNotification::query()->first());

        // DatabaseNotification::destroy() forwards to the configured model's primary key, stays tenant-scoped, and fires delete events.
        Schema::create('custom_key_notifications', static function (Blueprint $table): void {
            $table->uuid('notice_uuid')->primary();
            $table->tenantUuid();
            $table->string('type');
            $table->jsonb('data');
            $table->timestamps();
        });

        try {
            $tenantB = $this->tenant('beta');
            $tenancy = $this->app->make(TenancyManager::class);
            DatabaseNotification::useModel(CustomKeyTenantDatabaseNotification::class);
            $deletedKeys = [];
            CustomKeyTenantDatabaseNotification::deleting(static function (CustomKeyTenantDatabaseNotification $notification) use (&$deletedKeys): void {
                $deletedKeys[] = $notification->notice_uuid;
            });

            $createCustomKey = static function (Tenant $owner, string $message) use ($tenancy): string {
                $id = (string) Str::uuid7();
                $tenancy->forTenant($owner, static function () use ($id, $message): void {
                    CustomKeyTenantDatabaseNotification::create([
                        'notice_uuid' => $id,
                        'type' => TenantDatabaseNotification::class,
                        'data' => ['message' => $message],
                    ]);
                });

                return $id;
            };

            $tenantAId = $createCustomKey($tenant, 'tenant-a');
            $tenantBId = $createCustomKey($tenantB, 'tenant-b');

            // Put tenant B's ID first so processing the second variadic argument is exercised while B remains protected.
            $tenancy->setTenant($tenant);
            $this->assertSame(1, DatabaseNotification::destroy($tenantBId, $tenantAId));
            $this->assertSame([$tenantAId], $deletedKeys);
            $this->assertSame(0, CustomKeyTenantDatabaseNotification::query()->count());

            $tenancy->setTenant($tenantB);
            $this->assertSame([$tenantBId], CustomKeyTenantDatabaseNotification::query()->pluck('notice_uuid')->all());
        } finally {
            CustomKeyTenantDatabaseNotification::flushEventListeners();
            DatabaseNotification::useModel(CustomTenantDatabaseNotification::class);
            Schema::dropIfExists('custom_key_notifications');
        }

        $this->expectException(InvalidArgumentException::class);
        /* @phpstan-ignore argument.type (testing runtime validation for invalid model class) */
        DatabaseNotification::useModel(stdClass::class);
    }

    /**
     * Assert boot validation rejects unscoped models on non-global tables and allows custom global notification tables.
     */
    public function testCustomNotificationModelValidationEnforcesTenantScopedUnlessTableIsGlobal(): void
    {
        $this->assertThrows(
            fn () => $this->withIsolatedApplication(
                configure: static function (): void {
                    DatabaseNotification::useModel(UnscopedDatabaseNotification::class);
                },
            ),
            MisconfigurationException::class,
            UnscopedDatabaseNotification::class,
        );

        // A later booted callback cannot bypass TenantScoped validation via DatabaseNotification::useModel().
        $this->assertThrows(
            fn () => $this->withIsolatedApplication(
                providers: [
                    DomainParserServiceProvider::class,
                    TenancyServiceProvider::class,
                    LateBootedNotificationModelProvider::class,
                ],
            ),
            MisconfigurationException::class,
            UnscopedDatabaseNotification::class,
        );

        $this->withIsolatedApplication(
            configure: static function (Application $app): void {
                $app->make('config')->set('tenancy.schema.global_tables', ['custom_global_notifications']);
                DatabaseNotification::useModel(CustomGlobalDatabaseNotification::class);
            },
            callback: function (): void {
                $this->assertSame(CustomGlobalDatabaseNotification::class, DatabaseNotification::model());
            },
        );
    }

    /**
     * Assert early provider boot reads already route through TenantNotification and fail closed without a tenant.
     */
    public function testEarlyBootNotificationReadsFailClosedWithoutTenant(): void
    {
        EarlyNotificationConsumerProvider::$queryRejected = false;
        EarlyNotificationConsumerProvider::$relationRejected = false;

        $this->withIsolatedApplication(
            providers: [
                EarlyNotificationConsumerProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ],
            callback: function (): void {
                $this->assertTrue(EarlyNotificationConsumerProvider::$queryRejected);
                $this->assertTrue(EarlyNotificationConsumerProvider::$relationRejected);
            },
        );
    }

    /**
     * Assert declaring notifications global via config retains stock model and schema behavior.
     */
    #[DefineEnvironment('configureGlobalNotificationsViaConfig')]
    public function testGlobalNotificationsOptOutViaConfigRetainsStockModelAndSchema(): void
    {
        $this->assertSame(DatabaseNotification::class, DatabaseNotification::model());
        $this->assertFalse(Schema::hasColumn('notifications', 'tenant_id'));
        $this->assertTrue(Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id']));

        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $user->notify(new TenantDatabaseNotification('global-via-config'));

        $loaded = $user->notifications()->get();
        $this->assertCount(1, $loaded);
        $this->assertSame(DatabaseNotification::class, $loaded->first()::class);
        $this->assertSame(['global-via-config'], DatabaseNotification::query()->get()->pluck('data.message')->all());
    }

    /**
     * Assert declaring notifications global via TenantTablePolicyRegistrar::registerGlobal() retains stock model behavior.
     */
    public function testGlobalNotificationsOptOutViaRegistrarRetainsStockModel(): void
    {
        $this->withIsolatedApplication(
            configure: static function (Application $app): void {
                $app->booting(static function (Application $bootingApp): void {
                    $bootingApp->make(TenantTablePolicyRegistrar::class)->registerGlobal('test-package', 'notifications');
                });
            },
            callback: function (): void {
                $this->assertSame(DatabaseNotification::class, DatabaseNotification::model());
            },
        );
    }

    /**
     * Assert DatabaseNotification::model() selection stays isolated between independent Application instances.
     */
    public function testDatabaseNotificationModelSelectionIsIsolatedPerApplicationInstance(): void
    {
        $this->assertSame(TenantNotification::class, DatabaseNotification::model());

        // An independent app without Tenancy defaults to stock DatabaseNotification
        // and accepts its own model selection without affecting the outer app.
        $this->withIsolatedApplication(
            providers: [],
            callback: function (): void {
                $this->assertSame(DatabaseNotification::class, DatabaseNotification::model());

                DatabaseNotification::useModel(CustomTenantDatabaseNotification::class);
                $this->assertSame(CustomTenantDatabaseNotification::class, DatabaseNotification::model());
            },
        );

        $this->assertSame(TenantNotification::class, DatabaseNotification::model());
    }

    /**
     * Assert make:notifications-table honors configured morph key types and creates one tenant-leading composite index.
     */
    #[DataProvider('morphKeyLayoutProvider')]
    public function testMakeNotificationsTableHonorsConfiguredMorphKeyTypes(
        string $morphKeyType,
        string $expectedColumnType,
    ): void {
        config()->set('database.connections.notifications_morph_test', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]);

        SchemaBuilder::defaultMorphKeyType($morphKeyType);
        $previousDefault = config()->string('database.default');
        $generated = [];

        try {
            $this->artisan('make:notifications-table')->assertSuccessful();
            $generated = glob(database_path('migrations/*_create_notifications_table.php')) ?: [];
            $this->assertCount(1, $generated);

            config()->set('database.default', 'notifications_morph_test');
            /** @var Migration $tenantsMigration */
            $tenantsMigration = require dirname(__DIR__, 2) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php';
            $tenantsMigration->up();

            /** @var Migration $notificationsMigration */
            $notificationsMigration = require $generated[0];
            $notificationsMigration->up();

            $schema = Schema::connection('notifications_morph_test');
            $this->assertSame($expectedColumnType, $schema->getColumnType('notifications', 'notifiable_id'));
            $this->assertTrue($schema->hasColumn('notifications', 'tenant_id'));

            $notificationsMigration->down();
            $this->assertFalse($schema->hasTable('notifications'));
        } finally {
            config()->set('database.default', $previousDefault);
            $files = new Filesystem;
            foreach ($generated as $file) {
                $files->delete($file);
            }
        }
    }

    /**
     * Provide morph key layouts and their expected SQLite column type names.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function morphKeyLayoutProvider(): iterable
    {
        yield 'integer' => ['int', 'integer'];
        yield 'uuid' => ['uuid', 'varchar'];
        yield 'ulid' => ['ulid', 'varchar'];
    }

    /**
     * Configure a custom TenantScoped database notification model during environment setup.
     */
    protected function configureCustomTenantNotificationModel(Application $app): void
    {
        DatabaseNotification::useModel(CustomTenantDatabaseNotification::class);
    }

    /**
     * Configure the notifications table as global via tenancy.schema.global_tables.
     */
    protected function configureGlobalNotificationsViaConfig(Application $app): void
    {
        $app->make('config')->set('tenancy.schema.global_tables', ['notifications']);
    }

    /**
     * Run the conditional Testbench notifications migration for the active test layout.
     */
    protected function runTestbenchNotificationsMigration(): void
    {
        Schema::dropIfExists('notifications');

        /** @var Migration $migration */
        $migration = require dirname(__DIR__, 2)
            . '/src/testbench/hypervel/migrations/notifications/'
            . '0001_01_02_000000_testbench_create_notifications_table.php';
        $migration->up();
    }

    /**
     * Process one database-backed queue job.
     */
    protected function workDatabaseQueue(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 1,
            '--memory' => 1024,
        ])->assertExitCode(0);
    }

    /**
     * Create a customer tenant fixture.
     */
    protected function tenant(
        string $slug,
        TenantStatus $status = TenantStatus::Active,
        bool $importShell = false,
    ): Tenant {
        $tenant = Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        if ($status === TenantStatus::Archived) {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = now();
            $tenant->purge_eligible_at = now()->addDay();
            $tenant->syncOriginal();
        } elseif ($importShell) {
            $tenant->status = TenantStatus::Provisioning;
            $tenant->imported_manifest_hash = str_repeat('a', 64);
            $tenant->syncOriginal();
        }

        return $tenant;
    }
}

/**
 * @property int $id
 * @property string $name
 */
class TenantNotificationUser extends Model
{
    use Notifiable;

    protected ?string $table = 'tenant_notification_users';

    protected array $fillable = ['name'];
}

class CustomGlobalInboxUser extends Model
{
    use Notifiable;

    protected ?string $table = 'tenant_notification_users';

    protected array $fillable = ['name'];

    /**
     * Get the user's custom global notifications relation.
     *
     * @return MorphMany<CustomGlobalDatabaseNotification, $this>
     */
    public function globalNotifications(): MorphMany
    {
        return $this->morphMany(CustomGlobalDatabaseNotification::class, 'notifiable')->latest();
    }

    /**
     * Route database notifications to the custom global inbox.
     *
     * @return MorphMany<CustomGlobalDatabaseNotification, $this>
     */
    public function routeNotificationForDatabase(): MorphMany
    {
        return $this->globalNotifications();
    }
}

class CustomTenantDatabaseNotification extends DatabaseNotification
{
    use TenantScoped;
}

class CustomGlobalDatabaseNotification extends DatabaseNotification
{
    protected ?string $table = 'custom_global_notifications';
}

class UnscopedDatabaseNotification extends DatabaseNotification
{
}

class TenantDatabaseNotification extends Notification
{
    public function __construct(protected string $message)
    {
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the database representation of the notification.
     *
     * @return array<string, string>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'message' => $this->message,
        ];
    }
}

class QueuedTenantDatabaseNotification extends TenantDatabaseNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(string $message)
    {
        parent::__construct($message);

        $this->onConnection('database');
    }
}

class CentralCustomChannelNotification extends Notification
{
    public function __construct(public string $message)
    {
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [RecordingNotificationChannel::class];
    }
}

class RecordingNotificationChannel
{
    /**
     * @var list<string>
     */
    public static array $delivered = [];

    /**
     * Record the delivered notification message.
     */
    public function send(object $notifiable, CentralCustomChannelNotification $notification): void
    {
        self::$delivered[] = $notification->message;
    }
}

class EarlyNotificationConsumerProvider extends ServiceProvider
{
    public static bool $queryRejected = false;

    public static bool $relationRejected = false;

    public function boot(): void
    {
        try {
            DatabaseNotification::query()->get();
        } catch (TenantContextMissingException) {
            self::$queryRejected = true;
        }

        try {
            (new TenantNotificationUser)->forceFill(['id' => 1])->notifications()->get();
        } catch (TenantContextMissingException) {
            self::$relationRejected = true;
        }
    }
}

class CustomKeyTenantDatabaseNotification extends DatabaseNotification
{
    use TenantScoped;

    protected ?string $table = 'custom_key_notifications';

    protected ?string $primaryKey = 'notice_uuid';
}

class LateBootedNotificationModelProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->booted(static function (): void {
            DatabaseNotification::useModel(UnscopedDatabaseNotification::class);
        });
    }
}
