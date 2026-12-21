<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\ClientPooledFilesystem;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Sentry\Features\Storage\SentryCloudFilesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Testbench\Attributes\WithConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

use function array_column;

#[WithConfig('database.default', 'testing')]
class DataOperationPreflightTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected Tenant $tenant;

    public function testPinsParticipantKeysAsStringsInLexicalOrder(): void
    {
        foreach (['2', '12'] as $key) {
            $participant = Double::for(TenantArchiveParticipant::class)->strict();
            $participant->allows('key')->returns($key);
            $participant->allows('version')->returns(1);
            $this->app->instance("audit.{$key}", $participant);
            $this->app->tag("audit.{$key}", TenantArchiveParticipant::TAG);
        }

        $this->assertSame([
            ['key' => '12', 'version' => 1],
            ['key' => '2', 'version' => 1],
        ], DataOperationPreflight::participantVersions($this->preflight()->archiveParticipants()));
    }

    #[TestWith(['audit', 1], 'duplicate key')]
    #[TestWith([' ', 1], 'empty key')]
    #[TestWith(['history', 0], 'invalid version')]
    public function testRejectsAmbiguousDatasetRegistration(string $key, int $version): void
    {
        $first = Double::for(TenantArchiveParticipant::class)->strict();
        $first->allows('key')->returns('audit');
        $first->allows('version')->returns(1);
        $second = Double::for(TenantArchiveParticipant::class)->strict();
        $second->allows('key')->returns($key);
        $second->allows('version')->returns($version);
        $this->app->instance('first', $first);
        $this->app->instance('second', $second);
        $this->app->tag(['first', 'second'], TenantArchiveParticipant::TAG);

        $this->expectException(MisconfigurationException::class);
        $this->preflight()->archiveParticipants();
    }

    /**
     * Configure a valid data-operation environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'queue.connections.tenancy-test' => [
                'driver' => 'redis',
                'retry_after' => 3900,
            ],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.export.disk' => 'local',
        ]);
    }

    /**
     * Create the target tenant.
     */
    protected function setUpInCoroutine(): void
    {
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Assert valid schema, queue, and export storage pass preflight.
     */
    public function testAcceptsValidDataOperationConfiguration(): void
    {
        $tables = $this->preflight()->validate();
        $name = $this->preflight()->exportDiskName();
        $disk = $this->preflight()->exportDisk($name);

        $this->assertContains('tenants', array_column($tables, 'table'));
        $this->assertSame('local', $name);
        $this->assertInstanceOf(FilesystemAdapter::class, $disk);
    }

    public function testRequiresCommitPositionsOnlyForOptedInSplitConnections(): void
    {
        $preflight = $this->preflight();
        config(['database.connections.testing.read' => []]);
        $this->assertNull($preflight->exportCommitId());

        config(['tenancy.export.use_read_replica' => true, 'database.connections.testing.read' => null]);
        $this->assertNull($preflight->exportCommitId());

        config(['database.connections.testing.read' => []]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not support retrieving the last commit ID');
        $preflight->exportCommitId();
    }

    /**
     * Assert a captured export disk name survives later configuration changes.
     */
    public function testResolvesTheCapturedExportDiskName(): void
    {
        $preflight = $this->preflight();
        $name = $preflight->exportDiskName();

        config()->set('tenancy.export.disk', 'missing');

        $this->assertInstanceOf(
            FilesystemAdapter::class,
            $preflight->exportDisk($name),
        );
    }

    /**
     * Assert every physical path binding field exists on the tenant table.
     */
    public function testRejectsMissingPathBindingField(): void
    {
        config()->set(
            'tenancy.resolvers.path.allowed_binding_fields',
            ['missing_column'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'path binding field [tenants.missing_column] does not exist',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert every physical path binding field has a unique index covering all rows.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRejectsPathBindingWithoutFullUniqueIndex(bool $partialIndex): void
    {
        if ($partialIndex) {
            $table = DB::connection()->getQueryGrammar()->wrapTable('tenants');
            DB::statement("CREATE UNIQUE INDEX partial_binding ON {$table} (name) WHERE name <> ''");
        }

        config()->set(
            'tenancy.resolvers.path.allowed_binding_fields',
            ['name'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'path binding field [tenants.name] must have a non-partial single-column unique index',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert preflight reports a missing tenant root table before path-binding or domain checks.
     */
    #[TestWith(['validate'])]
    #[TestWith(['validateSchema'])]
    #[TestWith(['validateForImport'])]
    #[TestWith(['validateSchemaAndQueue'])]
    public function testReportsMissingTenantRootTableBeforePathBindingOrDomainChecks(string $method): void
    {
        $defaultConnection = config('database.default');
        $database = $this->app->make('db');
        $database->purge('preflight_unmigrated');

        try {
            config()->set([
                'database.default' => 'preflight_unmigrated',
                'database.connections.preflight_unmigrated' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
            ]);

            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage('tenant root table [tenants] does not exist.');

            $this->preflight()->{$method}();
        } finally {
            config()->set('database.default', $defaultConnection);
            $database->purge('preflight_unmigrated');
        }
    }

    /**
     * Assert tenant_domains must keep a non-null tenant_id column.
     */
    public function testRejectsNullableTenantDomainOwnerColumn(): void
    {
        Schema::drop('tenant_domains');
        Schema::create('tenant_domains', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();
            $table->string('platform_domain_key')->nullable();
            $table->string('subdomain')->nullable();
            $table->string('base_domain')->nullable();
            $table->string('registrable_domain');
            $table->string('type');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('tenant ownership column [tenant_domains.tenant_id] must be non-null.');

        $this->preflight()->validate();
    }

    /**
     * Assert live domain rows use configured non-landlord roles.
     */
    #[DataProvider('invalidDomainRoleProvider')]
    public function testRejectsInvalidLiveDomainRole(
        string $role,
        string $message,
    ): void {
        $this->insertDomain(['type' => $role]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->preflight()->validate();
    }

    /**
     * Provide reserved or unconfigured domain roles.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDomainRoleProvider(): iterable
    {
        yield 'landlord' => [
            'landlord',
            'uses the reserved landlord role',
        ];
        yield 'unknown' => [
            'removed',
            'uses unknown role [removed]',
        ];
    }

    /**
     * Assert live platform-domain rows have complete composition facts.
     */
    public function testRejectsPartialLivePlatformDomainComposition(): void
    {
        $this->insertDomain([
            'platform_domain_key' => 'app',
            'subdomain' => 'acme',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'has a partial platform composition',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert live platform-domain keys remain declared in configuration.
     */
    public function testRejectsUnknownLivePlatformDomainKey(): void
    {
        $this->insertDomain([
            'platform_domain_key' => 'removed',
            'subdomain' => 'acme',
            'base_domain' => 'example.com',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'unknown platform key [removed]',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert complete live rows for configured platform keys pass.
     */
    public function testAcceptsConfiguredLivePlatformDomainKey(): void
    {
        config()->set(
            'tenancy.domains.platform_domains.app',
            [
                'base_domain' => 'example.com',
                'role' => 'app',
                'primary' => true,
            ],
        );
        $this->insertDomain([
            'platform_domain_key' => 'app',
            'subdomain' => 'acme',
            'base_domain' => 'old.example.com',
        ]);

        $this->assertNotEmpty($this->preflight()->validate());
    }

    /**
     * Assert platform rows retain the role assigned to their stable key.
     */
    public function testRejectsLivePlatformDomainRoleDrift(): void
    {
        $roles = config()->array('tenancy.roles');
        config()->set([
            'tenancy.roles.portal' => $roles['app'],
            'tenancy.domains.platform_domains.app' => [
                'base_domain' => 'example.com',
                'role' => 'portal',
                'primary' => true,
            ],
        ]);
        $this->insertDomain([
            'platform_domain_key' => 'app',
            'subdomain' => 'acme',
            'base_domain' => 'example.com',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'platform key [app] have role [app] but current config requires [portal]',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert reduced preflight does not interpret existing domain rows.
     */
    public function testSchemaAndQueueValidationSkipsLiveDomainRows(): void
    {
        $this->insertDomain([
            'type' => 'removed-role',
            'platform_domain_key' => 'removed-key',
            'subdomain' => 'acme',
            'base_domain' => 'old.example.com',
        ]);

        $this->assertNotEmpty(
            $this->preflight()->validateSchemaAndQueue(),
        );
    }

    /**
     * Assert archive preflight enforces portability while ownership preflight accepts incrementing keys.
     */
    public function testArchivePreflightEnforcesPortabilitySeparatelyFromOwnershipPreflight(): void
    {
        Schema::create('preflight_incrementing_orders', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
        });

        $this->assertContains('preflight_incrementing_orders', array_column($this->preflight()->validate(), 'table'));
        $this->assertContains('preflight_incrementing_orders', array_column($this->preflight()->validateSchemaAndQueue(), 'table'));
        $this->assertContains('preflight_incrementing_orders', array_column($this->preflight()->validateForPurge(), 'table'));

        foreach (['validateForExport', 'validateForImport'] as $method) {
            try {
                $this->preflight()->{$method}();
                $this->fail("Expected DataOperationPreflight::{$method}() to reject the auto-increment column.");
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString(
                    'auto-increment column [preflight_incrementing_orders.id]',
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * Assert reduced preflight still validates path-binding schema.
     */
    public function testSchemaAndQueueValidationRejectsMissingPathBindingField(): void
    {
        config()->set(
            'tenancy.resolvers.path.allowed_binding_fields',
            ['missing_column'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'path binding field [tenants.missing_column] does not exist',
        );

        $this->preflight()->validateSchemaAndQueue();
    }

    /**
     * Assert reduced preflight still validates the durable queue.
     */
    public function testSchemaAndQueueValidationRejectsNonDurableQueue(): void
    {
        config()->set(
            'queue.connections.tenancy-test',
            ['driver' => 'sync'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must use a durable asynchronous driver',
        );

        $this->preflight()->validateSchemaAndQueue();
    }

    public function testRejectsAnInvalidImportFinalizer(): void
    {
        $this->app->tag(stdClass::class, TenantImportFinalizer::TAG);
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must implement [' . TenantImportFinalizer::class . ']');

        $this->preflight()->importFinalizers();
    }

    /**
     * Assert purge preflight validates every external-state cleaner.
     */
    public function testPurgeValidationIncludesExternalStateCleaners(): void
    {
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate');
        $this->app->instance(TenantExternalStateCleaner::class, $cleaner);
        $this->app->tag(
            TenantExternalStateCleaner::class,
            TenantExternalStateCleaner::TAG,
        );

        $this->assertNotEmpty($this->preflight()->validateForPurge());
    }

    /**
     * Assert cleaner validation follows registration order without short-circuiting.
     */
    public function testValidatesEveryExternalStateCleanerInRegistrationOrder(): void
    {
        $validated = [];
        $first = Double::for(TenantExternalStateCleaner::class)->strict();
        $first->expects('validate')
            ->resolves(static function () use (&$validated): void {
                $validated[] = 'first';
            });
        $second = Double::for(TenantExternalStateCleaner::class)->strict();
        $second->expects('validate')
            ->resolves(static function () use (&$validated): void {
                $validated[] = 'second';
            });
        $this->app->instance('test.first-cleaner', $first);
        $this->app->instance('test.second-cleaner', $second);
        $this->app->tag(
            'test.first-cleaner',
            TenantExternalStateCleaner::TAG,
        );
        $this->app->tag(
            'test.second-cleaner',
            TenantExternalStateCleaner::TAG,
        );

        $this->preflight()->validateExternalStateCleaners();

        $this->assertSame(['first', 'second'], $validated);
    }

    /**
     * Assert schema and queue checks alone do not validate external state.
     */
    public function testSchemaAndQueueValidationDoesNotInspectExternalState(): void
    {
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate')->never();
        $this->app->instance(TenantExternalStateCleaner::class, $cleaner);
        $this->app->tag(
            TenantExternalStateCleaner::class,
            TenantExternalStateCleaner::TAG,
        );

        $this->assertNotEmpty(
            $this->preflight()->validateSchemaAndQueue(),
        );
    }

    /**
     * Assert the cleaner tag rejects services outside its contract.
     */
    public function testRejectsAnInvalidExternalStateCleaner(): void
    {
        $this->app->instance('test.invalid-cleaner', new stdClass);
        $this->app->tag(
            'test.invalid-cleaner',
            TenantExternalStateCleaner::TAG,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must implement [' . TenantExternalStateCleaner::class . ']',
        );

        $this->preflight()->validateExternalStateCleaners();
    }

    /**
     * Assert tenant domains cannot occupy the landlord registrable domain.
     */
    public function testRejectsLandlordRegistrableDomainCollision(): void
    {
        config()->set(
            'tenancy.surfaces.landlord',
            ['admin.control.test'],
        );
        $this->insertDomain([
            'domain' => 'acme.control.test',
            'registrable_domain' => 'control.test',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'overlaps landlord registrable domain [control.test]',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert data operations require a configured durable queue.
     */
    #[DataProvider('invalidQueueDriverProvider')]
    public function testRejectsNonDurableQueueDrivers(string $driver): void
    {
        config()->set(
            'queue.connections.tenancy-test',
            ['driver' => $driver],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must use a durable asynchronous driver',
        );

        $this->preflight()->validate();
    }

    /**
     * Provide queue drivers that cannot host data-operation continuations.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidQueueDriverProvider(): iterable
    {
        yield 'sync' => ['sync'];
        yield 'background' => ['background'];
        yield 'deferred' => ['deferred'];
        yield 'null' => ['null'];
        yield 'failover' => ['failover'];
    }

    /**
     * Assert the selected queue connection exists.
     */
    public function testRejectsMissingQueueConnection(): void
    {
        config()->set(
            'tenancy.data_operations.connection',
            'missing',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'is not configured in queue.connections',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert queue visibility and the operation lease have coherent ordering.
     */
    #[DataProvider('invalidQueueTimingProvider')]
    public function testRejectsInvalidQueueTiming(
        int $visibility,
        int $overlap,
        string $message,
    ): void {
        config()->set(
            'queue.connections.tenancy-test.retry_after',
            $visibility,
        );
        config()->set(
            'tenancy.data_operations.overlap_expire_after',
            $overlap,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->preflight()->validate();
    }

    /**
     * Provide invalid data-operation timing relationships.
     *
     * @return iterable<string, array{int, int, string}>
     */
    public static function invalidQueueTimingProvider(): iterable
    {
        yield 'visibility does not cover timeout' => [
            3600,
            7200,
            'timeout plus the 60-second safety margin',
        ];
        yield 'lease does not cover visibility' => [
            7200,
            7200,
            'must exceed the queue visibility timeout',
        ];
        yield 'lease does not cover backoff' => [
            3900,
            3960,
            'plus maximum backoff [300]',
        ];
    }

    /**
     * Assert duplicate deliveries remain retryable until their mutex expires.
     */
    public function testRejectsAttemptLimitShorterThanDeliveryMutexLifetime(): void
    {
        config()->set('tenancy.data_operations.tries', 2);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must keep a retry available through timeout [3600] plus the 60-second delivery-lock safety margin',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert a retry landing exactly at mutex expiry remains available.
     */
    public function testAcceptsRetryWindowEndingAtDeliveryMutexExpiry(): void
    {
        config()->set([
            'tenancy.data_operations.tries' => 6,
            'tenancy.data_operations.backoff' => [60, 900],
        ]);

        $this->assertNotEmpty($this->preflight()->validate());
    }

    /**
     * Assert SQS requires an explicit visibility-timeout mirror.
     */
    public function testRejectsSqsWithoutVisibilityTimeout(): void
    {
        config()->set([
            'queue.connections.tenancy-test' => [
                'driver' => 'sqs',
            ],
            'tenancy.data_operations.sqs_visibility_timeout' => null,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'sqs_visibility_timeout',
        );

        $this->preflight()->validate();
    }

    /**
     * Assert SQS is accepted with an explicit valid visibility mirror.
     */
    public function testAcceptsSqsWithVisibilityTimeout(): void
    {
        config()->set([
            'queue.connections.tenancy-test' => [
                'driver' => 'sqs',
            ],
            'tenancy.data_operations.sqs_visibility_timeout' => 3900,
        ]);

        $this->assertNotEmpty($this->preflight()->validate());
    }

    /**
     * Assert export requires a Flysystem-backed disk.
     */
    public function testRejectsCustomNonFlysystemExportDisk(): void
    {
        $filesystem = $this->app->make(FilesystemManager::class);
        $filesystem->set(
            'custom-contract',
            Double::for(Filesystem::class)->strict(),
        );
        config()->set(
            'tenancy.export.disk',
            'custom-contract',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be a Flysystem-backed disk');

        $this->preflight()->exportDisk('custom-contract');
    }

    /**
     * Assert a pooled custom disk is refused before export when what it builds is not Flysystem-backed.
     */
    public function testRejectsPooledCustomNonFlysystemExportDisk(): void
    {
        $this->app->make(FilesystemManager::class)->extend(
            'custom-pooled',
            static fn (): Filesystem => Double::for(Filesystem::class)->strict(),
            poolable: true,
        );
        config()->set('filesystems.disks.custom-pooled', ['driver' => 'custom-pooled']);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be a Flysystem-backed disk');

        $this->preflight()->exportDisk('custom-pooled');
    }

    /**
     * Assert export accepts the built-in pooled cloud disks.
     */
    public function testAcceptsPooledS3ExportDisk(): void
    {
        config()->set('filesystems.disks.archives', [
            'driver' => 's3',
            'key' => 'key',
            'secret' => 'secret',
            'region' => 'us-east-1',
            'bucket' => 'archives',
        ]);

        $this->assertInstanceOf(ClientPooledFilesystem::class, $this->preflight()->exportDisk('archives'));
    }

    public function testAcceptsSentryWrappedPooledS3ExportDisk(): void
    {
        config()->set('filesystems.disks.archives', [
            'driver' => 's3',
            'key' => 'key',
            'secret' => 'secret',
            'region' => 'us-east-1',
            'bucket' => 'archives',
        ]);
        $manager = $this->app->make(FilesystemManager::class);
        $pooled = $manager->disk('archives');
        $this->assertInstanceOf(ClientPooledFilesystem::class, $pooled);
        $decorated = new SentryCloudFilesystem($pooled, ['disk' => 'archives'], true, false);
        $manager->set('archives', $decorated);

        $disk = $this->preflight()->exportDisk('archives');

        $this->assertSame($decorated, $disk);
        $this->assertInstanceOf(FlysystemFilesystem::class, $disk);
    }

    public function testRejectsSentryWrappedPooledNonFlysystemExportDisk(): void
    {
        $manager = $this->app->make(FilesystemManager::class);
        $manager->extend(
            'custom-pooled',
            static fn (): Filesystem => Double::for(Filesystem::class)->strict(),
            poolable: true,
        );
        config()->set('filesystems.disks.custom-pooled', ['driver' => 'custom-pooled']);
        $pooled = $manager->disk('custom-pooled');
        $manager->set('decorated-custom-pooled', new SentryCloudFilesystem($pooled, ['disk' => 'decorated-custom-pooled'], true, false));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be a Flysystem-backed disk');

        $this->preflight()->exportDisk('decorated-custom-pooled');
    }

    /**
     * Return the data-operation preflight service.
     */
    protected function preflight(): DataOperationPreflight
    {
        return $this->app->make(DataOperationPreflight::class);
    }

    /**
     * Insert a tenant-domain row without model shaping.
     *
     * @param array<string, mixed> $attributes
     */
    protected function insertDomain(array $attributes): void
    {
        $id = (string) Str::uuid7();

        DB::table('tenant_domains')->insert([
            'id' => $id,
            'tenant_id' => $this->tenant->id,
            'domain' => "{$id}.example.com",
            'registrable_domain' => 'example.com',
            'type' => 'app',
            'primary_slot' => "domain:{$id}",
            'canonical_behavior' => DomainCanonicalBehavior::Serve->value,
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);
    }
}
