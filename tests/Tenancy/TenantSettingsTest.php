<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantDiskConfigResolver;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testing\ParallelTesting;
use JsonException;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function is_string;
use function str_repeat;
use function str_starts_with;
use function strtoupper;

class TenantSettingsTest extends TestCase
{
    use DatabaseTruncation;

    private string $tempDir;

    /**
     * Set up the tenant-settings test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir(
            'TenantSettings',
        );
    }

    /**
     * Tear down the tenant-settings test.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Assert dot-path writes preserve changes made from stale model instances.
     */
    public function testSerializesPartialUpdatesAgainstAuthoritativeState(): void
    {
        $tenant = $this->tenant([
            'features' => ['deploys' => false],
        ]);
        $first = $tenant->fresh();
        $second = $tenant->fresh();
        $settings = $this->app->make(TenantSettings::class);

        $settings->set($first, 'features.deploys', true);
        $updated = $settings->set($second, 'features.reviews', true);

        $this->assertSame([
            'features' => [
                'deploys' => true,
                'reviews' => true,
            ],
        ], $updated->settings);
    }

    public function testSettingsByKeyUseOnlyTheLockedReadAfterACachedMiss(): void
    {
        $key = '019c1234-5678-7abc-8def-0123456789ab';
        $settings = $this->app->make(TenantSettings::class);
        $this->assertNull($this->app->make(TenantRepository::class)->findByKey($key));

        // Simulate creation on another server without clearing the local miss.
        config(['tenancy.cache.store' => 'worker-array']);
        Tenant::factory()->create(['id' => $key]);
        config(['tenancy.cache.store' => 'array']);

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->assertThrows(
            static fn () => $settings->set(strtoupper($key), 'region', 'east'),
            TenantNotFoundException::class,
        );
        $this->assertSame([], $connection->getQueryLog());

        $updated = $settings->set($key, 'region', 'east');
        $this->assertSame('east', $updated->settings['region']);
        $this->assertCount(1, array_filter(
            $connection->getQueryLog(),
            static fn (array $query): bool => str_starts_with($query['query'], 'select'),
        ));

        $this->assertThrows(
            static fn () => $settings->set((string) Str::uuid7(), 'region', 'east'),
            TenantNotFoundException::class,
        );
    }

    /**
     * Assert a dot-path setting can be forgotten.
     */
    public function testForgetsASettingByDotPath(): void
    {
        $tenant = $this->tenant([
            'features' => [
                'deploys' => true,
                'reviews' => true,
            ],
        ]);

        $updated = $this->app
            ->make(TenantSettings::class)
            ->forget($tenant, 'features.deploys');

        $this->assertSame([
            'features' => ['reviews' => true],
        ], $updated->settings);
    }

    /**
     * Assert complete replacement does not merge the previous document.
     */
    public function testReplacesTheCompleteSettingsDocument(): void
    {
        $tenant = $this->tenant(['old' => true]);

        $updated = $this->app
            ->make(TenantSettings::class)
            ->replace($tenant, ['new' => true]);

        $this->assertSame(['new' => true], $updated->settings);
    }

    /**
     * Assert a committed settings write refreshes the established frame.
     */
    public function testRefreshesTheCurrentFrameAfterCommit(): void
    {
        $tenant = $this->tenant(['enabled' => false]);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);

        $this->app
            ->make(TenantSettings::class)
            ->set($tenant, 'enabled', true);

        $this->assertTrue(
            $tenancy->tenant()?->settings['enabled'] ?? false,
        );
    }

    /**
     * Assert an outer rollback neither persists nor refreshes settings.
     */
    public function testOuterRollbackLeavesTheFrameAndDatabaseUnchanged(): void
    {
        $tenant = $this->tenant(['enabled' => false]);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $connection = $tenant->getConnection();

        $connection->beginTransaction();
        $this->app
            ->make(TenantSettings::class)
            ->set($tenant, 'enabled', true);

        $this->assertFalse(
            $tenancy->tenant()?->settings['enabled'] ?? true,
        );

        $connection->rollBack();

        $this->assertFalse(
            $tenancy->tenant()?->settings['enabled'] ?? true,
        );
        $this->assertFalse(
            $tenant->fresh()->settings['enabled'] ?? true,
        );
    }

    /**
     * Assert a committed settings change invalidates the old disk pool.
     */
    public function testCommittedSettingsChangeInvalidatesOldDiskPool(): void
    {
        $filesystems = $this->configurePooledTenantDisk();
        $tenant = $this->tenant(['disk_marker' => 'old']);
        $oldDisk = $filesystems->capturePooledDisks($tenant)[0];
        $this->assertInstanceOf(
            FilesystemPoolProxy::class,
            $oldDisk,
        );
        $oldDisk->exists('missing.txt');
        $pools = $this->app->make(PoolFactory::class);

        $this->assertTrue($pools->has($oldDisk->getPoolName()));

        $this->app
            ->make(TenantSettings::class)
            ->set($tenant, 'disk_marker', 'new');

        $this->assertFalse($pools->has($oldDisk->getPoolName()));

        $newTenant = $tenant->fresh();
        $this->assertNotNull($newTenant);
        $newDisk = $filesystems->capturePooledDisks($newTenant)[0];
        $this->assertInstanceOf(
            FilesystemPoolProxy::class,
            $newDisk,
        );
        $this->assertNotSame(
            $oldDisk->getPoolName(),
            $newDisk->getPoolName(),
        );
        $newDisk->exists('missing.txt');
        $this->assertTrue($pools->has($newDisk->getPoolName()));
    }

    /**
     * Assert a rolled-back settings change leaves the old disk pool intact.
     */
    public function testRolledBackSettingsChangeKeepsOldDiskPool(): void
    {
        $filesystems = $this->configurePooledTenantDisk();
        $tenant = $this->tenant(['disk_marker' => 'old']);
        $oldDisk = $filesystems->capturePooledDisks($tenant)[0];
        $this->assertInstanceOf(
            FilesystemPoolProxy::class,
            $oldDisk,
        );
        $oldDisk->exists('missing.txt');
        $pools = $this->app->make(PoolFactory::class);
        $connection = $tenant->getConnection();

        $connection->beginTransaction();
        $this->app
            ->make(TenantSettings::class)
            ->set($tenant, 'disk_marker', 'new');

        $this->assertTrue($pools->has($oldDisk->getPoolName()));

        $connection->rollBack();

        $this->assertTrue($pools->has($oldDisk->getPoolName()));
    }

    /**
     * Assert archived tenant settings remain frozen.
     */
    public function testRejectsWritesToArchivedTenantSettings(): void
    {
        $tenant = $this->tenant([]);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->save();
        });

        $this->expectException(TenantArchivedException::class);

        $this->app
            ->make(TenantSettings::class)
            ->set($tenant, 'enabled', true);
    }

    public function testImportSettingsRefreshTheScopedTenantAndRequireTheSameLockedShell(): void
    {
        $tenant = Tenant::create(['name' => 'Setup', 'status' => TenantStatus::Provisioning]);
        $hash = str_repeat('a', 32);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['skipped_rows' => []],
        ])->save());
        $tenancy = $this->app->make(TenancyManager::class);
        $settings = $this->app->make(TenantSettings::class);
        $tenancy->setTenant($tenant);

        $tenancy->withImportFinalization($tenant, $hash, function () use ($tenant, $tenancy, $settings): void {
            $settings->set($tenant->id, 'step', 1);
            $this->assertSame(1, $tenancy->tenantOrFail()->settings['step']);
            $settings->set($tenant, 'step', 2);
            $this->assertSame(2, $tenancy->tenantOrFail()->settings['step']);
            $tenant->getConnection()->table('tenants')->where('id', $tenant->id)
                ->update(['imported_manifest_hash' => str_repeat('b', 32)]);
            $this->assertThrows(fn () => $settings->set($tenant, 'step', 3), TenantLifecycleException::class);
        });

        $this->assertSame(2, $tenancy->tenantOrFail()->settings['step']);
        $this->assertThrows(fn () => $settings->set($tenant->id, 'step', 4), TenantLifecycleException::class);
    }

    /**
     * Assert no-op settings writes still reject every frozen state.
     */
    #[DataProvider('frozenNoOpSettingsProvider')]
    public function testRejectsNoOpWritesToFrozenTenantSettings(
        string $frozenState,
        string $operation,
    ): void {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => $frozenState === 'import'
                ? TenantStatus::Provisioning
                : TenantStatus::Active,
            'settings' => ['enabled' => true],
        ]);

        $tenant->withLifecycleMutation(function () use (
            $frozenState,
            $tenant,
        ): void {
            if ($frozenState === 'archived') {
                $tenant->status = TenantStatus::Archived;
            } else {
                $tenant->imported_manifest_hash = str_repeat('a', 32);
            }

            $tenant->save();
        });

        $this->expectException(
            $frozenState === 'archived'
                ? TenantArchivedException::class
                : TenantLifecycleException::class,
        );

        $settings = $this->app->make(TenantSettings::class);

        match ($operation) {
            'set' => $settings->set($tenant, 'enabled', true),
            'forget' => $settings->forget($tenant, 'missing'),
            'replace' => $settings->replace(
                $tenant,
                ['enabled' => true],
            ),
        };
    }

    /**
     * Provide frozen states and idempotent settings operations.
     *
     * @return array<string, array{string, string}>
     */
    public static function frozenNoOpSettingsProvider(): array
    {
        return [
            'archived set' => ['archived', 'set'],
            'archived forget' => ['archived', 'forget'],
            'archived replace' => ['archived', 'replace'],
            'import shell set' => ['import', 'set'],
            'import shell forget' => ['import', 'forget'],
            'import shell replace' => ['import', 'replace'],
        ];
    }

    /**
     * Assert settings values must be JSON encodable.
     */
    public function testRejectsValuesThatCannotBeEncodedAsJson(): void
    {
        $tenant = $this->tenant([]);
        $resource = fopen('php://temp', 'r+');

        try {
            $this->expectException(JsonException::class);

            $this->app
                ->make(TenantSettings::class)
                ->set($tenant, 'resource', $resource);
        } finally {
            fclose($resource);
        }
    }

    /**
     * Create a tenant with the requested settings.
     *
     * @param array<string, mixed> $settings
     */
    protected function tenant(array $settings): Tenant
    {
        return Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active,
            'settings' => $settings,
        ]);
    }

    /**
     * Configure a custom tenant disk backed by a whole-driver pool.
     */
    private function configurePooledTenantDisk(): TenantFilesystemDriver
    {
        $resolver = new SettingsTenantDiskConfigResolver;
        $this->app->instance(
            SettingsTenantDiskConfigResolver::class,
            $resolver,
        );
        $this->app->make('config')->set(
            'filesystems.disks',
            [
                'base' => [
                    'driver' => 'settings-pooled',
                    'root' => $this->tempDir . '/pooled',
                    'marker' => 'base',
                    'pool' => [
                        'max_objects' => 2,
                    ],
                ],
                'tenant-media' => [
                    'driver' => 'tenant',
                    'disk' => 'base',
                    'config' => SettingsTenantDiskConfigResolver::class,
                ],
            ],
        );
        $manager = $this->app->make(FilesystemManager::class);
        $manager->extend(
            'settings-pooled',
            static function (
                Container $container,
                array $configuration,
            ): FilesystemAdapter {
                $adapter = new LocalFilesystemAdapter(
                    $configuration['root'],
                );

                return new FilesystemAdapter(
                    new Flysystem($adapter),
                    $adapter,
                    $configuration,
                );
            },
            poolable: true,
        );
        $manager->forgetDisk(['base', 'tenant-media']);

        return $this->app->make(TenantFilesystemDriver::class);
    }
}

class SettingsTenantDiskConfigResolver implements TenantDiskConfigResolver
{
    /**
     * Resolve the final disk configuration for the tenant.
     *
     * @param array<string, mixed> $baseConfig
     * @return array<string, mixed>
     */
    public function resolve(
        TenantContract $tenant,
        array $baseConfig,
    ): array {
        if (
            $tenant instanceof Tenant
            && isset($tenant->settings['disk_marker'])
            && is_string($tenant->settings['disk_marker'])
        ) {
            $baseConfig['marker'] = $tenant->settings['disk_marker'];
        }

        return $baseConfig;
    }
}
