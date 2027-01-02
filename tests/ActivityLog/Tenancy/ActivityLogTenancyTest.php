<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Tenancy\ActivityLogTenancyTest;

use Hypervel\ActivityLog\Actions\CleanActivityLogAction;
use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\ActivityLogServiceProvider;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Integrations\Tenancy\TenancyIntegration;
use Hypervel\ActivityLog\Integrations\Tenancy\TenantCleanActivityLogAction;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\CausesActivity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Concerns\HasUlids;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\TransactionCommitting;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Notifications\Notifiable;
use Hypervel\Notifications\Notification;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Tenancy\Fixtures\BootsIsolatedApplications;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use UnitEnum;

use function array_filter;
use function array_values;
use function dirname;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strtolower;
use function touch;
use function trim;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class ActivityLogTenancyTest extends TestCase
{
    use BootsIsolatedApplications;
    use DatabaseMigrations;
    use RunsTenantDataOperations;

    protected ?string $separateDbDir = null;

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        if ($this->overridePackageProviders !== null) {
            return $this->overridePackageProviders;
        }

        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            ActivityLogServiceProvider::class,
        ];
    }

    /**
     * Define the Activity Log tenancy test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.cache.store' => 'array',
        ]);

        if ($this->isolatedEnvironment !== null) {
            ($this->isolatedEnvironment)($app);
        }
    }

    /**
     * Prepare the conditional activity log table and test fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        $this->runActivityLogMigration();

        Schema::create('activity_tenancy_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Remove temporary SQLite files after the database connections close.
     */
    protected function tearDown(): void
    {
        $separateDbDir = $this->separateDbDir;
        $this->separateDbDir = null;

        try {
            parent::tearDown();
        } finally {
            if ($separateDbDir !== null) {
                (new Filesystem)->deleteDirectory($separateDbDir);
            }
        }
    }

    public function testDirectActivityModelEnforcesOwnershipUuidKeysRelationsRouteBindingAndLifecycleGuards(): void
    {
        Schema::create('activity_tenancy_articles', function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->string('name');
            $table->timestamps();
        });

        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $user = ActivityTenancyUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->setTenant($tenantA);
        $articleA = ActivityTenancyArticle::create(['name' => 'Draft A']);
        $loggedA = activity()->performedOn($articleA)->causedBy($user)->log('manual-a');
        $this->assertNotNull($loggedA);
        $this->assertTrue(Str::isUuid((string) $loggedA->getKey(), 7));
        $this->assertSame($tenantA->id, $loggedA->tenant_id);

        $tenancy->setTenant($tenantB);
        $articleB = ActivityTenancyArticle::create(['name' => 'Draft B']);
        $loggedB = activity()->performedOn($articleB)->causedBy($user)->log('manual-b');
        $this->assertNotNull($loggedB);
        $this->assertTrue(Str::isUuid((string) $loggedB->getKey(), 7));
        $this->assertSame($tenantB->id, $loggedB->tenant_id);

        // Scoped queries, relations, and property reads stay isolated per tenant.
        $tenancy->setTenant($tenantA);
        $this->assertEqualsCanonicalizing(['created', 'manual-a'], Activity::query()->pluck('description')->all());
        $this->assertSame($loggedA->id, Activity::find($loggedA->id)?->id);
        $this->assertNull(Activity::find($loggedB->id));
        $this->assertEqualsCanonicalizing(['created', 'manual-a'], $articleA->activitiesAsSubject->pluck('description')->all());
        $this->assertSame(['manual-a'], $user->activitiesAsCauser->pluck('description')->all());

        // Route binding resolves same-tenant UUIDs, rejects foreign tenant UUIDs, and rejects non-UUIDs.
        $this->assertSame($loggedA->id, (new Activity)->resolveRouteBinding($loggedA->id)?->getKey());
        $this->assertNull((new Activity)->resolveRouteBinding($loggedB->id));
        $this->assertThrows(
            static fn () => (new Activity)->resolveRouteBinding('not-a-uuid'),
            ModelNotFoundException::class,
        );

        // Switching tenants on a shared causer requires unloading cached relations before property read.
        $tenancy->setTenant($tenantB);
        $user->unsetRelations();
        $this->assertSame(['manual-b'], $user->activitiesAsCauser->pluck('description')->all());

        // Explicit connection on Activity::on() is preserved.
        config()->set('database.connections.activity_secondary', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $this->assertSame('activity_secondary', Activity::on('activity_secondary')->getModel()->getConnectionName());

        // Direct model writes and deletes respect scope and ownership.
        $tenancy->setTenant($tenantA);
        $direct = new Activity;
        $direct->log_name = 'default';
        $direct->description = 'direct-save';
        $this->assertTrue($direct->save());
        $this->assertTrue(Str::isUuid((string) $direct->id, 7));
        $this->assertSame($tenantA->id, $direct->tenant_id);
        $this->assertSame(1, Activity::query()->whereKey($direct->id)->delete());

        // App beforeLogging callbacks run normally, while tampering with tenant_id fails closed
        // on ordinary, bypassed, and buffered writes.
        LogActivityAction::beforeLogging(static function (ActivityContract $activity): void {
            $activity->description = 'hooked:' . $activity->description;
        });

        try {
            $hooked = activity()->log('ok');
            $this->assertSame('hooked:ok', $hooked?->description);
        } finally {
            LogActivityAction::flushState();
        }

        LogActivityAction::beforeLogging(static function (ActivityContract $activity) use ($tenantB): void {
            $activity->setAttribute('tenant_id', $tenantB->id);
        });

        try {
            $this->assertThrows(
                static fn () => activity()->log('tampered-unbuffered'),
                TenantMismatchException::class,
            );

            $this->assertThrows(
                static fn () => $tenancy->withoutTenantScope(static fn () => activity()->log('tampered-bypassed')),
                TenantMismatchException::class,
            );

            config()->set('activity-log.buffer.enabled', true);
            $this->assertThrows(
                static fn () => activity()->log('tampered-buffered'),
                TenantMismatchException::class,
            );
        } finally {
            config()->set('activity-log.buffer.enabled', false);
            LogActivityAction::flushState();
        }

        // Missing tenant fails closed on reads, direct writes, and inside withoutTenantScope().
        $tenancy->forgetTenant();
        $this->assertThrows(static fn () => Activity::query()->get(), TenantContextMissingException::class);
        $this->assertThrows(static fn () => activity()->log('no-tenant'), TenantContextMissingException::class);
        $this->assertThrows(
            static fn () => $tenancy->withoutTenantScope(static fn () => activity()->log('central-bypass-write')),
            TenantContextMissingException::class,
        );

        // Archived and import-shell tenants allow reads and reject writes.
        $archived = $this->tenant('archived', TenantStatus::Archived);
        $tenancy->setTenant($archived);
        $this->assertSame([], Activity::query()->get()->all());
        $this->assertThrows(static fn () => activity()->log('archived-write'), TenantArchivedException::class);

        $importing = $this->tenant('importing', importShell: true);
        $tenancy->setTenant($importing);
        $this->assertSame([], Activity::query()->get()->all());
        $this->assertThrows(static fn () => activity()->log('import-write'), TenantLifecycleException::class);

        // Operator audit logs run cleanly under forLandlord() and stay isolated from customer tenants.
        $tenancy->forgetTenant();
        $landlordActivity = $tenancy->forLandlord(static fn () => activity()->causedBy($user)->log('operator-audit'));
        $this->assertSame(Tenant::LANDLORD_KEY, $landlordActivity?->tenant_id);
        $this->assertNull($tenancy->tenant());

        $landlordDescriptions = $tenancy->forLandlord(
            static fn (): array => Activity::query()->pluck('description')->all(),
        );
        $this->assertSame(['operator-audit'], $landlordDescriptions);
    }

    public function testCustomActivitySubclassesAndInvalidModelConfiguration(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        // Subclass without TenantScoped inherits UUIDv7, TenantScope, TenantEloquentBuilder, and TenantScopedObserver.
        $tenancy->setTenant($tenantA);
        $custom = CustomTenantActivity::create(['log_name' => 'default', 'description' => 'subclass-a']);
        $this->assertTrue(Str::isUuid((string) $custom->id, 7));
        $this->assertSame($tenantA->id, $custom->tenant_id);

        $tenancy->setTenant($tenantB);
        $this->assertNull(CustomTenantActivity::find($custom->id));
        $custom->description = 'cross-tenant-mutation';
        $this->assertThrows(static fn (): bool => $custom->save(), TenantMismatchException::class);

        // Subclass that explicitly uses TenantScoped gets UUIDv7 without duplicate hooks.
        $tenancy->setTenant($tenantA);
        $explicitScoped = ExplicitScopedTenantActivity::create(['log_name' => 'default', 'description' => 'explicit-scoped']);
        $this->assertTrue(Str::isUuid((string) $explicitScoped->id, 7));
        $this->assertSame($tenantA->id, $explicitScoped->tenant_id);

        // Subclass with HasUlids or explicit string key preserves its own key strategy.
        $ulidModel = new UlidTenantActivity;
        $this->assertTrue(Str::isUlid((string) $ulidModel->newUniqueId()));

        $customKey = CustomKeyTenantActivity::create([
            'id' => 'custom-key-001',
            'log_name' => 'default',
            'description' => 'custom-key',
        ]);
        $this->assertSame('custom-key-001', $customKey->id);
        $this->assertSame($tenantA->id, $customKey->tenant_id);

        // Tenant-owned subclasses explicitly declaring an integer primary key keep incrementing integer inserts.
        Schema::create('integer_tenant_activities', function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->timestamps();
        });

        foreach ([
            'property-key-type' => PropertyKeyTypeIntegerTenantActivity::class,
            'property-incrementing' => PropertyIncrementingIntegerTenantActivity::class,
        ] as $description => $activityClass) {
            $integerActivity = $activityClass::create([
                'log_name' => 'default',
                'description' => $description,
            ]);
            $this->assertFalse($integerActivity->usesUniqueIds());
            $this->assertTrue($integerActivity->getIncrementing());
            $this->assertSame('int', $integerActivity->getKeyType());
            $this->assertIsInt($integerActivity->id);
            $this->assertSame($tenantA->id, $integerActivity->tenant_id);
        }

        // Subclass targeting an explicitly declared global table keeps auto-incrementing int keys and global access.
        Schema::create('global_custom_activities', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->timestamps();
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal('test-global', 'global_custom_activities');
        $tenancy->forgetTenant();

        $globalRecord = GlobalCustomTableActivity::create(['log_name' => 'default', 'description' => 'global-row']);
        $this->assertIsInt($globalRecord->id);
        $this->assertTrue($globalRecord->getIncrementing());
        $this->assertSame(['global-row'], GlobalCustomTableActivity::query()->pluck('description')->all());

        // Subclass declaring a custom Eloquent builder that does not extend TenantEloquentBuilder is rejected.
        $tenancy->setTenant($tenantA);
        $this->assertThrows(
            static fn () => InvalidBuilderTenantActivity::query(),
            MisconfigurationException::class,
            InvalidCustomActivityBuilder::class,
        );

        // Non-Activity ActivityContract model on a non-global table without TenantScoped fails boot validation.
        $this->assertThrows(
            fn () => $this->withIsolatedApplication(
                configure: static function (Application $app): void {
                    $app->make('config')->set('activity-log.activity_model', UnscopedStandaloneActivity::class);
                },
            ),
            MisconfigurationException::class,
            UnscopedStandaloneActivity::class,
        );
    }

    #[DefineEnvironment('configureGlobalActivityLogViaConfig')]
    public function testGlobalActivityLogOptOutRetainsStockIntegerKeysAndStockCleanAction(): void
    {
        $this->assertFalse(Schema::hasColumn('activity_log', 'tenant_id'));
        $this->assertTrue((new Activity)->getIncrementing());
        $this->assertSame('int', (new Activity)->getKeyType());
        $this->assertSame(CleanActivityLogAction::class, $this->app->make(ActivityLogConfiguration::class)->cleanActivityLogAction()::class);

        $logged = activity()->log('central-global-event');
        $this->assertNotNull($logged);
        $this->assertIsInt($logged->id);
        $this->assertSame(['central-global-event'], Activity::query()->pluck('description')->all());

        // Both boot() and booted() registerGlobal() opt-outs keep full global behavior even after earlier key reads.
        foreach ([
            [
                EarlyActivityObserverProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                ActivityLogServiceProvider::class,
                LateGlobalActivityRegistrarProvider::class,
            ],
            [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                ActivityLogServiceProvider::class,
                LateBootedGlobalActivityRegistrarProvider::class,
            ],
        ] as $providers) {
            $this->withIsolatedApplication(
                providers: $providers,
                configure: static function (Application $app): void {
                    $app->make('config')->set('database.default', 'testing');
                    $app->make('config')->set('tenancy.schema.global_tables', []);
                },
                callback: function (Application $isolatedApp): void {
                    $this->runActivityLogMigration();

                    $this->assertFalse(Schema::hasColumn('activity_log', 'tenant_id'));
                    $this->assertTrue((new Activity)->getIncrementing());
                    $this->assertSame('int', (new Activity)->getKeyType());
                    $this->assertSame(
                        CleanActivityLogAction::class,
                        $isolatedApp->make(ActivityLogConfiguration::class)->cleanActivityLogAction()::class,
                    );

                    $logged = activity()->log('late-global-write');
                    $this->assertNotNull($logged);
                    $this->assertIsInt($logged->id);

                    $direct = new Activity;
                    $direct->log_name = 'default';
                    $direct->description = 'late-direct-global';
                    $this->assertTrue($direct->save());
                    $this->assertIsInt($direct->id);

                    $this->assertSame(
                        ['late-global-write', 'late-direct-global'],
                        Activity::query()->orderBy('id')->pluck('description')->all(),
                    );
                },
            );
        }
    }

    public function testBufferedTenantActivityIsSavedBeforeImportSetupReturns(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $shell = Tenant::create(['name' => 'Import', 'status' => TenantStatus::Provisioning]);
        $hash = str_repeat('a', 32);
        $shell->withLifecycleMutation(static fn () => $shell->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['skipped_rows' => []],
        ])->save());

        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->withImportFinalization($shell, $hash, function () use ($shell): void {
            $entry = activity()->log('setup');
            $this->assertSame($shell->id, Activity::findOrFail($entry->id)->tenant_id);
        });
        $this->app->make(ActivityBuffer::class)->flush();
    }

    public function testBufferedMultiOwnerFlushRollbackRestorationAndPurgeFence(): void
    {
        config()->set([
            'activity-log.buffer.enabled' => true,
            'activity-log.buffer.batch_size' => 10,
        ]);

        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $archived = $this->tenant('archived', TenantStatus::Archived);
        $tenancy = $this->app->make(TenancyManager::class);
        $buffer = $this->app->make(ActivityBuffer::class);

        // Direct ActivityBuffer::add() rejects missing tenant, archived tenant, and foreign-stamped tenant_id.
        $this->assertThrows(
            static fn () => $buffer->add((new Activity)->forceFill(['log_name' => 'default', 'description' => 'missing'])),
            TenantContextMissingException::class,
        );

        $tenancy->setTenant($archived);
        $this->assertThrows(
            static fn () => $buffer->add((new Activity)->forceFill(['log_name' => 'default', 'description' => 'archived'])),
            TenantArchivedException::class,
        );

        $tenancy->setTenant($tenantA);
        $this->assertThrows(
            static fn () => $buffer->add((new Activity)->forceFill([
                'log_name' => 'default',
                'description' => 'foreign',
                'tenant_id' => $tenantB->id,
            ])),
            TenantMismatchException::class,
        );

        // Record A -> B -> A -> landlord, then flush from central context.
        $firstA = activity()->log('a-1');
        $tenancy->setTenant($tenantB);
        $firstB = activity()->log('b-1');
        $tenancy->setTenant($tenantA);
        $secondA = activity()->log('a-2');
        $tenancy->forgetTenant();
        $landlord = $tenancy->forLandlord(static fn () => activity()->log('landlord-1'));

        $this->assertTrue(Str::isUuid((string) $firstA?->id, 7));
        $this->assertSame($tenantA->id, $firstA?->tenant_id);
        $this->assertSame($tenantB->id, $firstB?->tenant_id);
        $this->assertSame($tenantA->id, $secondA?->tenant_id);
        $this->assertSame(Tenant::LANDLORD_KEY, $landlord?->tenant_id);

        // Transaction rollback discards staged activities without persisting them.
        $tenancy->setTenant($tenantA);
        DB::beginTransaction();
        activity()->log('rolled-back');
        DB::rollBack();
        $tenancy->forgetTenant();

        // Without RLS, compatible multi-owner rows flush in one transaction and one bulk INSERT.
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $buffer->flush();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $insertQueries = array_values(array_filter(
            $queries,
            static fn (array $entry): bool => str_starts_with(strtolower(trim($entry['query'])), 'insert into'),
        ));
        $this->assertCount(1, $insertQueries);
        $this->assertNull($tenancy->tenant());
        $this->assertFalse($tenancy->isBypassed());

        $tenancy->setTenant($tenantA);
        $this->assertSame(['a-1', 'a-2'], Activity::query()->orderBy('id')->pluck('description')->all());
        $tenancy->setTenant($tenantB);
        $this->assertSame(['b-1'], Activity::query()->pluck('description')->all());
        $tenancy->forgetTenant();
        $this->assertSame(
            ['landlord-1'],
            $tenancy->forLandlord(static fn (): array => Activity::query()->pluck('description')->all()),
        );

        // Deferred batch rejects atomically if an owner is purge-fenced before flush (neither A nor B persists).
        $tenancy->setTenant($tenantA);
        activity()->log('fenced-a');
        $tenancy->setTenant($tenantB);
        activity()->log('fenced-b');
        $tenancy->forgetTenant();

        DB::table('tenants')->where('id', $tenantA->id)->update([
            'purge_started_at' => CarbonImmutable::now(),
        ]);

        $this->assertThrows(
            static fn () => $buffer->flush(),
            TenantArchivedException::class,
        );

        $this->assertSame(4, DB::table('activity_log')->count());
    }

    #[DefineEnvironment('configureCoLocatedWriteRoleModel')]
    public function testCoLocatedExplicitWriteConnectionRunsOwnerLockInsideInsertTransaction(): void
    {
        DB::connection('tenancy_write_role')->statement('PRAGMA journal_mode = WAL');

        config()->set([
            'activity-log.buffer.enabled' => true,
            'activity-log.buffer.batch_size' => 10,
        ]);

        $tenant = $this->tenant('write-role');
        $tenancy = $this->app->make(TenancyManager::class);
        $buffer = $this->app->make(ActivityBuffer::class);

        $tenancy->setTenant($tenant);
        activity()->log('write-role-event');
        $tenancy->forgetTenant();

        $lockQueries = [];
        $insertQueries = [];

        DB::listen(static function (QueryExecuted $query) use (&$lockQueries, &$insertQueries): void {
            $sql = strtolower(trim($query->sql));

            if (str_contains($sql, 'from "tenants"')) {
                $lockQueries[] = [
                    'connection' => $query->connection,
                    'writable_name' => $query->connection->getWritableName(),
                    'transaction_level' => $query->connection->transactionLevel(),
                ];
            }

            if (str_starts_with($sql, 'insert into "activity_log"')) {
                $insertQueries[] = [
                    'connection' => $query->connection,
                    'writable_name' => $query->connection->getWritableName(),
                    'transaction_level' => $query->connection->transactionLevel(),
                ];
            }
        });

        $buffer->flush();

        $this->assertCount(1, $lockQueries);
        $this->assertCount(1, $insertQueries);
        $this->assertSame($insertQueries[0]['connection'], $lockQueries[0]['connection']);
        $this->assertSame('tenancy_write_role::write', $lockQueries[0]['writable_name']);
        $this->assertSame(1, $lockQueries[0]['transaction_level']);
        $this->assertSame(1, $insertQueries[0]['transaction_level']);
        $this->assertSame(1, DB::connection('tenancy_write_role::write')->table('activity_log')->count());

        $integration = $this->app->make(TenancyIntegration::class);
        $reader = DB::connection('tenancy_read_fallback::read');
        $lockQueries = [];
        $this->assertThrows(
            static fn () => $integration->withinOwnerTransaction($reader, Activity::class, [$tenant->id], static fn () => null),
            InvalidArgumentException::class,
            'tenancy_read_fallback::read',
        );
        $this->assertSame([], $lockQueries);
        $this->assertSame(0, $reader->transactionLevel());

        $databasePath = config()->string('database.connections.tenancy_write_role.database');
        $base = DB::connection('tenancy_read_fallback');
        $externalPdo = new PDO('sqlite:' . $databasePath);
        $externalPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $externalPdo->exec('PRAGMA busy_timeout = 50');

        $integration->withinOwnerTransaction(
            $base,
            Activity::class,
            [$tenant->id],
            function () use ($externalPdo, $tenant): void {
                $statement = $externalPdo->prepare('UPDATE tenants SET name = ? WHERE id = ?');
                $this->assertThrows(
                    static fn () => $statement->execute(['Blocked Before Write', $tenant->id]),
                    PDOException::class,
                    'locked',
                );
            },
        );

        $this->assertCount(1, $lockQueries);
        $this->assertSame($base, $lockQueries[0]['connection']);
        $this->assertSame(1, $lockQueries[0]['transaction_level']);

        $externalPdo->prepare('UPDATE tenants SET name = ? WHERE id = ?')->execute(['After Commit', $tenant->id]);
        unset($externalPdo);
    }

    #[DefineEnvironment('configureSeparateWalActivityModel')]
    public function testSeparateDatabaseSqliteWalLockingAndCentralCleanupCursor(): void
    {
        $tenantDbPath = $this->separateDbDir . '/tenants.sqlite';

        DB::connection('tenancy_wal')->statement('PRAGMA journal_mode = WAL');
        DB::connection('activity_wal')->statement('PRAGMA journal_mode = WAL');

        // On a separate database, activity_log stores tenant_id without a cross-DB FK to tenants.
        Schema::connection('activity_wal')->dropIfExists('activity_log');
        Schema::connection('activity_wal')->create('activity_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject', 'activity_log_subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'activity_log_causer');
            $table->jsonb('attribute_changes')->nullable();
            $table->jsonb('properties')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->string('created_at')->nullable();
            $table->string('updated_at')->nullable();
            $table->index(['tenant_id', 'created_at', 'id']);
        });

        $activeA = $this->tenant('wal-active');
        $archived = $this->tenant('wal-archived', TenantStatus::Archived);
        $importShell = $this->tenant('wal-import', importShell: true);
        $purgeStarted = $this->tenant('wal-purging');
        DB::connection('tenancy_wal')->table('tenants')->where('id', $archived->id)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => CarbonImmutable::now(),
            'purge_eligible_at' => CarbonImmutable::now()->addDay(),
        ]);
        DB::connection('tenancy_wal')->table('tenants')->where('id', $importShell->id)->update([
            'status' => TenantStatus::Provisioning->value,
            'imported_manifest_hash' => str_repeat('b', 64),
        ]);
        DB::connection('tenancy_wal')->table('tenants')->where('id', $purgeStarted->id)->update([
            'purge_started_at' => CarbonImmutable::now(),
        ]);

        // Run under a temporary DB::usingConnection('activity_wal') override to prove the tenant lock
        // stays pinned to configured database.default and blocks concurrent WAL writers until commit.
        $integration = $this->app->make(TenancyIntegration::class);
        $activityConnection = DB::connection('activity_wal');
        $externalPdo = new PDO('sqlite:' . $tenantDbPath);
        $externalPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $externalPdo->exec('PRAGMA busy_timeout = 50');

        $commitObserved = false;
        $commitCheckId = (string) Str::uuid7();

        Event::listen(
            TransactionCommitting::class,
            function (TransactionCommitting $event) use (
                $activityConnection,
                $externalPdo,
                $activeA,
                &$commitObserved,
            ): void {
                if ($commitObserved || $event->connection !== $activityConnection) {
                    return;
                }

                $commitObserved = true;
                $statement = $externalPdo->prepare('UPDATE tenants SET purge_started_at = ? WHERE id = ?');
                $this->assertThrows(
                    static fn () => $statement->execute(['2026-01-01 00:00:00', $activeA->id]),
                    PDOException::class,
                    'locked',
                );
            },
        );

        DB::usingConnection('activity_wal', static function () use ($integration, $activityConnection, $activeA, $commitCheckId): void {
            $integration->withinOwnerTransaction(
                $activityConnection,
                CustomDateFormatActivity::class,
                [$activeA->id],
                static function () use ($activityConnection, $activeA, $commitCheckId): void {
                    $now = CarbonImmutable::now()->format('Y/m/d H:i:s');
                    $activityConnection->table('activity_log')->insert([
                        'id' => $commitCheckId,
                        'tenant_id' => $activeA->id,
                        'log_name' => 'default',
                        'description' => 'wal-commit-lock-check',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                },
            );
        });

        $this->assertTrue($commitObserved, 'Expected TransactionCommitting event on the activity connection.');
        $activityConnection->table('activity_log')->where('id', $commitCheckId)->delete();

        $externalPdo->prepare('UPDATE tenants SET name = ? WHERE id = ?')->execute(['After Commit', $activeA->id]);
        unset($externalPdo);

        // Distinct expired timestamps with a cross-page tie between rows 2 and 3 exercise ascending
        // cursor paging and its key tiebreaker despite CustomDateFormatActivity's newest-first scope.
        $day15 = CarbonImmutable::now()->subDays(15)->format('Y/m/d H:i:s');
        $day14 = CarbonImmutable::now()->subDays(14)->format('Y/m/d H:i:s');
        $day12 = CarbonImmutable::now()->subDays(12)->format('Y/m/d H:i:s');
        $day11 = CarbonImmutable::now()->subDays(11)->format('Y/m/d H:i:s');
        $day10 = CarbonImmutable::now()->subDays(10)->format('Y/m/d H:i:s');
        $freshDate = CarbonImmutable::now()->format('Y/m/d H:i:s');
        $missingOwner = (string) Str::uuid7();

        $rows = [
            ['id' => '01900000-0000-7000-8000-000000000001', 'tenant_id' => $archived->id, 'description' => 'archived-old', 'created_at' => $day15],
            ['id' => '01900000-0000-7000-8000-000000000002', 'tenant_id' => $importShell->id, 'description' => 'import-old', 'created_at' => $day14],
            ['id' => '01900000-0000-7000-8000-000000000003', 'tenant_id' => $activeA->id, 'description' => 'active-old-1', 'created_at' => $day14],
            ['id' => '01900000-0000-7000-8000-000000000004', 'tenant_id' => $purgeStarted->id, 'description' => 'purging-old', 'created_at' => $day12],
            ['id' => '01900000-0000-7000-8000-000000000005', 'tenant_id' => $missingOwner, 'description' => 'missing-old', 'created_at' => $day11],
            ['id' => '01900000-0000-7000-8000-000000000006', 'tenant_id' => Tenant::LANDLORD_KEY, 'description' => 'landlord-old', 'created_at' => $day10],
            ['id' => '01900000-0000-7000-8000-000000000007', 'tenant_id' => $activeA->id, 'description' => 'active-fresh', 'created_at' => $freshDate],
        ];

        foreach ($rows as $row) {
            DB::connection('activity_wal')->table('activity_log')->insert([
                'id' => $row['id'],
                'tenant_id' => $row['tenant_id'],
                'log_name' => 'default',
                'description' => $row['description'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['created_at'],
            ]);
        }

        $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])
            ->assertOutputContains('Deleted 2 record(s)')
            ->assertSuccessful();

        $remaining = DB::connection('activity_wal')->table('activity_log')
            ->orderBy('id')
            ->pluck('description')
            ->all();

        $this->assertSame([
            'archived-old',
            'import-old',
            'purging-old',
            'missing-old',
            'active-fresh',
        ], $remaining);

        // Separate-database cleanup rejects an open outer activity transaction so tenant locks cannot release before commit.
        $activityConnection->table('activity_log')->insert([
            'id' => '01900000-0000-7000-8000-000000000008',
            'tenant_id' => $activeA->id,
            'log_name' => 'default',
            'description' => 'outer-tx-expired',
            'created_at' => $day10,
            'updated_at' => $day10,
        ]);

        $activityConnection->beginTransaction();

        try {
            $action = $this->app->make(ActivityLogConfiguration::class)->cleanActivityLogAction();
            $this->assertThrows(
                static fn (): int => $action->executeForMaintenance(7),
                TenancyException::class,
            );
        } finally {
            $activityConnection->rollBack();
        }

        $this->assertTrue(
            $activityConnection->table('activity_log')->where('description', 'outer-tx-expired')->exists(),
        );
    }

    public function testActivityLogCleanEnforcesTenantScopeWriteFreezeCentralEligibilityAndCustomActions(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $archived = $this->tenant('archived', TenantStatus::Archived);
        $importShell = $this->tenant('importing', importShell: true);
        $purgeStarted = $this->tenant('purging');

        DB::table('tenants')->where('id', $archived->id)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => CarbonImmutable::now(),
            'purge_eligible_at' => CarbonImmutable::now()->addDay(),
        ]);
        DB::table('tenants')->where('id', $importShell->id)->update([
            'status' => TenantStatus::Provisioning->value,
            'imported_manifest_hash' => str_repeat('c', 64),
        ]);
        DB::table('tenants')->where('id', $purgeStarted->id)->update([
            'purge_started_at' => CarbonImmutable::now(),
        ]);

        $tenancy = $this->app->make(TenancyManager::class);
        $old = CarbonImmutable::now()->subDays(10);
        $fresh = CarbonImmutable::now();

        $insert = static function (string $tenantId, string $description, CarbonImmutable $createdAt): void {
            DB::table('activity_log')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenantId,
                'log_name' => 'default',
                'description' => $description,
                'created_at' => $createdAt->format('Y-m-d H:i:s'),
                'updated_at' => $createdAt->format('Y-m-d H:i:s'),
            ]);
        };

        $insert($tenantA->id, 'a-old', $old);
        $insert($tenantA->id, 'a-fresh', $fresh);
        $insert($tenantB->id, 'b-old', $old);
        $insert($archived->id, 'archived-old', $old);
        $insert($importShell->id, 'import-old', $old);
        $insert($purgeStarted->id, 'purging-old', $old);
        $insert(Tenant::LANDLORD_KEY, 'landlord-old', $old);

        // Direct programmatic execute() with no tenant fails closed (never gains global authority).
        $action = $this->app->make(ActivityLogConfiguration::class)->cleanActivityLogAction();
        $this->assertInstanceOf(TenantCleanActivityLogAction::class, $action);
        $this->assertThrows(
            static fn (): int => $action->execute(7),
            TenantContextMissingException::class,
        );

        // Archived and import-shell tenants fail closed even with zero expired rows.
        $emptyArchived = $this->tenant('empty-archived', TenantStatus::Archived);
        $tenancy->setTenant($emptyArchived);
        $this->assertThrows(
            fn () => $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])->exitCode(),
            TenantArchivedException::class,
        );

        $emptyImport = $this->tenant('empty-import', importShell: true);
        $tenancy->setTenant($emptyImport);
        $this->assertThrows(
            fn () => $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])->exitCode(),
            TenantLifecycleException::class,
        );

        // Selected tenant A inside withoutTenantScope() still cleans only tenant A.
        $tenancy->setTenant($tenantA);
        $tenancy->withoutTenantScope(function (): void {
            $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])
                ->assertOutputContains('Deleted 1 record(s)')
                ->assertSuccessful();
        });
        $tenancy->forgetTenant();

        $this->assertSame(
            ['a-fresh', 'archived-old', 'b-old', 'import-old', 'landlord-old', 'purging-old'],
            DB::table('activity_log')->orderBy('description')->pluck('description')->all(),
        );

        // Central activity-log:clean cleans writable owners (active B + landlord) while preserving frozen owners.
        $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])
            ->assertOutputContains('Deleted 2 record(s)')
            ->assertSuccessful();

        $this->assertNull($tenancy->tenant());
        $this->assertFalse($tenancy->isBypassed());
        $this->assertSame(
            ['a-fresh', 'archived-old', 'import-old', 'purging-old'],
            DB::table('activity_log')->orderBy('description')->pluck('description')->all(),
        );

        // Selected-tenant cleanup rejects a stale active snapshot once the tenant is archived in the database.
        $staleSelected = $this->tenant('stale-selected');
        $insert($staleSelected->id, 'stale-selected-old', $old);
        $tenancy->setTenant($staleSelected);
        DB::table('tenants')->where('id', $staleSelected->id)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => CarbonImmutable::now(),
            'purge_eligible_at' => CarbonImmutable::now()->addDay(),
        ]);

        try {
            $this->assertThrows(
                fn () => $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])->exitCode(),
                TenantArchivedException::class,
            );
        } finally {
            $tenancy->forgetTenant();
        }

        $this->assertTrue(DB::table('activity_log')->where('description', 'stale-selected-old')->exists());

        // Central cleanup preserves an owner frozen between page selection and owner locking while cleaning writable peers.
        $frozenMidBatch = $this->tenant('frozen-mid-batch');
        $writablePeer = $this->tenant('writable-peer');
        $insert($frozenMidBatch->id, 'mid-batch-frozen-old', $old);
        $insert($writablePeer->id, 'mid-batch-writable-old', $old);

        $frozeBetweenSelectAndLock = false;
        DB::listen(static function (QueryExecuted $query) use ($frozenMidBatch, &$frozeBetweenSelectAndLock): void {
            if ($frozeBetweenSelectAndLock || ! str_contains($query->sql, '__cursor_tenant_id')) {
                return;
            }

            $frozeBetweenSelectAndLock = true;
            DB::table('tenants')->where('id', $frozenMidBatch->id)->update([
                'status' => TenantStatus::Archived->value,
                'archived_at' => CarbonImmutable::now(),
                'purge_eligible_at' => CarbonImmutable::now()->addDay(),
            ]);
        });

        $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])
            ->assertOutputContains('Deleted 1 record(s)')
            ->assertSuccessful();

        $this->assertTrue($frozeBetweenSelectAndLock);
        $this->assertTrue(DB::table('activity_log')->where('description', 'mid-batch-frozen-old')->exists());
        $this->assertFalse(DB::table('activity_log')->where('description', 'mid-batch-writable-old')->exists());

        // Both custom clean_log config subclasses and explicit container bindings are preserved.
        foreach ([
            static fn (Application $app) => $app->make('config')->set('activity-log.actions.clean_log', RecordingCleanActivityLogAction::class),
            static fn (Application $app) => $app->bind(CleanActivityLogAction::class, RecordingCleanActivityLogAction::class),
        ] as $override) {
            $this->withIsolatedApplication(
                configure: $override,
                callback: function (Application $isolatedApp): void {
                    RecordingCleanActivityLogAction::$calls = 0;
                    $action = $isolatedApp->make(ActivityLogConfiguration::class)->cleanActivityLogAction();
                    $this->assertInstanceOf(RecordingCleanActivityLogAction::class, $action);
                    $action->executeForMaintenance(7);
                    $this->assertSame(1, RecordingCleanActivityLogAction::$calls);
                },
            );
        }
    }

    #[DataProvider('providerOrderProvider')]
    public function testProviderRegistrationOrderAndIndependentApps(array $providers, bool $hasEarlyConsumer): void
    {
        EarlyActivityLogConsumerProvider::$bootQueryRejected = false;

        $this->withIsolatedApplication(
            providers: $providers,
            callback: function (Application $isolatedApp) use ($hasEarlyConsumer): void {
                $this->assertSame($hasEarlyConsumer, EarlyActivityLogConsumerProvider::$bootQueryRejected);
                $this->assertFalse((new Activity)->getIncrementing());
                $this->assertSame('string', (new Activity)->getKeyType());
                $this->assertInstanceOf(
                    TenantCleanActivityLogAction::class,
                    $isolatedApp->make(ActivityLogConfiguration::class)->cleanActivityLogAction(),
                );
            },
        );

        // Independent app without Tenancy keeps stock auto-increment integer Activity and stock clean action.
        $this->withIsolatedApplication(
            providers: [ActivityLogServiceProvider::class],
            callback: function (Application $isolatedApp): void {
                $this->assertTrue((new Activity)->getIncrementing());
                $this->assertSame('int', (new Activity)->getKeyType());
                $this->assertSame(
                    CleanActivityLogAction::class,
                    $isolatedApp->make(ActivityLogConfiguration::class)->cleanActivityLogAction()::class,
                );
            },
        );
    }

    /**
     * Provide both provider orders, including an early ActivityLog consumer before Tenancy boots.
     *
     * @return iterable<string, array{list<class-string>, bool}>
     */
    public static function providerOrderProvider(): iterable
    {
        yield 'activity-log before tenancy with early consumer' => [[
            EarlyActivityLogConsumerProvider::class,
            ActivityLogServiceProvider::class,
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
        ], true];
        yield 'tenancy before activity-log' => [[
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            ActivityLogServiceProvider::class,
        ], false];
    }

    public function testSettledTableOwnershipCacheSkipsRepeatedLookupsAndHonorsInstanceOverridesAndIsolatedApps(): void
    {
        $countingRegistrar = new class($this->app->make('config')) extends TenantTablePolicyRegistrar {
            public int $declaresGlobalCalls = 0;

            public function declaresGlobal(string $table): bool
            {
                ++$this->declaresGlobalCalls;

                return parent::declaresGlobal($table);
            }
        };

        $this->app->instance(TenantTablePolicyRegistrar::class, $countingRegistrar);
        $this->app->forgetInstance(TenancyIntegration::class);
        $this->app->forgetInstance(ActivityLogConfiguration::class);

        $preWarmNonIncrementing = (new Activity)->setIncrementing(false);
        $this->assertFalse($preWarmNonIncrementing->usesUniqueIds());
        $this->assertSame(0, $countingRegistrar->declaresGlobalCalls);

        $first = new Activity(['log_name' => 'default', 'description' => 'one']);
        $second = new Activity(['log_name' => 'default', 'description' => 'two']);

        $this->assertFalse($first->getIncrementing());
        $this->assertSame('string', $first->getKeyType());
        $this->assertSame('one', $first->description);
        $this->assertSame('two', $second->description);
        $this->assertFalse($second->getIncrementing());
        $this->assertSame(1, $countingRegistrar->declaresGlobalCalls);

        $this->assertFalse((new Activity)->setIncrementing(false)->usesUniqueIds());
        $this->assertFalse((new Activity)->setKeyType('string')->usesUniqueIds());

        $countingRegistrar->registerGlobal('test-custom-global', 'custom_global_activities');
        $this->assertTrue((new Activity)->setTable('custom_global_activities')->getIncrementing());
        $this->assertFalse((new Activity)->getIncrementing());

        $this->withIsolatedApplication(
            providers: [ActivityLogServiceProvider::class],
            callback: function (): void {
                $this->assertTrue((new Activity)->getIncrementing());
            },
        );

        $this->assertFalse((new Activity)->getIncrementing());
    }

    #[WithMigration('cache')]
    public function testEndToEndSchemaCheckExportPurgeAndImportWithNotificationsAndActivityLog(): void
    {
        $exportDir = ParallelTesting::tempDir('ActivityLogExport-' . Str::uuid7());
        $files = new Filesystem;
        $files->deleteDirectory($exportDir);
        $files->makeDirectory($exportDir, 0755, true);

        try {
            // Portable archive global morphs use UUID morph keys (Schema::morphUsingUuids()).
            SchemaBuilder::defaultMorphKeyType('uuid');

            Schema::dropIfExists('activity_tenancy_users');
            Schema::create('activity_tenancy_users', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->timestamps();
            });

            // Re-run both real conditional migrations under UUID morph keys.
            $this->runActivityLogMigration();

            Schema::dropIfExists('notifications');
            /** @var Migration $notificationsMigration */
            $notificationsMigration = require dirname(__DIR__, 3)
                . '/src/testbench/hypervel/migrations/notifications/'
                . '0001_01_02_000000_testbench_create_notifications_table.php';
            $notificationsMigration->up();

            // Register global_tables and global_morphs for the shared user table used by notifications & activities.
            config()->set([
                'cache.stores.tenant' => [
                    'driver' => 'tenant',
                    'store' => 'array',
                ],
                'filesystems.disks.tenancy-export' => [
                    'driver' => 'local',
                    'root' => $exportDir,
                ],
                'tenancy.data_operations.lock_store' => 'database',
                'tenancy.export.disk' => 'tenancy-export',
                'tenancy.redis.purge_connections' => [],
                'tenancy.schema.global_tables' => ['users', 'activity_tenancy_users'],
                'tenancy.schema.global_morphs' => [
                    [
                        'table' => 'notifications',
                        'morph' => 'notifiable',
                        'alias' => ActivityTenancyUuidUser::class,
                        'target_table' => 'activity_tenancy_users',
                        'target_key' => 'id',
                    ],
                    [
                        'table' => 'activity_log',
                        'morph' => 'causer',
                        'alias' => ActivityTenancyUuidUser::class,
                        'target_table' => 'activity_tenancy_users',
                        'target_key' => 'id',
                    ],
                ],
            ]);

            $this->artisan('tenancy:schema:check')->assertSuccessful();

            $tenantA = $this->tenant('export-acme');
            $user = ActivityTenancyUuidUser::create(['name' => 'Taylor']);
            $tenancy = $this->app->make(TenancyManager::class);

            $tenancy->setTenant($tenantA);
            $user->notify(new E2eDatabaseNotification('welcome-acme'));
            $customerActivity = activity()->causedBy($user)->log('customer-action');
            $customerNotificationId = $user->notifications()->firstOrFail()->getKey();
            $tenancy->forgetTenant();

            // Record platform-owned landlord notification and purge audit entry outside the customer tenant.
            $tenancy->forLandlord(static function () use ($user, $tenantA): void {
                $user->notify(new E2eDatabaseNotification('platform-audit'));
                activity()->causedBy($user)->withProperties(['purged' => $tenantA->id])->log('purge-initiated');
            });

            // Archive, export, and purge tenant A.
            $this->archiveTenant($tenantA);
            $archivePath = TenantArchivePath::from('exports/slice-10');
            $manifest = $this->exportTenant($tenantA, $archivePath);
            $this->purgeTenant($tenantA);

            // Customer rows are purged, while landlord's notification and purge audit log survive intact.
            $this->assertSame(0, DB::table('notifications')->where('tenant_id', $tenantA->id)->count());
            $this->assertSame(0, DB::table('activity_log')->where('tenant_id', $tenantA->id)->count());
            $this->assertSame(1, DB::table('notifications')->where('tenant_id', Tenant::LANDLORD_KEY)->count());
            $this->assertSame(1, DB::table('activity_log')->where('tenant_id', Tenant::LANDLORD_KEY)->count());

            // Import restores customer notifications and activities cleanly with original UUIDs.
            $this->importTenant($manifest, $archivePath);

            $restoredTenant = Tenant::query()->findOrFail($tenantA->id);
            $tenancy->setTenant($restoredTenant);
            $this->assertSame([$customerNotificationId], $user->notifications()->pluck('id')->all());
            $this->assertSame(['welcome-acme'], $user->notifications()->get()->pluck('data.message')->all());

            $restoredActivity = Activity::query()->firstOrFail();
            $this->assertSame($customerActivity?->id, $restoredActivity->id);
            $this->assertSame('customer-action', $restoredActivity->description);
            $this->assertSame(ActivityTenancyUuidUser::class, $restoredActivity->causer_type);
            $this->assertSame($user->id, $restoredActivity->causer_id);
            $this->assertTrue($restoredActivity->causer?->is($user));
        } finally {
            SchemaBuilder::defaultMorphKeyType('int');
            $files->deleteDirectory($exportDir);
        }
    }

    /**
     * Configure activity_log as global via tenancy.schema.global_tables.
     */
    protected function configureGlobalActivityLogViaConfig(Application $app): void
    {
        $app->make('config')->set('tenancy.schema.global_tables', ['activity_log']);
    }

    /**
     * Configure a co-located file-backed SQLite connection with an explicit ::write Activity model.
     */
    protected function configureCoLocatedWriteRoleModel(Application $app): void
    {
        $this->separateDbDir = ParallelTesting::tempDir('ActivityLogWriteRole-' . Str::uuid7());
        $files = new Filesystem;
        $files->deleteDirectory($this->separateDbDir);
        $files->makeDirectory($this->separateDbDir, 0755, true);

        $databasePath = $this->separateDbDir . '/shared.sqlite';
        touch($databasePath);

        $sharedSqlite = [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'foreign_key_constraints' => true,
            'pool' => [
                'testing_enabled' => true,
                'min_retained_connections' => 0,
                'max_connections' => 2,
                'wait_timeout' => 0.1,
                'heartbeat_interval' => null,
                'idle_check_interval' => null,
            ],
        ];

        $app->make('config')->set([
            'database.connections.tenancy_write_role' => [
                ...$sharedSqlite,
                'read' => [],
                'write' => [],
            ],
            'database.connections.tenancy_read_fallback' => $sharedSqlite,
            'database.default' => 'tenancy_write_role',
            'activity-log.activity_model' => ExplicitWriteRoleActivity::class,
        ]);
    }

    /**
     * Configure two separate SQLite WAL databases and a custom-date-format Activity model.
     */
    protected function configureSeparateWalActivityModel(Application $app): void
    {
        $this->separateDbDir = ParallelTesting::tempDir('ActivityLogSeparateDb-' . Str::uuid7());
        $files = new Filesystem;
        $files->deleteDirectory($this->separateDbDir);
        $files->makeDirectory($this->separateDbDir, 0755, true);

        $tenantDbPath = $this->separateDbDir . '/tenants.sqlite';
        $activityDbPath = $this->separateDbDir . '/activity.sqlite';
        touch($tenantDbPath);
        touch($activityDbPath);

        $app->make('config')->set([
            'database.connections.tenancy_wal' => [
                'driver' => 'sqlite',
                'database' => $tenantDbPath,
                'foreign_key_constraints' => true,
                'busy_timeout' => 50,
            ],
            'database.connections.activity_wal' => [
                'driver' => 'sqlite',
                'database' => $activityDbPath,
                'foreign_key_constraints' => false,
                'busy_timeout' => 50,
            ],
            'database.default' => 'tenancy_wal',
            'activity-log.activity_model' => CustomDateFormatActivity::class,
            'activity-log.clean_batch_size' => 2,
        ]);
    }

    /**
     * Run the publish-only conditional activity_log migration.
     */
    protected function runActivityLogMigration(): void
    {
        Schema::dropIfExists('activity_log');

        /** @var Migration $migration */
        $migration = require dirname(__DIR__, 3)
            . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';
        $migration->up();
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

class ActivityTenancyUser extends Model
{
    use CausesActivity;
    use Notifiable;

    protected ?string $table = 'activity_tenancy_users';

    protected array $fillable = ['name'];
}

class ActivityTenancyUuidUser extends Model
{
    use CausesActivity;
    use HasUuids;
    use Notifiable;

    protected ?string $table = 'activity_tenancy_users';

    protected array $fillable = ['name'];
}

class ActivityTenancyArticle extends Model
{
    use LogsActivity;
    use TenantScoped;

    protected ?string $table = 'activity_tenancy_articles';

    protected array $fillable = ['name'];

    public function getActivityLogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable();
    }
}

class CustomTenantActivity extends Activity
{
}

class ExplicitScopedTenantActivity extends Activity
{
    use TenantScoped;
}

class UlidTenantActivity extends Activity
{
    use HasUlids;
}

class CustomKeyTenantActivity extends Activity
{
    protected string $keyType = 'string';

    public bool $incrementing = false;
}

class GlobalCustomTableActivity extends Activity
{
    protected ?string $table = 'global_custom_activities';
}

class PropertyKeyTypeIntegerTenantActivity extends Activity
{
    protected ?string $table = 'integer_tenant_activities';

    protected string $keyType = 'int';
}

class PropertyIncrementingIntegerTenantActivity extends Activity
{
    protected ?string $table = 'integer_tenant_activities';

    public bool $incrementing = true;
}

class ExplicitWriteRoleActivity extends Activity
{
    protected string|UnitEnum|null $connection = 'tenancy_write_role::write';
}

class CustomDateFormatActivity extends Activity
{
    protected string|UnitEnum|null $connection = 'activity_wal';

    protected ?string $dateFormat = 'Y/m/d H:i:s';

    protected static function booted(): void
    {
        static::addGlobalScope('newest_projection', static function (EloquentBuilder $builder): void {
            $builder->select(['id', 'description'])->orderByDesc('created_at');
        });
    }
}

/**
 * @extends EloquentBuilder<Model>
 */
class InvalidCustomActivityBuilder extends EloquentBuilder
{
}

#[UseEloquentBuilder(InvalidCustomActivityBuilder::class)]
class InvalidBuilderTenantActivity extends Activity
{
}

class UnscopedStandaloneActivity extends Model implements ActivityContract
{
    protected ?string $table = 'activity_log';

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function causer(): MorphTo
    {
        return $this->morphTo();
    }

    public function getProperty(string $propertyName, mixed $defaultValue = null): mixed
    {
        return $defaultValue;
    }
}

class RecordingCleanActivityLogAction extends CleanActivityLogAction
{
    public static int $calls = 0;

    public function execute(int $maxAgeInDays, ?string $logName = null): int
    {
        ++self::$calls;

        return 0;
    }
}

class EarlyActivityLogConsumerProvider extends ServiceProvider
{
    public static bool $bootQueryRejected = false;

    public function register(): void
    {
        $this->app->make(ActivityLogConfiguration::class);
    }

    public function boot(): void
    {
        try {
            Activity::query()->get();
        } catch (TenantContextMissingException) {
            self::$bootQueryRejected = true;
        }
    }
}

class NoopActivityObserver
{
}

class EarlyActivityObserverProvider extends ServiceProvider
{
    public function boot(): void
    {
        Activity::observe(NoopActivityObserver::class);
        (new Activity)->getIncrementing();
    }
}

class LateGlobalActivityRegistrarProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal('test-package', 'activity_log');
    }
}

class LateBootedGlobalActivityRegistrarProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->booted(static function (): void {
            (new Activity)->getIncrementing();
        });

        $this->app->booted(function (): void {
            $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal('late-booted', 'activity_log');
        });
    }
}

class E2eDatabaseNotification extends Notification
{
    public function __construct(protected string $message)
    {
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, string>
     */
    public function toDatabase(object $notifiable): array
    {
        return ['message' => $this->message];
    }
}
