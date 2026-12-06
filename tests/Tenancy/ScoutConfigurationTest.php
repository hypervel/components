<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\ScoutConfigurationTest;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Tenancy\Integrations\Scout\ScoutConfiguration;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use Meilisearch\Client as MeilisearchClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Typesense\Client as TypesenseClient;

use function array_keys;

class ScoutConfigurationTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ScoutServiceProvider::class,
        ];
    }

    /**
     * Reset test-model engines.
     */
    protected function setUp(): void
    {
        parent::setUp();

        ScoutConfigurationModel::$engine = null;
        ScoutConfigurationOtherModel::$engine = null;
        ScoutConfigurationDistinctReadModel::$engine = null;
        ScoutConfigurationEmptyReadModel::$engine = null;
        ScoutConfigurationEqualUnprefixedModel::$engine = null;
    }

    /**
     * Assert the Searchable trait is the complete Scout model capability.
     */
    public function testAcceptsTraitOnlyModelDeclarations(): void
    {
        ScoutConfigurationModel::$engine = new NullEngine;
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [],
        ]);

        $this->assertNotInstanceOf(SearchableInterface::class, new ScoutConfigurationModel);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $configuration->validate();

        $this->assertSame(
            [ScoutConfigurationModel::class],
            array_keys($configuration->declaredModels()),
        );
        $this->assertSame(
            [
                'scout_configuration_models',
                'hypervel_scout_configuration_models',
            ],
            $configuration->indexesFor(ScoutConfigurationModel::class),
        );
    }

    /**
     * Assert model declarations use class-string keys.
     */
    public function testRejectsListFormModelDeclarations(): void
    {
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must name an Eloquent model class');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert declared models can be constructed by Scout.
     */
    public function testRejectsAbstractModelDeclarations(): void
    {
        config()->set('tenancy.scout.models', [
            ScoutConfigurationAbstractModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be instantiable');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert declared models use Scout's observer and macro concern.
     */
    public function testRejectsModelWithoutSearchableTrait(): void
    {
        $model = Double::for(ScoutConfigurationContractOnlyModel::class)->strict();
        $class = $model::class;
        config()->set('tenancy.scout.models', [$class => []]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(Searchable::class);

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert declared models share the database ownership rule.
     */
    public function testRejectsModelWithoutTenantScope(): void
    {
        config()->set('tenancy.scout.models', [
            ScoutConfigurationUnscopedModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(TenantScoped::class);

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert additional indexes are full effective names.
     */
    public function testRequiresAdditionalIndexesToIncludeScoutPrefix(): void
    {
        ScoutConfigurationModel::$engine = new NullEngine;
        config()->set('scout.prefix', 'app_');
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [
                'indexes' => ['deploys_replica'],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must include configured prefix [app_]');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert write and distinct read indexes are inferred before additional indexes.
     */
    public function testInfersEveryEffectiveModelIndex(): void
    {
        ScoutConfigurationDistinctReadModel::$engine = new NullEngine;
        config()->set('scout.prefix', 'app_');
        config()->set('tenancy.scout.models', [
            ScoutConfigurationDistinctReadModel::class => [
                'indexes' => ['app_archive'],
            ],
        ]);

        $this->assertSame(
            ['app_write', 'app_read', 'app_archive'],
            $this->app->make(ScoutConfiguration::class)->indexesFor(
                ScoutConfigurationDistinctReadModel::class,
            ),
        );
    }

    /**
     * Assert configured indexes do not repeat inferred targets.
     */
    public function testRejectsAdditionalIndexRepeatingInferredTarget(): void
    {
        ScoutConfigurationDistinctReadModel::$engine = new NullEngine;
        config()->set('scout.prefix', 'app_');
        config()->set('tenancy.scout.models', [
            ScoutConfigurationDistinctReadModel::class => [
                'indexes' => ['app_read'],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('repeats an index inferred');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert every inferred read target has a usable name.
     */
    public function testRejectsEmptyReadIndex(): void
    {
        ScoutConfigurationEmptyReadModel::$engine = new NullEngine;
        config()->set('tenancy.scout.models', [
            ScoutConfigurationEmptyReadModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must return a non-empty searchableAs() name',
        );

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert raw settings keys can address a distinct external read index.
     */
    #[DataProvider('algoliaAndMeilisearchDrivers')]
    public function testRequiresDistinctExternalReadIndexToIncludeScoutPrefix(
        string $driver,
    ): void {
        ScoutConfigurationDistinctReadModel::$engine = $this->externalEngine(
            $driver,
        );
        config()->set('scout.prefix', 'tenant_');
        config()->set('tenancy.scout.models', [
            ScoutConfigurationDistinctReadModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('distinct searchableAs() targets');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert Typesense does not apply Algolia and Meilisearch settings-key rules.
     */
    public function testAcceptsUnprefixedDistinctReadIndexForTypesense(): void
    {
        ScoutConfigurationDistinctReadModel::$engine = $this->externalEngine(
            'typesense',
        );
        config()->set('scout.prefix', 'tenant_');
        config()->set('tenancy.scout.models', [
            ScoutConfigurationDistinctReadModel::class => [],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $configuration->validate();

        $this->assertSame(
            ['app_write', 'app_read'],
            $configuration->indexesFor(
                ScoutConfigurationDistinctReadModel::class,
            ),
        );
    }

    /**
     * Assert a model-class settings key can address an equal unprefixed target.
     */
    #[DataProvider('algoliaAndMeilisearchDrivers')]
    public function testAcceptsEqualUnprefixedExternalReadAndWriteIndex(
        string $driver,
    ): void {
        ScoutConfigurationEqualUnprefixedModel::$engine = $this->externalEngine(
            $driver,
        );
        config()->set('scout.prefix', 'tenant_');
        config()->set('tenancy.scout.models', [
            ScoutConfigurationEqualUnprefixedModel::class => [],
        ]);

        $this->app->make(ScoutConfiguration::class)->validate();

        $this->assertSame(
            ['unprefixed_shared_index'],
            $this->app->make(ScoutConfiguration::class)->indexesFor(
                ScoutConfigurationEqualUnprefixedModel::class,
            ),
        );
    }

    /**
     * Return drivers whose settings command prefixes raw index keys.
     */
    public static function algoliaAndMeilisearchDrivers(): array
    {
        return [
            ['algolia'],
            ['meilisearch'],
        ];
    }

    /**
     * Assert every physical index has one model owner.
     */
    public function testRejectsDuplicateEffectiveIndexOwners(): void
    {
        ScoutConfigurationModel::$engine = new NullEngine;
        ScoutConfigurationOtherModel::$engine = new NullEngine;
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [
                'indexes' => ['hypervel_shared_index'],
            ],
            ScoutConfigurationOtherModel::class => [
                'indexes' => ['hypervel_shared_index'],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('is claimed by both');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert unsupported engines fail before external operations.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsUnsupportedEngineFamilies(): void
    {
        ScoutConfigurationModel::$engine = Double::for(Engine::class)->strict();
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [],
        ]);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage('uses unsupported engine');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert direct credentials expose only declared models.
     */
    public function testRejectsUndeclaredCredentialModels(): void
    {
        ScoutConfigurationModel::$engine = $this->algoliaEngine();
        ScoutConfigurationOtherModel::$engine = $this->algoliaEngine();
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('tenancy.scout.credentials.models', [
            ScoutConfigurationOtherModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must also be declared');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert credential exposure checks model ownership rather than index ownership.
     */
    public function testRejectsUndeclaredCredentialModelSharingDeclaredIndex(): void
    {
        ScoutConfigurationModel::$engine = $this->algoliaEngine();
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('tenancy.scout.credentials.models', [
            ScoutConfigurationCollidingCredentialModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must also be declared');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert local engines cannot issue direct-search credentials.
     */
    public function testRejectsLocalCredentialEngine(): void
    {
        ScoutConfigurationModel::$engine = new NullEngine;
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('tenancy.scout.credentials.models', [
            ScoutConfigurationModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must use Algolia, Meilisearch, or Typesense');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert one credential cannot span external services.
     */
    public function testRejectsMixedCredentialEngineFamilies(): void
    {
        ScoutConfigurationModel::$engine = $this->algoliaEngine();
        ScoutConfigurationOtherModel::$engine = new MeilisearchEngine(
            Double::for(MeilisearchClient::class)->strict(),
        );
        config()->set('tenancy.scout.models', [
            ScoutConfigurationModel::class => [],
            ScoutConfigurationOtherModel::class => [],
        ]);
        config()->set('tenancy.scout.credentials.models', [
            ScoutConfigurationModel::class,
            ScoutConfigurationOtherModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('one external engine');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Assert credential expiry is always bounded.
     */
    public function testRejectsNonPositiveCredentialTtl(): void
    {
        config()->set('tenancy.scout.credentials.ttl_seconds', 0);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be a positive integer');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    /**
     * Create an Algolia engine without external I/O.
     */
    protected function algoliaEngine(): AlgoliaEngine
    {
        return new AlgoliaEngine(Double::for(SearchClient::class)->strict());
    }

    /**
     * Create a supported external engine without external I/O.
     */
    protected function externalEngine(string $driver): Engine
    {
        return match ($driver) {
            'algolia' => $this->algoliaEngine(),
            'meilisearch' => new MeilisearchEngine(
                Double::for(MeilisearchClient::class)->strict(),
            ),
            'typesense' => new TypesenseEngine(
                Double::for(TypesenseClient::class)->strict(),
                250,
            ),
        };
    }
}

class ScoutConfigurationModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    public function indexableAs(): string
    {
        return 'scout_configuration_models';
    }
}

class ScoutConfigurationOtherModel extends ScoutConfigurationModel
{
    public static ?Engine $engine = null;

    public function indexableAs(): string
    {
        return 'scout_configuration_other_models';
    }
}

class ScoutConfigurationDistinctReadModel extends ScoutConfigurationModel
{
    public static ?Engine $engine = null;

    public function indexableAs(): string
    {
        return 'app_write';
    }

    public function searchableAs(): string
    {
        return 'app_read';
    }
}

class ScoutConfigurationEmptyReadModel extends ScoutConfigurationModel
{
    public static ?Engine $engine = null;

    public function searchableAs(): string
    {
        return '';
    }
}

class ScoutConfigurationEqualUnprefixedModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    public function searchableAs(): string
    {
        return 'unprefixed_shared_index';
    }
}

class ScoutConfigurationCollidingCredentialModel extends ScoutConfigurationModel
{
}

abstract class ScoutConfigurationContractOnlyModel extends Model implements SearchableInterface
{
    public static function search(?string $query = '', ?Closure $callback = null): Builder
    {
        throw new LogicException('Model validation must not run a search.');
    }
}

abstract class ScoutConfigurationAbstractModel extends Model
{
    use Searchable;
    use TenantScoped;
}

class ScoutConfigurationUnscopedModel extends Model
{
    use Searchable;
}
