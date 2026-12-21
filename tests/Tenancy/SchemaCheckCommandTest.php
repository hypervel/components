<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

class SchemaCheckCommandTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    /**
     * Configure valid data-operation wiring.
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
     * Assert the command runs the complete production preflight.
     */
    #[Group('tenancy-security-invariant-configuration-preflight')]
    public function testChecksSchemaQueueAndConfiguredExportStorage(): void
    {
        $this->artisan('tenancy:schema:check')
            ->expectsOutputToContain(
                'The tenancy schema and data-operation configuration are valid.',
            )
            ->assertSuccessful();
    }

    public function testChecksImportFinalizersOnlyWhenExportStorageIsConfigured(): void
    {
        config()->set('tenancy.export.disk');
        $this->app->tag(stdClass::class, TenantImportFinalizer::TAG);
        $this->artisan('tenancy:schema:check')->assertSuccessful();

        config()->set('tenancy.export.disk', 'local');
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(TenantImportFinalizer::class);
        $this->artisan('tenancy:schema:check')->run();
    }

    /**
     * Assert archive portability checks run only when export storage is configured.
     */
    public function testChecksArchivePortabilityOnlyWhenExportDiskIsConfigured(): void
    {
        Schema::create('schema_check_incrementing_orders', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
        });

        try {
            config()->set('tenancy.export.disk');
            $this->artisan('tenancy:schema:check')->assertSuccessful();

            config()->set('tenancy.export.disk', 'local');

            try {
                $this->artisan('tenancy:schema:check')->run();
                $this->fail('Expected archive portability validation to fail when export storage is configured.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString(
                    'auto-increment column [schema_check_incrementing_orders.id]',
                    $exception->getMessage(),
                );
            }
        } finally {
            Schema::dropIfExists('schema_check_incrementing_orders');
        }
    }

    /**
     * Assert the command validates installed external-state cleaners.
     */
    public function testChecksExternalStateCleaners(): void
    {
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate');
        $this->app->instance(TenantExternalStateCleaner::class, $cleaner);
        $this->app->tag(
            TenantExternalStateCleaner::class,
            TenantExternalStateCleaner::TAG,
        );

        $this->artisan('tenancy:schema:check')->assertSuccessful();
    }

    /**
     * Assert every non-null export disk value is validated.
     */
    #[DataProvider('invalidExportDiskProvider')]
    public function testRejectsAnInvalidConfiguredExportDisk(mixed $disk, string $exception, string $message): void
    {
        config()->set('tenancy.export.disk', $disk);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $this->artisan('tenancy:schema:check')->run();
    }

    /**
     * Provide invalid configured export disk values.
     */
    public static function invalidExportDiskProvider(): array
    {
        return [
            'empty string' => ['', MisconfigurationException::class, 'export.disk must name the Flysystem-backed disk used for tenant archives.'],
            'array' => [[], InvalidArgumentException::class, 'Configuration value for key [tenancy.export.disk] must be a string or null, array given.'],
        ];
    }
}
