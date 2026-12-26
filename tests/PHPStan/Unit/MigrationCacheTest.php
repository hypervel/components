<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Unit;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\ColumnDefinition;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Passport\Enums\KeyStore;
use Hypervel\PHPStan\Properties\ConnectionConfigResolver;
use Hypervel\PHPStan\Properties\MigrationCache;
use Hypervel\PHPStan\Properties\SchemaConnection;
use Hypervel\PHPStan\Properties\SchemaTable;
use Hypervel\PHPStan\Schema\BlueprintMacroCall;
use Hypervel\PHPStan\Schema\BlueprintMacroExtension;
use Hypervel\PHPStan\Schema\BlueprintMacroExtensionWithInputs;
use Hypervel\Scout\SearchableSchema;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\PHPStan\Fixtures\CreatesMigrationHelpers;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\BillingConfiguration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\BillingMigration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\ReboundBillingConfiguration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\SentinelMigration;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPStan\DependencyInjection\Container as PHPStanContainer;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionProperty;
use SplFileInfo;
use stdClass;

use function clearstatcache;
use function dirname;
use function file_put_contents;
use function glob;
use function mkdir;
use function touch;
use function unlink;

class MigrationCacheTest extends PHPStanTestCase
{
    use CreatesMigrationHelpers;
    use VerifiesDoubles;

    protected string $cacheDirectory;

    protected Repository $config;

    protected ConnectionConfigResolver $resolver;

    protected MigrationCache $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDirectory = ParallelTesting::tempDir('PHPStanMigrationCacheTest');
        (new Filesystem)->deleteDirectory($this->cacheDirectory);
        mkdir($this->cacheDirectory, 0777, true);

        $container = new Container;
        $this->config = new Repository;
        $container->instance('config', $this->config);

        $this->resolver = new ConnectionConfigResolver([]);
        $this->resolver->setContainer($container);
        $this->cache = new MigrationCache($this->resolver, $this->cacheDirectory, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->cacheDirectory);

        parent::tearDown();
    }

    public function testRememberExecutesCallbackOnFirstCall(): void
    {
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];
        $schemaFiles = [];

        $called = false;
        $result = $this->cache->remember($migrationFiles, $schemaFiles, [], static function () use (&$called) {
            $called = true;

            return self::schema(['users' => new SchemaConnection('users', 'mysql')]);
        });

        $this->assertTrue($called);
        $this->assertArrayHasKey('users', $result['connections']);
        $this->assertSame('users', $result['connections']['users']->name);
    }

    public function testRememberUsesCacheOnSecondCall(): void
    {
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];
        $schemaFiles = [];

        $this->cache->remember($migrationFiles, $schemaFiles, [], static fn () => self::schema(['users' => new SchemaConnection('users', 'mysql')]));

        $called = false;
        $result = $this->cache->remember($migrationFiles, $schemaFiles, [], static function () use (&$called) {
            $called = true;

            return self::schema([]);
        });

        $this->assertFalse($called, 'Callback should not be called on cache hit');
        $this->assertArrayHasKey('users', $result['connections']);
    }

    public function testFingerprintChangesOnMtimeChange(): void
    {
        $file1 = $this->createTempFile('mig1.php');
        $migrationFiles = [new SplFileInfo($file1)];
        $schemaFiles = [];

        $this->cache->remember($migrationFiles, $schemaFiles, [], static fn () => self::schema(['users' => new SchemaConnection('users', 'mysql')]));

        touch($file1, $migrationFiles[0]->getMTime() + 1);
        clearstatcache(true, $file1);

        $called = false;
        $result = $this->cache->remember($migrationFiles, $schemaFiles, [], static function () use (&$called) {
            $called = true;

            return self::schema(['posts' => new SchemaConnection('posts', 'mysql')]);
        });

        $this->assertTrue($called, 'Callback should be called when file changed');
        $this->assertArrayHasKey('posts', $result['connections']);
        $this->assertArrayNotHasKey('users', $result['connections']);
    }

    /**
     * The modification time has whole-second resolution, so the content decides an edit within the same second.
     */
    public function testFingerprintChangesOnSameSecondContentChange(): void
    {
        $file1 = $this->createTempFile('mig1.php');
        $migrationFiles = [new SplFileInfo($file1)];
        $modified = $migrationFiles[0]->getMTime();

        $this->cache->remember($migrationFiles, [], [], static fn () => self::schema(['users' => new SchemaConnection('users', 'mysql')]));

        file_put_contents($file1, '<?php // changed');
        touch($file1, $modified);
        clearstatcache(true, $file1);

        $called = false;
        $this->cache->remember($migrationFiles, [], [], static function () use (&$called) {
            $called = true;

            return self::schema([]);
        });

        $this->assertTrue($called, 'Callback should be called when the content changed within the same second');
    }

    /**
     * Files are applied in order, so a reordered list can build a different schema.
     */
    public function testFingerprintChangesWhenTheFileOrderChanges(): void
    {
        $first = new SplFileInfo($this->createTempFile('first.php'));
        $second = new SplFileInfo($this->createTempFile('second.php'));

        $this->cache->remember([$first, $second], [], [], static fn () => self::schema(['users' => new SchemaConnection('users', 'mysql')]));

        $called = false;
        $this->cache->remember([$second, $first], [], [], static function () use (&$called) {
            $called = true;

            return self::schema([]);
        });

        $this->assertTrue($called, 'Callback should be called when the files are applied in another order');
    }

    public function testDisabledCacheAlwaysExecutesCallback(): void
    {
        $cache = new MigrationCache($this->resolver, $this->cacheDirectory, false);
        $cache->remember([], [], [], static fn (): array => self::schema(['users' => new SchemaConnection('users', 'mysql')]));
        $schema = self::schema(['posts' => new SchemaConnection('posts', 'mysql')]);

        $this->assertSame($schema, $cache->remember([], [], [], static fn (): array => $schema));
    }

    public function testUnavailableCacheDirectoryAlwaysExecutesCallback(): void
    {
        $cache = new MigrationCache($this->resolver, $this->cacheDirectory . '/missing', true);
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];

        $cache->remember($migrationFiles, [], [], static fn () => self::schema(['users' => new SchemaConnection('users', 'mysql')]));

        $called = false;
        $cache->remember($migrationFiles, [], [], static function () use (&$called) {
            $called = true;

            return self::schema(['users' => new SchemaConnection('users', 'mysql')]);
        });

        $this->assertTrue($called, 'Callback should be called when the cache directory is unavailable');
    }

    public function testOldCacheFilesAreCleanedUp(): void
    {
        $file1 = $this->createTempFile('mig1.php');
        $migrationFiles = [new SplFileInfo($file1)];
        $schemaFiles = [];

        $this->cache->remember($migrationFiles, $schemaFiles, [], static fn () => self::schema(['v1' => new SchemaConnection('v1', 'mysql')]));

        $files = glob($this->cacheDirectory . '/hypervel_migrations_*.cache');
        $this->assertCount(1, $files);
        $firstCacheFile = $files[0];

        touch($file1, $migrationFiles[0]->getMTime() + 1);
        clearstatcache(true, $file1);

        $this->cache->remember($migrationFiles, $schemaFiles, [], static fn () => self::schema(['v2' => new SchemaConnection('v2', 'mysql')]));

        $files = glob($this->cacheDirectory . '/hypervel_migrations_*.cache');
        $this->assertCount(1, $files, 'Should only be one cache file');
        $this->assertNotEquals($firstCacheFile, $files[0], 'New cache file should have different name');
    }

    /**
     * Migrations read connection names from config keys that only aggregating them finds, so a
     * changed value, or a key becoming present, invalidates the entry.
     */
    public function testChangedConfigKeysTheMigrationsReadInvalidateTheEntry(): void
    {
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];
        $calls = 0;
        $aggregate = function () use (&$calls): array {
            ++$calls;
            $this->resolver->getConfiguredName('analytics.connection');

            return self::schema(['users' => new SchemaConnection('users', 'mysql')]);
        };

        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->assertSame(1, $calls);

        $this->config->set('analytics.connection', null);
        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->assertSame(2, $calls, 'A key that became present can no longer select a default');

        $this->config->set('analytics.connection', 'pgsql');
        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->assertSame(3, $calls);
    }

    /**
     * The schema's config dependencies are declared from the consumed keys, so a hit in a new
     * analysis must consume the keys the migrations read as aggregating them did.
     */
    public function testCacheHitConsumesTheConfigKeysTheMigrationsRead(): void
    {
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];

        $this->cache->remember($migrationFiles, [], [], function (): array {
            $this->resolver->getConfiguredName('analytics.connection');

            return self::schema(['users' => new SchemaConnection('users', 'mysql')]);
        });

        $container = new Container;
        $container->instance('config', $this->config);
        $resolver = new ConnectionConfigResolver([]);
        $resolver->setContainer($container);

        (new MigrationCache($resolver, $this->cacheDirectory, true))->remember($migrationFiles, [], [], function (): never {
            $this->fail('The cached schema should be used');
        });

        $this->assertSame(['analytics.connection'], $resolver->getConsumedKeys());
    }

    public function testGuardAndMappedServiceChangesInvalidateOnlyUsedConnections(): void
    {
        $mapping = [
            BillingMigration::class => BillingConfiguration::class . '@connection',
            SentinelMigration::class => 'unused@connection',
        ];
        $service = new BillingConfiguration('mysql');
        $this->config->set('billing.enabled', true);
        $aggregations = 0;

        $remember = function (BillingConfiguration $service) use ($mapping, &$aggregations): void {
            $container = new Container;
            $container->instance('config', $this->config);
            $container->instance(BillingConfiguration::class, $service);
            $resolver = new ConnectionConfigResolver($mapping);
            $resolver->setContainer($container);
            (new MigrationCache($resolver, $this->cacheDirectory, true))->remember([], [], $mapping, function () use ($resolver, &$aggregations): array {
                ++$aggregations;
                if ($resolver->getConfiguredBoolean('billing.enabled')[1]) {
                    $resolver->resolveMigrationConnection(BillingMigration::class);
                }

                return self::schema([]);
            });
        };

        $remember($service);
        $remember($service);
        $this->assertSame(1, $aggregations);
        $service->name = null;
        $remember($service);
        $this->assertSame(2, $aggregations);
        $replacement = new ReboundBillingConfiguration(null);
        $remember($replacement);
        $this->assertSame(3, $aggregations);
        $this->config->set('billing.enabled', false);
        $remember($replacement);
        $remember($replacement);
        $this->assertSame(4, $aggregations);
        $this->assertSame(1, $replacement->calls);
    }

    public function testChangingAMacroDescriptionInputInvalidatesTheEntry(): void
    {
        $aggregations = 0;

        foreach (['search_vector', 'search_vector', 'document_vector'] as $column) {
            $container = Double::for(PHPStanContainer::class)->strict();
            $container->expects('getServicesByTag')->with(BlueprintMacroExtension::TAG)->returns([new ConfigurableSearchableMacro($column)]);
            $configuration = $this->createMigrationHelper(extensions: $container)->getSchemaConfiguration();
            $this->cache->remember([], [], $configuration, function () use (&$aggregations): array {
                ++$aggregations;

                return self::schema([]);
            });
        }

        $this->assertSame(2, $aggregations);
    }

    public function testReplacingAKnownSchemaMacroInvalidatesTheEntry(): void
    {
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];
        $calls = 0;
        $aggregate = static function () use (&$calls): array {
            ++$calls;

            return self::schema([]);
        };

        $remember = fn () => $this->cache->remember($migrationFiles, [], $this->createMigrationHelper()->getSchemaConfiguration(), $aggregate);
        $remember();

        $macro = (new ReflectionProperty(Blueprint::class, 'macros'))->getValue()['searchable'];
        Blueprint::macro('searchable', function (): void {});

        try {
            $remember();
            Blueprint::macro('searchable', Closure::bind(static fn (): ColumnDefinition => new ColumnDefinition, null, SearchableSchema::class));
            $remember();
            Blueprint::macro('searchable', $macro);
            $remember();
        } finally {
            Blueprint::macro('searchable', $macro);
        }

        $this->assertSame(4, $calls);
    }

    /**
     * The PHP files the migrations read, such as one declaring a constant, invalidate the entry when they
     * change or are deleted, and a hit returns them so their dependencies are declared again.
     */
    public function testChangedSourcesTheMigrationsReadInvalidateTheEntry(): void
    {
        $migrationFiles = [new SplFileInfo($this->createTempFile('mig1.php'))];
        $source = $this->createTempFile('Constants.php');
        $tableSource = $this->createTempFile('Author.php');
        $calls = 0;
        $aggregate = static function () use (&$calls, $source, $tableSource): array {
            ++$calls;
            $connection = new SchemaConnection('mysql', 'mysql');
            $connection->tables['users'] = new SchemaTable('users');
            $connection->tables['users']->sources = [$tableSource => true];

            return self::schema(['mysql' => $connection], [$source => true]);
        };

        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->assertSame([$source => true], $this->cache->remember($migrationFiles, [], [], $aggregate)['sources']);
        $this->assertSame(1, $calls);

        file_put_contents($source, '<?php // changed');
        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->assertSame(2, $calls);

        unlink($tableSource);
        $this->cache->remember($migrationFiles, [], [], $aggregate);
        $this->assertSame(3, $calls);
    }

    public function testTenancyBindingAndDeclaredGlobalTablesInvalidateTheEntryAndKeepConfigConsumed(): void
    {
        $this->config->set('database', ['default' => 'sqlite', 'connections' => []]);
        $this->config->set('tenancy.schema.global_tables', []);
        $aggregations = 0;

        $remember = function (bool $bindTenancy, array $registeredGlobals = []) use (&$aggregations): ConnectionConfigResolver {
            $container = new Container;
            $container->instance('config', $this->config);

            if ($bindTenancy) {
                $registrar = new TenantTablePolicyRegistrar($this->config);

                foreach ($registeredGlobals as $table) {
                    $registrar->registerGlobal('test', $table);
                }

                $container->instance(TenancyManager::class, new stdClass);
                $container->instance(TenantTablePolicyRegistrar::class, $registrar);
            }

            $resolver = new ConnectionConfigResolver([]);
            $resolver->setContainer($container);
            (new MigrationCache($resolver, $this->cacheDirectory, true))->remember(
                [],
                [],
                $resolver->getSchemaConfiguration(),
                static function () use (&$aggregations): array {
                    ++$aggregations;

                    return self::schema([]);
                },
            );

            return $resolver;
        };

        $unbound = $remember(false);
        $this->assertSame(1, $aggregations);
        $this->assertNotContains('tenancy.schema.global_tables', $unbound->getConsumedKeys());

        $bound = $remember(true);
        $this->assertSame(2, $aggregations);
        $this->assertContains('tenancy.schema.global_tables', $bound->getConsumedKeys());

        // Cache hit when Tenancy is bound still records tenancy.schema.global_tables as consumed.
        $boundHit = $remember(true);
        $this->assertSame(2, $aggregations);
        $this->assertContains('tenancy.schema.global_tables', $boundHit->getConsumedKeys());

        $this->config->set('tenancy.schema.global_tables', ['users']);
        $remember(true);
        $this->assertSame(3, $aggregations);

        $remember(true, ['audit_events']);
        $this->assertSame(4, $aggregations);
    }

    public function testConfiguredEnumChangeInvalidatesCachedSchema(): void
    {
        $this->config->set('passport.key_store', 'files');
        $aggregations = 0;

        $remember = function () use (&$aggregations): void {
            $container = new Container;
            $container->instance('config', $this->config);
            $resolver = new ConnectionConfigResolver([]);
            $resolver->setContainer($container);

            (new MigrationCache($resolver, $this->cacheDirectory, true))->remember(
                [],
                [],
                [],
                static function () use ($resolver, &$aggregations): array {
                    ++$aggregations;
                    $resolver->getConfiguredEnum('passport.key_store', KeyStore::class);

                    return self::schema([]);
                },
            );
        };

        $remember();
        $this->assertSame(1, $aggregations);

        // Equivalent enum instance produces the same normalized state and hits cache.
        $this->config->set('passport.key_store', KeyStore::Files);
        $remember();
        $this->assertSame(1, $aggregations);

        // Switching to a different enum case invalidates the cache.
        $this->config->set('passport.key_store', 'database');
        $remember();
        $this->assertSame(2, $aggregations);
    }

    public function testPennantTableLayoutChangesInvalidateTheCache(): void
    {
        $pgsqlConfig = ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => 5432, 'database' => 'app', 'prefix' => ''];
        $this->config->set([
            'database.default' => 'pgsql_pooled',
            'database.connections' => [
                'pgsql_pooled' => [...$pgsqlConfig, 'port' => 6432, 'migrations_connection' => 'pgsql'],
                'pgsql' => $pgsqlConfig,
                'external_pgsql' => [...$pgsqlConfig, 'database' => 'analytics'],
                'other_direct' => [...$pgsqlConfig, 'port' => 5433],
            ],
            'tenancy.schema.global_tables' => [],
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'table' => 'tenant_flags', 'partitioned' => true],
            ],
        ]);

        $aggregations = 0;
        $decisions = [];
        $previousContainer = Container::getInstance();

        $remember = function () use (&$aggregations, &$decisions, $previousContainer): ConnectionConfigResolver {
            $app = new Application;

            try {
                $tenancyManager = Double::for(TenancyManager::class)->strict();

                $app->instance('config', $this->config);
                $app->instance(TenancyManager::class, $tenancyManager);
                $app->instance(TenantTablePolicyRegistrar::class, new TenantTablePolicyRegistrar($this->config));

                $resolver = new ConnectionConfigResolver([]);
                $resolver->setContainer($app);

                (new MigrationCache($resolver, $this->cacheDirectory, true))->remember(
                    [],
                    [],
                    [],
                    static function () use ($resolver, &$aggregations, &$decisions): array {
                        ++$aggregations;
                        $decisions[] = $resolver->usesTenantPennantTableLayout('features', 'pgsql');

                        return self::schema([]);
                    },
                );

                return $resolver;
            } finally {
                Container::setInstance($previousContainer);
            }
        };

        $remember();
        $this->assertSame(1, $aggregations);
        $this->assertSame([true], $decisions);

        // Cache hit still records Pennant and Tenancy config keys as consumed dependencies.
        $hitResolver = $remember();
        $this->assertSame(1, $aggregations);
        $this->assertContains('pennant.stores', $hitResolver->getConsumedKeys());
        $this->assertContains('tenancy.schema.global_tables', $hitResolver->getConsumedKeys());

        // Adding a global store on the configured migration target flips the layout to false and invalidates the cache.
        $this->config->set('pennant.stores.direct_global', [
            'driver' => 'database',
            'connection' => 'pgsql',
            'table' => 'features',
            'partitioned' => false,
        ]);
        $remember();
        $this->assertSame(2, $aggregations);
        $this->assertSame([true, false], $decisions);

        // Moving that store to an external named connection restores the tenant layout and invalidates the cache.
        $this->config->set('pennant.stores.direct_global.connection', 'external_pgsql');
        $remember();
        $this->assertSame(3, $aggregations);
        $this->assertSame([true, false, true], $decisions);

        // Retargeting migrations_connection makes pgsql an external target (false) and invalidates the cache.
        $this->config->set('database.connections.pgsql_pooled.migrations_connection', 'other_direct');
        $remember();
        $this->assertSame(4, $aggregations);
        $this->assertSame([true, false, true, false], $decisions);
    }

    /**
     * Get an aggregation result with the given connections and sources.
     *
     * @param array<string, SchemaConnection> $connections
     * @param array<string, true> $sources
     * @return array{connections: array<string, SchemaConnection>, sources: array<string, true>}
     */
    private static function schema(array $connections, array $sources = []): array
    {
        return ['connections' => $connections, 'sources' => $sources];
    }

    private function createTempFile(string $name): string
    {
        $path = $this->cacheDirectory . '/' . $name;
        touch($path);

        return $path;
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-tests.neon'];
    }
}

class ConfigurableSearchableMacro implements BlueprintMacroExtensionWithInputs
{
    /**
     * Create a description with the given default vector column.
     */
    public function __construct(private string $column)
    {
    }

    /**
     * Get the macro described by this extension.
     */
    public function getMacros(): array
    {
        return ['searchable' => SearchableSchema::class];
    }

    /**
     * Get the configuration that determines the column name.
     */
    public function getInputs(): array
    {
        return ['configuration' => ['column' => $this->column]];
    }

    /**
     * Describe the search vector column.
     */
    public function apply(string $macro, BlueprintMacroCall $call): void
    {
        $call->addColumn('tsvector', $call->name(3, 'tsvector', $this->column));
    }
}
