<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Unit;

use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Passport\Enums\KeyStore;
use Hypervel\PHPStan\Properties\ConnectionConfig;
use Hypervel\PHPStan\Properties\ConnectionConfigResolver;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\PHPStan\Fixtures\OverridesConfig;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\BillingConfiguration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\BillingMigration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\SentinelMigration;
use InvalidArgumentException;
use PDO;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

use function array_keys;
use function array_map;

class ConnectionConfigResolverTest extends PHPStanTestCase
{
    use OverridesConfig;

    /**
     * Each role's records can set their own fetch options, and a name without a role reaches both.
     */
    #[Test]
    public function itReadsTheFetchOptionsOfEveryRecordANameSelects(): void
    {
        $this->withConfig(['database.connections.split' => [
            'driver' => 'mysql',
            'database' => 'app',
            'read' => ['host' => 'replica', 'options' => [PDO::ATTR_STRINGIFY_FETCHES => true]],
            'write' => ['host' => 'primary'],
        ]], function (): void {
            $resolver = new ConnectionConfigResolver([]);
            $stringified = fn (string $name): array => array_map(
                static fn (array $options): mixed => $options[PDO::ATTR_STRINGIFY_FETCHES],
                $this->connection($resolver, $name)->fetchOptions,
            );

            $this->assertSame([true, false], $stringified('split'));
            $this->assertSame([true], $stringified('split::read'));
            $this->assertSame([false], $stringified('split::write'));
        });
    }

    /**
     * A pool's records can reach different hosts, but a lookup cannot tell which of several databases a query reaches.
     */
    #[Test]
    public function itResolvesFactsOnlyWhenEveryRecordReachesTheSameDatabase(): void
    {
        $this->withConfig([
            'database.connections.pooled' => ['driver' => 'mysql', 'database' => 'app', 'read' => ['host' => 'replica'], 'write' => ['host' => 'primary']],
            'database.connections.incomplete' => ['driver' => 'mysql', 'database' => 'app', 'write' => []],
            'database.connections.diverging' => ['driver' => 'mysql', 'database' => 'app', 'read' => ['database' => 'reporting'], 'write' => ['host' => 'primary', 'prefix' => 'app_']],
        ], function (): void {
            $resolver = new ConnectionConfigResolver([]);

            $this->assertSame('app', $this->connection($resolver, 'pooled')->defaultSchema);
            $this->assertNull($resolver->connection('incomplete'));
            $this->assertNull($resolver->connection('diverging'));
            $this->assertSame('reporting', $this->connection($resolver, 'diverging::read')->defaultSchema);
            $this->assertSame('app_', $this->connection($resolver, 'diverging::write')->prefix);

            $before = $resolver->getSchemaConfiguration()['connections']['diverging'];

            $this->withConfig([
                'database.connections.diverging.write.options' => [PDO::ATTR_STRINGIFY_FETCHES => true],
            ], function () use ($before): void {
                $sameSchema = (new ConnectionConfigResolver([]))->getSchemaConfiguration()['connections']['diverging'];
                $this->assertSame($before, $sameSchema);
            });

            $this->withConfig([
                'database.connections.diverging.write.prefix' => 'new_',
            ], function () use ($before): void {
                $after = (new ConnectionConfigResolver([]))->getSchemaConfiguration()['connections']['diverging'];
                $this->assertNotSame($before, $after);
            });
        });
    }

    #[Test]
    public function itIncludesTheBaseWriterWhenAnExtensionDefinesOnlyReaders(): void
    {
        $this->withConfig(['database.connections.analytics' => [
            'driver' => 'mysql', 'database' => 'app', 'read' => ['database' => 'reporting'],
        ]], function (): void {
            $factory = app('db.factory');
            $factory->extend('analytics', static fn () => throw new InvalidArgumentException);

            try {
                $resolver = new ConnectionConfigResolver([]);
                $this->assertNull($resolver->connection('analytics'));
                $this->assertSame('app', $this->connection($resolver, 'analytics::write')->defaultSchema);
                $this->assertSame('reporting', $this->connection($resolver, 'analytics::read')->defaultSchema);
            } finally {
                $factory->forgetExtension('analytics');
            }
        });
    }

    /**
     * The schema facts belong to the connection the migrations run on, such as a direct connection behind a pooler.
     */
    #[Test]
    public function itResolvesTheConnectionMigrationsRunOn(): void
    {
        $this->withConfig([
            'database.connections.pooler' => ['driver' => 'pgsql', 'host' => null, 'database' => 'app', 'migrations_connection' => 'direct'],
            'database.connections.direct' => ['driver' => 'pgsql', 'database' => 'app'],
        ], function (): void {
            $resolver = new ConnectionConfigResolver([]);

            $this->assertSame('direct', $this->connection($resolver, 'pooler')->owner);
            $this->assertSame('direct', $this->connection($resolver, 'direct')->owner);
        });
    }

    #[Test]
    public function itRecordsTheBooleanInputsOfMigrationGuards(): void
    {
        $this->withConfig(['billing.enabled' => false, 'billing.invalid' => 'true'], function (): void {
            $resolver = new ConnectionConfigResolver([]);

            foreach (['billing.enabled', 'billing.invalid', 'billing.missing'] as $key) {
                $resolver->getConfiguredBoolean($key);
            }

            $this->assertSame([
                'billing.enabled' => [true, false],
                'billing.invalid' => [true, null],
                'billing.missing' => [false, null],
            ], $resolver->getConfiguredBooleans());
            $this->assertSame(array_keys($resolver->getConfiguredBooleans()), $resolver->getConsumedKeys());
        });
    }

    #[Test]
    public function itResolvesOnlyUsedMigrationCallbacksAndKeepsTheirResults(): void
    {
        $resolver = new ConnectionConfigResolver([
            BillingMigration::class => 'billing.config@connection',
            SentinelMigration::class => BillingConfiguration::class . '@connection',
        ]);
        $container = new Container;
        $service = new BillingConfiguration(null);
        $container->instance('billing.config', $service);
        $resolver->setContainer($container);
        $instances = BillingConfiguration::$instances;

        $this->assertNull($resolver->resolveMigrationConnection('unmapped'));
        $this->assertSame([true, null], $resolver->resolveMigrationConnection(BillingMigration::class));
        $service->name = 5;
        $this->assertSame([true, null], $resolver->resolveMigrationConnection(BillingMigration::class));
        $this->assertSame(1, $service->calls);
        $this->assertSame($instances, BillingConfiguration::$instances);

        $container->instance(BillingConfiguration::class, $service);
        $this->assertSame([false, null], $resolver->resolveMigrationConnection(SentinelMigration::class));
    }

    #[Test]
    public function itRequiresAMethodOnAMappedConnectionCallback(): void
    {
        $resolver = new ConnectionConfigResolver([BillingMigration::class => BillingConfiguration::class]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(BillingMigration::class);
        $resolver->resolveMigrationConnection(BillingMigration::class);
    }

    #[Test]
    public function itTracksTenancyBindingAndDeclaredGlobalTablesInSchemaConfiguration(): void
    {
        $config = new ConfigRepository([
            'database' => ['default' => 'sqlite', 'connections' => []],
            'tenancy' => ['schema' => ['global_tables' => ['users']]],
        ]);
        $container = new Container;
        $container->instance('config', $config);

        $resolver = new ConnectionConfigResolver([]);
        $resolver->setContainer($container);

        $this->assertFalse($resolver->isTenancyBound());
        $this->assertNull($resolver->declaresGlobalTable('users'));

        $unboundConfiguration = $resolver->getSchemaConfiguration();
        $this->assertFalse($unboundConfiguration['tenancyBound']);
        $this->assertArrayNotHasKey('declaredGlobalTables', $unboundConfiguration);
        $this->assertNotContains('tenancy.schema.global_tables', $resolver->getConsumedKeys());

        $registrar = new TenantTablePolicyRegistrar($config);
        $registrar->registerGlobal('test', 'audit_events');
        $container->instance(TenancyManager::class, new stdClass);
        $container->instance(TenantTablePolicyRegistrar::class, $registrar);

        $boundResolver = new ConnectionConfigResolver([]);
        $boundResolver->setContainer($container);

        $this->assertTrue($boundResolver->isTenancyBound());
        $this->assertTrue($boundResolver->declaresGlobalTable('users'));
        $this->assertTrue($boundResolver->declaresGlobalTable('audit_events'));
        $this->assertFalse($boundResolver->declaresGlobalTable('posts'));

        $boundConfiguration = $boundResolver->getSchemaConfiguration();
        $this->assertTrue($boundConfiguration['tenancyBound']);
        $this->assertSame(['audit_events', 'users'], $boundConfiguration['declaredGlobalTables']);
        $this->assertContains('tenancy.schema.global_tables', $boundResolver->getConsumedKeys());
    }

    #[Test]
    public function itNormalizesConfiguredEnumReadsAcrossBackedValuesInstancesAndInvalidInput(): void
    {
        $config = new ConfigRepository([
            'passport' => [
                'string_store' => 'database',
                'enum_store' => KeyStore::Files,
                'invalid_store' => 'unknown',
                'wrong_type_store' => 123,
            ],
        ]);
        $container = new Container;
        $container->instance('config', $config);

        $resolver = new ConnectionConfigResolver([]);
        $resolver->setContainer($container);

        $this->assertSame([true, 'Database'], $resolver->getConfiguredEnum('passport.string_store', KeyStore::class));
        $this->assertSame([true, 'Files'], $resolver->getConfiguredEnum('passport.enum_store', KeyStore::class));
        $this->assertSame([true, null], $resolver->getConfiguredEnum('passport.invalid_store', KeyStore::class));
        $this->assertSame([true, null], $resolver->getConfiguredEnum('passport.wrong_type_store', KeyStore::class));
        $this->assertSame([false, null], $resolver->getConfiguredEnum('passport.missing_store', KeyStore::class));
        $this->assertContains('passport.string_store', $resolver->getConsumedKeys());
        $this->assertContains('passport.missing_store', $resolver->getConsumedKeys());
    }

    /**
     * Get the facts of a connection name, failing when they cannot be resolved.
     */
    private function connection(ConnectionConfigResolver $resolver, string $name): ConnectionConfig
    {
        $connection = $resolver->connection($name);

        $this->assertNotNull($connection, "The connection [{$name}] cannot be resolved.");

        return $connection;
    }
}
