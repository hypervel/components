<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Filesystem\ScopedCloudFilesystemProxy;
use Hypervel\Filesystem\ScopedFilesystemProxy;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Sentry\Features\Storage\SentryCloudFilesystem;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantDiskConfigResolver;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use stdClass;
use TypeError;

use function array_keys;
use function get_debug_type;
use function Hypervel\Coroutine\parallel;
use function is_string;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sort;
use function str_repeat;
use function ucfirst;
use function usleep;

class TenantFilesystemTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    private string $tempDir;

    /**
     * Set up the tenant filesystem test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir(
            'TenantFilesystem',
        );
    }

    /**
     * Tear down the tenant filesystem test.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testImportClaimsIncludeFallbackAndSiblingsAndExcludeLaterDisksFromDiscard(): void
    {
        $configuration = [
            'primary' => $this->localConfig($this->tempDir . '/primary'),
            'fallback' => $this->localConfig($this->tempDir . '/fallback'),
            'both' => ['driver' => 'read-through', 'primary' => 'primary', 'fallback' => 'fallback'],
            'uploads' => ['driver' => 'tenant', 'disk' => 'both', 'prefix' => 'uploads'],
        ];
        $storage = $this->configureDisks($configuration);
        $tenant = $this->tenant('upload');
        $root = $tenant->getTenantKey();
        $driver = $this->app->make(TenantFilesystemDriver::class);
        $fallback = $storage->disk('fallback');
        $fallback->put("{$root}/sibling", 'keep');
        $claim = static fn () => $driver->claimImportRoots($tenant);
        $this->assertThrows($claim, TenantImportException::class, '[uploads]');
        $this->assertSame('keep', $fallback->get("{$root}/sibling"));
        $fallback->delete("{$root}/sibling");
        $this->assertThrows($claim, TenantImportException::class, '[uploads]');
        $fallback->deleteDirectory($root);
        $roots = $claim();
        $tenant->forceFill([
            'status' => TenantStatus::Archived,
            'purge_started_at' => now(),
            'activated_at' => null,
            'imported_manifest_hash' => str_repeat('b', 32),
            'import_finalization' => ['roots' => $roots],
        ]);
        $storage->disk('primary')->put("{$root}/uploads/partial", 'partial');
        $this->configureDisks([]);
        $this->assertThrows(fn () => $driver->deleteTenantRoot($tenant), TenantImportException::class, '[uploads]');
        $storage = $this->configureDisks($configuration + [
            'extra' => $this->localConfig($this->tempDir . '/extra'),
            'added' => ['driver' => 'tenant', 'disk' => 'extra'],
        ]);
        $storage->disk('extra')->put("{$root}/keep", 'keep');
        $this->assertThrows(fn () => $driver->ensureImportRootsMatch($roots), TenantImportException::class, '[added]');
        $driver->deleteTenantRoot($tenant);
        $this->assertFalse($storage->disk('primary')->directoryExists($root));
        $this->assertSame('keep', $storage->disk('extra')->get("{$root}/keep"));
    }

    public function testSetupCanChangeSettingsWithoutMovingAdmittedRoots(): void
    {
        $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'custom' => ['driver' => 'tenant', 'disk' => 'base', 'config' => TenantFilesystemConfigResolver::class],
        ]);
        $directory = $this->tempDir . '/resolved';
        $tenant = Tenant::create([
            'slug' => 'setup', 'name' => 'Setup', 'status' => TenantStatus::Provisioning, 'settings' => ['disk_root' => $directory],
        ]);
        $driver = $this->app->make(TenantFilesystemDriver::class);
        $occupied = $directory . '/' . $tenant->getTenantKey();
        (new Filesystem)->ensureDirectoryExists($occupied);
        $this->assertThrows(fn () => $driver->claimImportRoots($tenant), TenantImportException::class, '[custom]');
        (new Filesystem)->deleteDirectory($occupied);
        $hash = str_repeat('a', 32);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['roots' => $driver->claimImportRoots($tenant), 'skipped_rows' => []],
        ])->save());
        $this->app->make(TenancyManager::class)->withImportFinalization($tenant, $hash, function () use ($tenant): void {
            $settings = $this->app->make(TenantSettings::class);
            $this->assertThrows(fn () => $settings->set($tenant, 'disk_root', 'changed'), TenantImportException::class, '[custom]');
            $settings->set($tenant, 'revision', 2);
            Tenant::updating(static function (Tenant $tenant): void {
                if (isset($tenant->settings['region'])) {
                    $tenant->settings = [...$tenant->settings, 'disk_root' => $tenant->settings['region']];
                }
            });
            $this->assertThrows(fn () => $settings->set($tenant, 'region', 'eu'), TenantImportException::class, '[custom]');
        });
        $this->assertSame($directory, $tenant->refresh()->settings['disk_root']);
        $this->assertArrayNotHasKey('region', $tenant->settings);
        $this->assertSame(2, $tenant->settings['revision']);
    }

    /**
     * Assert tenant disks fail closed without tenant context.
     */
    public function testRejectsOperationsWithoutTenantContext(): void
    {
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
            ],
        ]);
        $disk = $filesystems->disk('tenant-media');

        $this->expectException(TenantContextMissingException::class);
        $this->expectExceptionMessage(
            'tenant disk backed by [base]',
        );

        $disk->exists('file.txt');
    }

    /**
     * Assert an on-demand tenant disk scopes filesystem operations.
     */
    public function testBuildsAWorkingOnDemandTenantDisk(): void
    {
        $root = $this->tempDir . '/on-demand';
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($root),
        ]);
        $tenant = $this->tenant('first');
        $disk = $filesystems->build([
            'driver' => 'tenant',
            'disk' => 'base',
        ]);

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): bool|string => $disk->put(
                'file.txt',
                'contents',
            ),
        );

        $this->assertSame(
            'contents',
            file_get_contents(
                $root . '/' . $tenant->getTenantKey() . '/file.txt',
            ),
        );
    }

    /**
     * Assert the shipped default tenant disk writes under storage/app/tenants,
     * isolated from the framework local and public disks.
     */
    public function testDefaultTenantDiskIsIsolatedFromLocalAndPublicDisks(): void
    {
        $filesystems = $this->app->make(FilesystemManager::class);
        $tenant = $this->tenant('isolated');
        $tenantKey = $tenant->getTenantKey();
        $tenantDir = storage_path('app/tenants/' . $tenantKey);

        try {
            $this->app->make(TenancyManager::class)->forTenant(
                $tenant,
                static fn (): bool|string => $filesystems->disk('tenant')->put('secret.txt', 'tenant-data'),
            );

            $tenantFile = $tenantDir . '/secret.txt';
            $this->assertFileExists($tenantFile);
            $this->assertSame('tenant-data', file_get_contents($tenantFile));

            foreach (['local', 'public'] as $disk) {
                $root = rtrim(config()->string("filesystems.disks.{$disk}.root"), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

                $this->assertStringStartsNotWith($root, $tenantFile);
            }
        } finally {
            (new Filesystem)->deleteDirectory($tenantDir);
        }
    }

    /**
     * Assert on-demand tenant disks repeat configured-disk validation.
     *
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidOnDemandTenantDiskProvider')]
    public function testRejectsInvalidOnDemandTenantDisk(
        array $configuration,
        string $message,
    ): void {
        $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-base' => [
                'driver' => 'tenant',
                'disk' => 'base',
            ],
        ]);
        $filesystems = $this->app->make(FilesystemManager::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $filesystems->build($configuration);
    }

    /**
     * Provide invalid on-demand tenant disk configurations.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidOnDemandTenantDiskProvider(): iterable
    {
        yield 'missing base' => [
            ['driver' => 'tenant'],
            'must name a configured base disk',
        ];

        yield 'empty base' => [
            ['driver' => 'tenant', 'disk' => ''],
            'must name a configured base disk',
        ];

        yield 'unknown base' => [
            ['driver' => 'tenant', 'disk' => 'missing'],
            'base disk [missing] is not configured',
        ];

        yield 'tenant base' => [
            ['driver' => 'tenant', 'disk' => 'tenant-base'],
            'cannot use the [tenant] driver',
        ];

        yield 'unrelated resolver' => [
            [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => stdClass::class,
            ],
            'must name an implementation',
        ];
    }

    /**
     * Assert prefix-only disks isolate tenants through one cached wrapper.
     */
    public function testPrefixOnlyDiskUsesTheCurrentTenantPerOperation(): void
    {
        $root = $this->tempDir . '/shared';
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($root),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
            ],
        ]);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $disk = $filesystems->disk('tenant-media');

        $this->assertInstanceOf(
            ScopedCloudFilesystemProxy::class,
            $disk,
        );
        $this->assertSame(
            $disk,
            $filesystems->disk('tenant-media'),
        );

        $tenancy->forTenant(
            $first,
            function () use ($disk): void {
                $this->assertTrue(
                    $disk->put('documents/first.txt', 'first'),
                );
                $this->assertSame(
                    ['documents/first.txt'],
                    $disk->allFiles(),
                );
            },
        );
        $tenancy->forTenant(
            $second,
            function () use ($disk): void {
                $this->assertFalse(
                    $disk->exists('documents/first.txt'),
                );
                $this->assertTrue(
                    $disk->put('documents/second.txt', 'second'),
                );
                $this->assertSame(
                    ['documents/second.txt'],
                    $disk->allFiles(),
                );
            },
        );

        $this->assertFileExists(
            $root . '/' . $first->getTenantKey()
            . '/documents/first.txt',
        );
        $this->assertFileExists(
            $root . '/' . $second->getTenantKey()
            . '/documents/second.txt',
        );
    }

    /**
     * Assert one cached wrapper remains isolated across tenant coroutines.
     */
    public function testPrefixOnlyDiskIsIsolatedAcrossCoroutines(): void
    {
        $root = $this->tempDir . '/shared';
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($root),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
            ],
        ]);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $disk = $filesystems->disk('tenant-media');

        parallel([
            function () use ($disk, $first, $tenancy): void {
                $tenancy->forTenant(
                    $first,
                    static function () use ($disk): void {
                        usleep(5000);
                        $disk->put('file.txt', 'first');
                    },
                );
            },
            function () use ($disk, $second, $tenancy): void {
                $tenancy->forTenant(
                    $second,
                    static function () use ($disk): void {
                        usleep(5000);
                        $disk->put('file.txt', 'second');
                    },
                );
            },
        ]);

        $this->assertSame(
            'first',
            file_get_contents(
                $root . '/' . $first->getTenantKey() . '/file.txt',
            ),
        );
        $this->assertSame(
            'second',
            file_get_contents(
                $root . '/' . $second->getTenantKey() . '/file.txt',
            ),
        );
    }

    /**
     * Assert custom config resolves once per operation without cache growth.
     */
    public function testCustomConfigResolvesOncePerOperation(): void
    {
        $resolver = new TenantFilesystemConfigResolver;
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            $resolver,
        );
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);
        $first = $this->tenant(
            'first',
            $this->tempDir . '/first',
        );
        $second = $this->tenant(
            'second',
            $this->tempDir . '/second',
        );
        $tenancy = $this->app->make(TenancyManager::class);
        $disk = $filesystems->disk('tenant-media');
        $namedDisks = $this->resolvedDiskNames($filesystems);

        $this->assertInstanceOf(
            ScopedCloudFilesystemProxy::class,
            $disk,
        );
        $this->assertSame(['base', 'tenant-media'], $namedDisks);

        $tenancy->forTenant(
            $first,
            fn (): bool|string => $disk->put(
                'file.txt',
                'first',
            ),
        );
        $this->assertSame(1, $resolver->calls);

        $tenancy->forTenant(
            $second,
            fn (): bool => $disk->exists('file.txt'),
        );
        $this->assertSame(2, $resolver->calls);
        $this->assertSame(
            $namedDisks,
            $this->resolvedDiskNames($filesystems),
        );
        $this->assertFileExists(
            $this->tempDir . '/first/'
            . $first->getTenantKey()
            . '/file.txt',
        );
        $this->assertFileDoesNotExist(
            $this->tempDir . '/second/'
            . $second->getTenantKey()
            . '/file.txt',
        );
    }

    public function testCustomConfigResolvesForAnOnDemandDisk(): void
    {
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            new TenantFilesystemConfigResolver,
        );
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
        ]);
        $tenant = $this->tenant(
            'first',
            $this->tempDir . '/first',
        );
        $disk = $filesystems->build([
            'driver' => 'tenant',
            'disk' => 'base',
            'config' => TenantFilesystemConfigResolver::class,
        ]);
        $deprecations = [];
        set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);

        try {
            $this->app->make(TenancyManager::class)->forTenant(
                $tenant,
                fn (): bool|string => $disk->put(
                    'file.txt',
                    'contents',
                ),
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
        $this->assertFileExists(
            $this->tempDir . '/first/'
            . $tenant->getTenantKey()
            . '/file.txt',
        );
    }

    /**
     * Assert the named base selects the wrapper capability once.
     */
    public function testNonCloudBaseSelectsTheFilesystemProxy(): void
    {
        $resolver = new TenantFilesystemConfigResolver;
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            $resolver,
        );
        $base = Double::for(FilesystemContract::class)->strict();
        $creations = 0;
        $filesystems = $this->app->make(FilesystemManager::class);
        $filesystems->extend(
            'non-cloud',
            function (
                Container $container,
                array $configuration,
            ) use ($base, &$creations): FilesystemContract {
                ++$creations;

                return $base;
            },
        );
        $this->configureDisks([
            'base' => ['driver' => 'non-cloud'],
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);

        $disk = $filesystems->disk('tenant-media');

        $this->assertInstanceOf(
            ScopedFilesystemProxy::class,
            $disk,
        );
        $this->assertNotInstanceOf(
            ScopedCloudFilesystemProxy::class,
            $disk,
        );
        $this->assertSame(1, $creations);
        $this->assertSame(
            $disk,
            $filesystems->disk('tenant-media'),
        );
        $this->assertSame(1, $creations);
    }

    /**
     * Assert custom config cannot narrow a Cloud-capable base.
     */
    public function testCloudBaseRejectsANonCloudResolvedDisk(): void
    {
        $resolver = new TenantFilesystemConfigResolver(
            driver: 'non-cloud',
        );
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            $resolver,
        );
        $filesystems = $this->app->make(FilesystemManager::class);
        $filesystems->extend(
            'non-cloud',
            static fn (
                Container $container,
                array $configuration,
            ): FilesystemContract => Double::for(FilesystemContract::class)->strict(),
        );
        $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);
        $tenant = $this->tenant(
            'first',
            $this->tempDir . '/first',
        );
        $disk = $filesystems->disk('tenant-media');

        $this->expectException(TypeError::class);

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): string => $disk->url('file.txt'),
        );
    }

    /**
     * Assert purge diagnoses a resolver that narrows disk capability.
     */
    public function testPurgeDiagnosesANonCloudResolvedDisk(): void
    {
        $resolver = new TenantFilesystemConfigResolver(
            driver: 'non-cloud',
        );
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            $resolver,
        );
        $resolved = Double::for(FilesystemContract::class)->strict();
        $filesystems = $this->app->make(FilesystemManager::class);
        $filesystems->extend(
            'non-cloud',
            static fn (
                Container $container,
                array $configuration,
            ): FilesystemContract => $resolved,
        );
        $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);
        $tenant = $this->tenant(
            'first',
            $this->tempDir . '/first',
        );

        try {
            $this->app
                ->make(TenantFilesystemDriver::class)
                ->deleteTenantRoot($tenant);

            $this->fail('Expected the narrowed disk capability to fail.');
        } catch (TypeError $exception) {
            $this->assertStringContainsString(
                'Tenant disk resolver returned ['
                . get_debug_type($resolved)
                . '] beneath a Cloud-capable base.',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'Return a disk implementing [' . Cloud::class
                . '] or configure a non-Cloud base disk.',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert a resolver cannot recursively return the tenant driver.
     */
    public function testRejectsTenantDriverFromConfigResolver(): void
    {
        $resolver = new TenantFilesystemConfigResolver(
            driver: 'tenant',
        );
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            $resolver,
        );
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);
        $tenant = $this->tenant(
            'first',
            $this->tempDir . '/first',
        );
        $disk = $filesystems->disk('tenant-media');

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must return a final non-tenant disk configuration',
        );

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): bool => $disk->exists('file.txt'),
        );
    }

    /**
     * Assert purge deletes roots without evicting named wrappers.
     */
    public function testDeletesEveryTenantRootWithoutMutatingNamedDisks(): void
    {
        $resolver = new TenantFilesystemConfigResolver;
        $this->app->instance(
            TenantFilesystemConfigResolver::class,
            $resolver,
        );
        $sharedRoot = $this->tempDir . '/shared';
        $customRoot = $this->tempDir . '/custom';
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($sharedRoot),
            'tenant-shared' => [
                'driver' => 'tenant',
                'disk' => 'base',
            ],
            'tenant-custom' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);
        $tenant = $this->tenant('first', $customRoot);
        $other = $this->tenant('second', $customRoot);
        $tenancy = $this->app->make(TenancyManager::class);
        $shared = $filesystems->disk('tenant-shared');
        $custom = $filesystems->disk('tenant-custom');

        $tenancy->forTenant(
            $tenant,
            function () use ($shared, $custom): void {
                $shared->put('file.txt', 'shared-first');
                $custom->put('file.txt', 'custom-first');
            },
        );
        $tenancy->forTenant(
            $other,
            function () use ($shared, $custom): void {
                $shared->put('file.txt', 'shared-second');
                $custom->put('file.txt', 'custom-second');
            },
        );

        $this->app
            ->make(TenantFilesystemDriver::class)
            ->deleteTenantRoot($tenant);

        $this->assertDirectoryDoesNotExist(
            $sharedRoot . '/' . $tenant->getTenantKey(),
        );
        $this->assertDirectoryDoesNotExist(
            $customRoot . '/' . $tenant->getTenantKey(),
        );
        $this->assertSame(
            'shared-second',
            file_get_contents($sharedRoot . '/' . $other->getTenantKey() . '/file.txt'),
        );
        $this->assertSame(
            'custom-second',
            file_get_contents($customRoot . '/' . $other->getTenantKey() . '/file.txt'),
        );
        $this->assertSame(
            $shared,
            $filesystems->disk('tenant-shared'),
        );
        $this->assertSame(
            $custom,
            $filesystems->disk('tenant-custom'),
        );
    }

    /**
     * Assert a scoped disk over a tenant disk keeps its prefix beneath the tenant's root, which purge deletes whole.
     */
    public function testScopedDiskOverATenantDiskKeepsItsPrefixBeneathTheTenantsRoot(): void
    {
        $root = $this->tempDir . '/shared';
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($root),
            'tenant-media' => ['driver' => 'tenant', 'disk' => 'base'],
            'tenant-avatars' => ['driver' => 'scoped', 'disk' => 'tenant-media', 'prefix' => '/avatars/'],
        ]);
        $tenant = $this->tenant('first');

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): bool|string => $filesystems->disk('tenant-avatars')->put('a.jpg', 'avatar'),
        );

        $this->assertFileExists($root . '/' . $tenant->getTenantKey() . '/avatars/a.jpg');

        $this->app->make(TenantFilesystemDriver::class)->deleteTenantRoot($tenant);

        $this->assertDirectoryDoesNotExist($root . '/' . $tenant->getTenantKey());
    }

    /**
     * Assert a scoped prefix cannot leave the tenant's root.
     */
    public function testScopedDiskOverATenantDiskCannotLeaveTheTenantsRoot(): void
    {
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/shared'),
            'tenant-media' => ['driver' => 'tenant', 'disk' => 'base'],
            'escaping' => ['driver' => 'scoped', 'disk' => 'tenant-media', 'prefix' => '../other'],
        ]);

        $this->expectException(PathTraversalDetected::class);

        $filesystems->disk('escaping');
    }

    /**
     * Assert options only the backing disk applies fail instead of being ignored over a tenant disk.
     */
    #[DataProvider('backingDiskOptions')]
    public function testRejectsBackingDiskOptionsOverATenantDisk(string $option, mixed $value): void
    {
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/shared'),
            'tenant-media' => ['driver' => 'tenant', 'disk' => 'base'],
            'tenant-avatars' => ['driver' => 'scoped', 'disk' => 'tenant-media', 'prefix' => 'avatars', $option => $value],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage("does not apply [{$option}]. Configure them on the backing disk [base]");

        $filesystems->disk('tenant-avatars');
    }

    /**
     * Provide the options only a tenant disk's backing disk applies.
     *
     * @return iterable<string, array{string, mixed}>
     */
    public static function backingDiskOptions(): iterable
    {
        yield 'visibility' => ['visibility', 'public'];
        yield 'throw' => ['throw', true];
        yield 'report' => ['report', true];
        yield 'read-only' => ['read-only', true];
        yield 'pool' => ['pool', ['max_objects' => 2]];
    }

    /**
     * Assert a disk's resolution validators see every tenant configuration it resolves, before the disk is built from it.
     */
    public function testValidatesEachResolvedConfigurationBeforeBuildingTheDisk(): void
    {
        $this->app->instance(TenantFilesystemConfigResolver::class, new TenantFilesystemConfigResolver);
        $filesystems = $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-custom' => ['driver' => 'tenant', 'disk' => 'base', 'config' => TenantFilesystemConfigResolver::class],
        ]);
        $first = $this->tenant('first', $this->tempDir . '/first');
        $second = $this->tenant('second', $this->tempDir . '/second');
        $driver = $this->app->make(TenantFilesystemDriver::class);
        $validated = [];
        $driver->validateResolutionsUsing('tenant-custom', function (array $configuration, TenantContract $tenant) use ($second, &$validated): void {
            $validated[] = [$tenant->getTenantKey(), $configuration['root']];

            if ($tenant->getTenantKey() === $second->getTenantKey()) {
                throw MisconfigurationException::because('the second tenant is refused.');
            }
        });
        $tenancy = $this->app->make(TenancyManager::class);
        $disk = $filesystems->disk('tenant-custom');

        $tenancy->forTenant($first, fn (): bool|string => $disk->put('file.txt', 'first'));
        $this->assertThrows(
            fn () => $tenancy->forTenant($second, fn (): bool|string => $disk->put('file.txt', 'second')),
            MisconfigurationException::class,
            'the second tenant is refused.',
        );
        $driver->capturePooledDisks($first);
        $driver->deleteTenantRoot($first);

        $this->assertSame([
            [$first->getTenantKey(), $this->tempDir . '/first'],
            [$second->getTenantKey(), $this->tempDir . '/second'],
            [$first->getTenantKey(), $this->tempDir . '/first'],
            [$first->getTenantKey(), $this->tempDir . '/first'],
        ], $validated);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/second');
    }

    public function testCapturesAndInvalidatesSentryWrappedPooledTenantDisks(): void
    {
        $resolver = new TenantFilesystemConfigResolver(driver: 'sentry-pooled');
        $this->app->instance(TenantFilesystemConfigResolver::class, $resolver);
        $filesystems = $this->app->make(FilesystemManager::class);
        $filesystems->extend('pooled-local', static function (Container $app, array $config): FilesystemAdapter {
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        }, poolable: true);
        $test = $this;
        $filesystems->extend('sentry-pooled', static function (Container $app, array $config) use ($filesystems, $test): SentryCloudFilesystem {
            $pooled = $filesystems->build([...$config, 'driver' => 'pooled-local']);
            $test->assertInstanceOf(FilesystemPoolProxy::class, $pooled);

            return new SentryCloudFilesystem($pooled, ['disk' => 'tenant-custom'], true, false);
        });
        $this->configureDisks([
            'base' => $this->localConfig($this->tempDir . '/base'),
            'tenant-custom' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => TenantFilesystemConfigResolver::class,
            ],
        ]);
        $tenant = $this->tenant('first', $this->tempDir . '/custom');
        $driver = $this->app->make(TenantFilesystemDriver::class);
        $pools = $this->app->make(PoolFactory::class);

        $captured = $driver->capturePooledDisks($tenant);

        $this->assertCount(1, $captured);
        $this->assertInstanceOf(SentryCloudFilesystem::class, $captured[0]);
        $inner = $captured[0]->getFilesystem();
        $this->assertInstanceOf(FilesystemPoolProxy::class, $inner);

        $captured[0]->put($tenant->getTenantKey() . '/file.txt', 'data');
        $this->assertTrue($pools->has($inner->getPoolName()));

        $driver->invalidatePooledDisks($captured);
        $this->assertFalse($pools->has($inner->getPoolName()));

        $captured[0]->put($tenant->getTenantKey() . '/file.txt', 'data');
        $this->assertTrue($pools->has($inner->getPoolName()));

        $driver->deleteTenantRoot($tenant);
        $this->assertFalse($pools->has($inner->getPoolName()));
        $this->assertDirectoryDoesNotExist($this->tempDir . '/custom/' . $tenant->getTenantKey());
    }

    /**
     * Configure filesystem disks and clear matching test cache entries.
     *
     * @param array<string, array<string, mixed>> $disks
     */
    private function configureDisks(array $disks): FilesystemManager
    {
        $this->app->make('config')->set(
            'filesystems.disks',
            $disks,
        );
        $filesystems = $this->app->make(FilesystemManager::class);
        $filesystems->forgetDisk(array_keys($disks));

        return $filesystems;
    }

    /**
     * Return a local disk configuration.
     *
     * @return array<string, mixed>
     */
    private function localConfig(string $root): array
    {
        return [
            'driver' => 'local',
            'root' => $root,
        ];
    }

    /**
     * Create a tenant for filesystem tests.
     */
    private function tenant(
        string $slug,
        ?string $diskRoot = null,
    ): Tenant {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => $diskRoot === null
                ? []
                : ['disk_root' => $diskRoot],
        ]);
    }

    /**
     * Return the filesystem manager's named cache keys.
     *
     * @return list<string>
     */
    private function resolvedDiskNames(
        FilesystemManager $filesystems,
    ): array {
        $property = new ReflectionProperty(
            FilesystemManager::class,
            'disks',
        );
        $names = array_keys($property->getValue($filesystems));
        sort($names);

        return $names;
    }
}

class TenantFilesystemConfigResolver implements TenantDiskConfigResolver
{
    public int $calls = 0;

    /**
     * Create the tenant filesystem config resolver.
     */
    public function __construct(
        private readonly ?string $driver = null,
    ) {
    }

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
        ++$this->calls;

        if ($this->driver !== null) {
            $baseConfig['driver'] = $this->driver;
        }

        if (
            $tenant instanceof Tenant
            && isset($tenant->settings['disk_root'])
            && is_string($tenant->settings['disk_root'])
        ) {
            $baseConfig['root'] = $tenant->settings['disk_root'];
        }

        return $baseConfig;
    }
}
