<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\CrossDatabase;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Pennant\Feature;
use Hypervel\Pennant\FeatureManager;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_unique;
use function array_values;
use function bin2hex;
use function dirname;
use function random_bytes;
use function sort;
use function str_repeat;

class TenantPennantRoundTripTest extends TestCase
{
    use InteractsWithTenancyDatabases;
    use RunsTenantDataOperations;

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            PennantServiceProvider::class,
        ];
    }

    /**
     * Configure isolated caches and durable data-operation queue metadata.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.cache.store' => 'array',
            'pennant.default' => 'database',
            'pennant.stores.database.cache' => ['store' => 'array', 'ttl' => 300],
            'queue.connections.tenancy-data' => [
                'driver' => 'redis',
                'connection' => 'default',
                'queue' => 'tenancy-data',
                'retry_after' => 3900,
                'block_for' => null,
                'after_commit' => true,
            ],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);
    }

    #[DataProvider('databasePairs')]
    public function testPennantFlagsRoundTripAcrossDatabases(string $source, string $destination): void
    {
        $requiredHosts = [
            'mysql' => 'MYSQL_HOST',
            'mariadb' => 'MARIADB_HOST',
            'pgsql' => 'POSTGRES_HOST',
        ];

        foreach ([$source, $destination] as $driver) {
            if (isset($requiredHosts[$driver]) && ! Env::has($requiredHosts[$driver])) {
                $this->markTestSkipped("The Pennant cross-database matrix requires {$requiredHosts[$driver]} for [{$driver}].");
            }
        }

        $sourceConnection = $source === 'sqlite' ? 'testing' : $source;
        $destinationConnection = $destination === 'sqlite' ? 'testing' : $destination;
        $exportRoot = ParallelTesting::tempDir('PennantCrossDb-' . Str::uuid7());

        config([
            'tenancy.export.disk' => 'tenancy-export',
            'filesystems.disks.tenancy-export' => ['driver' => 'local', 'root' => $exportRoot],
        ]);

        // Vary one identifier at a time for case, accents, spaces, and NUL bytes so the other column cannot hide a collision.
        $maxMultibyte = str_repeat('😀', SchemaBuilder::$defaultStringLength);
        $cases = [
            ['Flag', 'fixed-scope', 'name-upper'],
            ['flag', 'fixed-scope', 'name-lower'],
            ['cafe', 'fixed-scope', 'name-ascii'],
            ['café', 'fixed-scope', 'name-accented'],
            ['flag ', 'fixed-scope', 'name-trailing-space'],
            ["feat\0one", 'fixed-scope', 'name-nul-one'],
            ['fixed-flag', 'Scope', 'scope-upper'],
            ['fixed-flag', 'scope', 'scope-lower'],
            ['fixed-flag', 'resume', 'scope-ascii'],
            ['fixed-flag', 'résumé', 'scope-accented'],
            ['fixed-flag', 'scope ', 'scope-trailing-space'],
            ['fixed-flag', "scope\0one", 'scope-nul-one'],
            [$maxMultibyte, $maxMultibyte, 'max-multibyte'],
            ["\x80\xff\x00bin", "\xfe\x00\x81scope", 'raw-non-utf8'],
        ];

        $path = TenantArchivePath::from("pennant-cross/{$source}-to-{$destination}-" . Str::uuid7());
        /** @var null|TenantArchiveManifest $manifest */
        $manifest = null;
        /** @var null|string $tenantId */
        $tenantId = null;

        try {
            $this->withIsolatedTenantSchema(function () use ($cases, $path, &$manifest, &$tenantId): void {
                $migration = require dirname(__DIR__, 4) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php';

                try {
                    $migration->up();
                    $this->app->make(FeatureManager::class)->forgetDrivers();
                    $tenancy = $this->app->make(TenancyManager::class);
                    $tenant = Tenant::factory()->create(['slug' => 'src-' . bin2hex(random_bytes(3))]);
                    $tenantId = $tenant->id;

                    $tenancy->forTenant($tenant, static function () use ($cases): void {
                        foreach ($cases as [$name, $scope, $expected]) {
                            Feature::for($scope)->activate($name, $expected);
                        }
                    });

                    $this->archiveTenant($tenant);
                    $manifest = $this->exportTenant($tenant, $path);
                } finally {
                    $migration->down();
                }
            }, 'ps_', $sourceConnection);

            $this->assertInstanceOf(TenantArchiveManifest::class, $manifest);
            $this->assertNotNull($tenantId);

            $this->withIsolatedTenantSchema(function () use ($cases, $manifest, $path, $tenantId, $source, $destination): void {
                $migration = require dirname(__DIR__, 4) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php';

                try {
                    $migration->up();
                    $tenancy = $this->app->make(TenancyManager::class);
                    $manager = $this->app->make(FeatureManager::class);
                    $manager->forgetDrivers();

                    $existing = Tenant::factory()->create(['slug' => 'dst-' . bin2hex(random_bytes(3))]);
                    $tenancy->forTenant($existing, static function (): void {
                        Feature::for('fixed-scope')->activate('flag', 'destination-tenant-flag');
                    });

                    // Retain full archive schema fingerprint validation and redelivered insert verification.
                    $this->assertTrue($this->importTenant($manifest, $path)->completed);

                    // Force a cold database read through Pennant with cleared drivers, memo, and shared cache.
                    $manager->forgetDrivers();
                    Cache::store('array')->flush();

                    $restored = Tenant::query()->findOrFail($tenantId);
                    $tenancy->forTenant($restored, function () use ($cases, $source, $destination): void {
                        Feature::flushCache();

                        foreach ($cases as [$name, $scope, $expected]) {
                            $this->assertSame(
                                $expected,
                                Feature::for($scope)->value($name),
                                "Cold Pennant lookup failed for [{$expected}] ({$source} -> {$destination}).",
                            );
                        }

                        $expectedStored = array_values(array_unique(array_column($cases, 0)));
                        $actualStored = Feature::stored();
                        sort($expectedStored, SORT_STRING);
                        sort($actualStored, SORT_STRING);
                        $this->assertSame($expectedStored, $actualStored);
                    });

                    $tenancy->forTenant($existing, function (): void {
                        Feature::flushCache();
                        $this->assertSame('destination-tenant-flag', Feature::for('fixed-scope')->value('flag'));
                    });
                } finally {
                    $migration->down();
                }
            }, 'pd_', $destinationConnection);
        } finally {
            $this->app->make('files')->deleteDirectory($exportRoot);
        }
    }

    /**
     * Provide every supported source and destination pairing.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function databasePairs(): iterable
    {
        $drivers = ['mysql', 'mariadb', 'pgsql', 'sqlite'];

        foreach ($drivers as $source) {
            foreach ($drivers as $destination) {
                yield "{$source} to {$destination}" => [$source, $destination];
            }
        }
    }
}
