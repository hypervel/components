<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Doctor\Doctor;
use Hypervel\Doctor\DoctorServiceProvider;
use Hypervel\Doctor\Results\Status;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Doctor\Diagnostics\TenantDataOperationQueueIsValid;
use Hypervel\Tenancy\Doctor\Diagnostics\TenantExportStorageIsValid;
use Hypervel\Tenancy\Doctor\Diagnostics\TenantSchemaIsValid;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyServiceProvider;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use stdClass;

class DoctorDiagnosticsTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            DoctorServiceProvider::class,
            TenancyServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'queue.connections.tenancy-doctor-test' => [
                'driver' => 'redis',
                'retry_after' => 3900,
            ],
            'tenancy.data_operations.connection' => 'tenancy-doctor-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.export.disk' => null,
        ]);
    }

    public function testTenancyRegistersDiagnosticsWithDoctorUnderTenancyGroup(): void
    {
        $doctor = $this->app->make(Doctor::class);
        $registered = $doctor->registered();

        $this->assertContains(TenantSchemaIsValid::class, $registered);
        $this->assertContains(TenantDataOperationQueueIsValid::class, $registered);
        $this->assertContains(TenantExportStorageIsValid::class, $registered);

        $report = $doctor->only('hypervel/tenancy')->run();
        $outcomes = $report->diagnostics();

        $this->assertCount(3, $outcomes);
        $this->assertSame(Status::Pass, $outcomes[0]->result->status);
        $this->assertSame('Tenant schema is valid', $outcomes[0]->diagnostic->name);
        $this->assertSame('tenancy', $outcomes[0]->diagnostic->group);
        $this->assertSame(Status::Pass, $outcomes[1]->result->status);
        $this->assertSame('Tenant data-operation queue is valid', $outcomes[1]->diagnostic->name);
        $this->assertSame(Status::Skip, $outcomes[2]->result->status);
        $this->assertSame('Tenant export storage is valid', $outcomes[2]->diagnostic->name);
        $this->assertSame('tenant-export-storage-is-valid.not-configured', $outcomes[2]->result->code);
    }

    public function testRedisChecksIncludeTenancyWhenTheApplicationDefaultsDoNotUseRedis(): void
    {
        config([
            'cache.default' => 'database',
            'queue.default' => 'database',
            'session.driver' => 'database',
            'tenancy.cache.store' => 'stack',
            'cache.stores.redis.connection' => 'cache',
            'cache.stores.redis.lock_connection' => 'cache',
            'tenancy.data_operations.connection' => 'tenancy-data',
        ]);
        $this->assertEqualsCanonicalizing(['default', 'cache', 'queue'], $this->app->make(RedisConnections::class)->names());

        config([
            'tenancy.redis.purge_connections' => ['cleanup'],
            'queue.connections.tenancy-data.connection' => 'jobs',
            'tenancy.data_operations.lock_store' => 'leases',
            'cache.stores' => [
                ...config()->array('cache.stores'),
                'leases' => ['driver' => 'redis', 'connection' => 'unused', 'lock_connection' => 'locks'],
                '0' => ['driver' => 'tenant', 'store' => 'backing'],
                'backing' => ['driver' => 'redis', 'connection' => 'secondary'],
                'tenant.files' => ['driver' => 'tenant', 'store' => 'redis.files'],
                'redis.files' => ['driver' => 'redis', 'connection' => 'files'],
            ],
        ]);
        $this->assertEqualsCanonicalizing(['cache', 'cleanup', 'jobs', 'locks', 'secondary', 'files'], $this->app->make(RedisConnections::class)->names());

        config(['tenancy.data_operations.connection' => null]);
        $this->assertContains('cleanup', $this->app->make(RedisConnections::class)->names());
    }

    public function testRedisChecksSkipTenancyWithNonRedisStoresAndNoPurgeTargets(): void
    {
        config([
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'session.driver' => 'file',
            'tenancy.redis.purge_connections' => [],
            'tenancy.data_operations.connection' => 'database',
            'tenancy.data_operations.lock_store' => 'database',
            'cache.stores.tenant' => null,
        ]);

        $this->assertSame([], $this->app->make(RedisConnections::class)->names());
    }

    public function testTenantSchemaDiagnosticReportsUnclassifiedAndArchivePortabilityFailures(): void
    {
        $doctor = $this->app->make(Doctor::class);

        Schema::create('doctor_unclassified_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });

        try {
            $outcome = $doctor->only(TenantSchemaIsValid::class)->run()->diagnostics()[0];
            $this->assertSame(Status::Fail, $outcome->result->status);
            $this->assertSame('tenant-schema-is-valid.unclassified', $outcome->result->code);
            $this->assertStringContainsString('doctor_unclassified_items', (string) $outcome->result->details);
        } finally {
            Schema::dropIfExists('doctor_unclassified_items');
        }

        Schema::create('doctor_incrementing_orders', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
        });

        try {
            config()->set('tenancy.export.disk', null);
            $outcome = $doctor->only(TenantSchemaIsValid::class)->run()->diagnostics()[0];
            $this->assertSame(Status::Pass, $outcome->result->status);

            config()->set('tenancy.export.disk', 'local');
            $outcome = $doctor->only(TenantSchemaIsValid::class)->run()->diagnostics()[0];
            $this->assertSame(Status::Fail, $outcome->result->status);
            $this->assertSame('tenant-schema-is-valid.invalid', $outcome->result->code);
            $this->assertStringContainsString('auto-increment column [doctor_incrementing_orders.id]', (string) $outcome->result->details);

            config()->set('tenancy.export.disk', '');
            $outcome = $doctor->only(TenantSchemaIsValid::class)->run()->diagnostics()[0];
            $this->assertSame(Status::Fail, $outcome->result->status);
            $this->assertSame('tenant-schema-is-valid.invalid', $outcome->result->code);
            $this->assertStringContainsString('auto-increment column [doctor_incrementing_orders.id]', (string) $outcome->result->details);

            config()->set('tenancy.export.disk', []);
            $outcome = $doctor->only(TenantSchemaIsValid::class)->run()->diagnostics()[0];
            $this->assertSame(Status::Fail, $outcome->result->status);
            $this->assertSame('tenant-schema-is-valid.invalid', $outcome->result->code);
        } finally {
            Schema::dropIfExists('doctor_incrementing_orders');
        }
    }

    public function testTenantSchemaDiagnosticReportsMissingRootTableCleanly(): void
    {
        $defaultConnection = config('database.default');
        $database = $this->app->make(DatabaseManager::class);
        $database->purge('doctor_empty_db');

        try {
            config()->set([
                'database.default' => 'doctor_empty_db',
                'database.connections.doctor_empty_db' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
            ]);

            $outcome = $this->app->make(Doctor::class)
                ->only(TenantSchemaIsValid::class)
                ->run()
                ->diagnostics()[0];

            $this->assertSame(Status::Fail, $outcome->result->status);
            $this->assertSame('tenant-schema-is-valid.invalid', $outcome->result->code);
            $this->assertStringContainsString('tenant root table [tenants] does not exist.', (string) $outcome->result->details);
        } finally {
            config()->set('database.default', $defaultConnection);
            $database->purge('doctor_empty_db');
        }
    }

    public function testQueueDiagnosticReportsInvalidQueueAndCleanerFailures(): void
    {
        $doctor = $this->app->make(Doctor::class);

        config()->set('tenancy.data_operations.connection', 'sync');
        $outcome = $doctor->only(TenantDataOperationQueueIsValid::class)->run()->diagnostics()[0];

        $this->assertSame(Status::Fail, $outcome->result->status);
        $this->assertSame('tenant-data-operation-queue-is-valid.invalid', $outcome->result->code);
        $this->assertStringContainsString('[sync]', (string) $outcome->result->details);

        config()->set('tenancy.data_operations.connection', 'tenancy-doctor-test');

        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate')->throws(MisconfigurationException::because('cleaner is misconfigured.'));
        $this->app->instance(TenantExternalStateCleaner::class, $cleaner);
        $this->app->tag(TenantExternalStateCleaner::class, TenantExternalStateCleaner::TAG);

        $outcome = $doctor->only(TenantDataOperationQueueIsValid::class)->run()->diagnostics()[0];

        $this->assertSame(Status::Fail, $outcome->result->status);
        $this->assertStringContainsString('cleaner is misconfigured.', (string) $outcome->result->details);
    }

    public function testExportStorageDiagnosticChecksTheDiskAndDatasetRegistrations(): void
    {
        $doctor = $this->app->make(Doctor::class);

        config()->set('tenancy.export.disk', 'local');
        $outcome = $doctor->only(TenantExportStorageIsValid::class)->run()->diagnostics()[0];
        $this->assertSame(Status::Pass, $outcome->result->status);

        config()->set('tenancy.export.disk', '');
        $outcome = $doctor->only(TenantExportStorageIsValid::class)->run()->diagnostics()[0];
        $this->assertSame(Status::Fail, $outcome->result->status);
        $this->assertSame('tenant-export-storage-is-valid.invalid', $outcome->result->code);

        config()->set('tenancy.export.disk', []);
        $outcome = $doctor->only(TenantExportStorageIsValid::class)->run()->diagnostics()[0];
        $this->assertSame(Status::Fail, $outcome->result->status);
        $this->assertSame('tenant-export-storage-is-valid.invalid', $outcome->result->code);

        config()->set('tenancy.export.disk', 'local');
        $this->app->tag(stdClass::class, TenantArchiveParticipant::TAG);
        $outcome = $doctor->only(TenantExportStorageIsValid::class)->run()->diagnostics()[0];
        $this->assertSame(Status::Fail, $outcome->result->status);
        $this->assertStringContainsString(TenantArchiveParticipant::class, (string) $outcome->result->details);
    }
}
