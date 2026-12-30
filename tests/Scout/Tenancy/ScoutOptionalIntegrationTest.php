<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\Integrations\Tenancy\TenantModelObserver;
use Hypervel\Scout\Integrations\Tenancy\TenantScoutIndexPurger;
use Hypervel\Scout\ModelObserver;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\TestCase as TestbenchTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Meilisearch\Client as MeilisearchClient;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function is_array;
use function iterator_to_array;

class ScoutOptionalIntegrationTest extends TestbenchTestCase
{
    use VerifiesDoubles;

    protected function getPackageProviders(Application $app): array
    {
        $provided = $this->providedData()[0] ?? null;

        if (is_array($provided)) {
            return $provided;
        }

        return match ($this->name()) {
            'testInstalledScoutPackageDoesNotActivateWithoutItsProvider' => [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ],
            'testScoutRunsNormallyWithoutTenancyProvider' => [
                ScoutServiceProvider::class,
            ],
            default => [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                ScoutServiceProvider::class,
            ],
        };
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->name() === 'testInitializesBeforeEarlyConsumerInEitherProviderOrder') {
            ScoutOrderTestModel::$engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
            EarlyScoutConsumerProvider::$observedObserverClass = null;
            EarlyScoutConsumerProvider::$cleanerClasses = [];
            EarlyScoutConsumerProvider::$builderRejectedMissingTenant = false;
            $app->make('config')->set('scout.tenancy.models', [
                ScoutOrderTestModel::class => [],
            ]);
        }
    }

    protected function tearDown(): void
    {
        ScoutOrderTestModel::$engine = null;

        parent::tearDown();
    }

    public function testInstalledScoutPackageDoesNotActivateWithoutItsProvider(): void
    {
        $this->assertFalse(
            $this->app->providerIsLoaded(ScoutServiceProvider::class),
        );
        $this->assertSame(
            [],
            iterator_to_array(
                $this->app->tagged(TenantExternalStateCleaner::TAG),
            ),
        );
    }

    public function testScoutRunsNormallyWithoutTenancyProvider(): void
    {
        $observer = $this->app->make(ModelObserver::class);

        $this->assertSame(ModelObserver::class, $observer::class);
        $this->assertSame(
            ScoutConfiguration::DEFAULT_CREDENTIAL_TTL_SECONDS,
            config()->integer('scout.tenancy.credentials.ttl_seconds'),
        );

        $engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
        $builder = new Builder(new ScoutOrderTestModel, 'release');

        Scout::prepareBuilder($builder, $engine);

        $this->assertSame([], $builder->wheres);
    }

    /**
     * @param list<class-string<ServiceProvider>> $providers
     */
    #[DataProvider('providerOrders')]
    public function testInitializesBeforeEarlyConsumerInEitherProviderOrder(array $providers): void
    {
        $this->assertSame(TenantModelObserver::class, EarlyScoutConsumerProvider::$observedObserverClass);
        $this->assertContains(TenantScoutIndexPurger::class, EarlyScoutConsumerProvider::$cleanerClasses);
        $this->assertTrue(EarlyScoutConsumerProvider::$builderRejectedMissingTenant);
        $this->assertCount(1, iterator_to_array($this->app->tagged(TenantExternalStateCleaner::TAG)));
    }

    /**
     * Provide both provider registration orders with an early consumer first.
     *
     * @return iterable<string, array{list<class-string<ServiceProvider>>}>
     */
    public static function providerOrders(): iterable
    {
        yield 'scout before tenancy' => [[
            EarlyScoutConsumerProvider::class,
            DomainParserServiceProvider::class,
            ScoutServiceProvider::class,
            TenancyServiceProvider::class,
        ]];
        yield 'tenancy before scout' => [[
            EarlyScoutConsumerProvider::class,
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            ScoutServiceProvider::class,
        ]];
    }
}

class EarlyScoutConsumerProvider extends ServiceProvider
{
    public static ?string $observedObserverClass = null;

    /**
     * @var list<class-string>
     */
    public static array $cleanerClasses = [];

    public static bool $builderRejectedMissingTenant = false;

    public function boot(): void
    {
        self::$observedObserverClass = $this->app->make(ModelObserver::class)::class;
        self::$cleanerClasses = array_map(
            static fn (object $cleaner): string => $cleaner::class,
            iterator_to_array($this->app->tagged(TenantExternalStateCleaner::TAG)),
        );

        try {
            Scout::prepareBuilder(
                new Builder(new ScoutOrderTestModel, 'release'),
                (new ScoutOrderTestModel)->searchableUsing(),
            );
        } catch (TenantContextMissingException) {
            self::$builderRejectedMissingTenant = true;
        }
    }
}

class ScoutOrderTestModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }
}
