<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\ScoutSettingsTest;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Tenancy\Integrations\Scout\ScoutConfiguration;
use Hypervel\Tenancy\Integrations\Scout\ScoutIntegration;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Meilisearch\Client as MeilisearchClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Typesense\Client as TypesenseClient;

class ScoutSettingsTest extends TestCase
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

        ScoutSettingsModel::$engine = null;
        ScoutSettingsModel::$readIndex = null;
    }

    /**
     * Assert Algolia receives one authoritative reserved facet.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testNormalizesAlgoliaReservedFacet(): void
    {
        $engine = $this->algoliaEngine();
        $model = $this->initializeScout($engine);

        $settings = Scout::prepareIndexSettings([
            'attributesForFaceting' => [
                'category',
                ScoutConfiguration::TENANT_FIELD,
                'filterOnly(__tenant_id)',
                'searchable(afterDistinct(filterOnly(__tenant_id)))',
                'searchable(category)',
            ],
        ], $model, $engine, $model->indexableAs());

        $this->assertSame([
            'category',
            'searchable(category)',
            'filterOnly(__tenant_id)',
        ], $settings['attributesForFaceting']);
    }

    /**
     * Assert Meilisearch receives one authoritative granular rule.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testNormalizesMeilisearchReservedRule(): void
    {
        $engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
        $model = $this->initializeScout($engine);
        $unrelatedRule = [
            'attributePatterns' => ['category'],
            'features' => ['filter' => ['equality' => true]],
        ];
        $malformedRule = ['attributePatterns' => '__tenant_id'];

        $settings = Scout::prepareIndexSettings([
            'filterableAttributes' => [
                ScoutConfiguration::TENANT_FIELD,
                [
                    'attributePatterns' => [
                        ScoutConfiguration::TENANT_FIELD,
                        'category',
                    ],
                    'features' => ['filter' => ['comparison' => true]],
                ],
                [
                    'attributePatterns' => [
                        ScoutConfiguration::TENANT_FIELD,
                    ],
                    'features' => [],
                ],
                $unrelatedRule,
                $malformedRule,
            ],
        ], $model, $engine, $model->indexableAs());

        $this->assertSame([
            [
                'attributePatterns' => ['category'],
                'features' => ['filter' => ['comparison' => true]],
            ],
            $unrelatedRule,
            $malformedRule,
            [
                'attributePatterns' => [ScoutConfiguration::TENANT_FIELD],
                'features' => [
                    'facetSearch' => false,
                    'filter' => [
                        'equality' => true,
                        'comparison' => false,
                    ],
                ],
            ],
        ], $settings['filterableAttributes']);
    }

    /**
     * Assert Typesense replaces only the literal reserved field.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testNormalizesTypesenseLiteralReservedField(): void
    {
        $engine = new TypesenseEngine(Double::for(TypesenseClient::class)->strict(), 1_000);
        $model = $this->initializeScout($engine);
        $regexField = ['name' => '__tenant_.*', 'type' => 'string'];

        $settings = Scout::prepareIndexSettings([
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => ScoutConfiguration::TENANT_FIELD, 'type' => 'int32'],
                $regexField,
                'malformed',
            ],
        ], $model, $engine, $model->indexableAs());

        $this->assertSame([
            ['name' => 'name', 'type' => 'string'],
            $regexField,
            'malformed',
            ['name' => ScoutConfiguration::TENANT_FIELD, 'type' => 'string'],
        ], $settings['fields']);
    }

    /**
     * Assert Typesense does not invent a missing or malformed fields list.
     */
    public function testLeavesMissingOrMalformedTypesenseFieldsUntouched(): void
    {
        $engine = new TypesenseEngine(Double::for(TypesenseClient::class)->strict(), 1_000);
        $model = $this->initializeScout($engine);

        foreach ([[], ['fields' => 'invalid']] as $settings) {
            $this->assertSame(
                $settings,
                Scout::prepareIndexSettings(
                    $settings,
                    $model,
                    $engine,
                    $model->indexableAs(),
                ),
            );
        }
    }

    /**
     * Assert malformed list settings fail before deployment.
     */
    public function testRejectsMalformedExternalSettingsLists(): void
    {
        foreach ([
            [$this->algoliaEngine(), 'attributesForFaceting'],
            [new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict()), 'filterableAttributes'],
        ] as [$engine, $key]) {
            $model = $this->initializeScout($engine);

            try {
                Scout::prepareIndexSettings(
                    [$key => 'invalid'],
                    $model,
                    $engine,
                    $model->indexableAs(),
                );
                $this->fail("Scout accepted malformed [{$key}] settings.");
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString($key, $exception->getMessage());
            }
        }
    }

    /**
     * Assert Scout's settings maps gain missing model-owned indexes.
     */
    public function testComposesWriteReadAndAdditionalIndexesIntoNativeSettings(): void
    {
        $engine = $this->algoliaEngine();
        ScoutSettingsModel::$engine = $engine;
        ScoutSettingsModel::$readIndex = 'app_scout_settings_read';
        config()->set('scout.prefix', 'app_');
        config()->set('tenancy.scout.models', [
            ScoutSettingsModel::class => [
                'indexes' => ['app_scout_settings_replica'],
            ],
        ]);
        config()->set('scout.algolia.index-settings', []);

        $this->app->make(ScoutIntegration::class)->initialize();

        $this->assertSame([
            ScoutSettingsModel::class => [],
            'app_scout_settings_read' => [],
            'app_scout_settings_replica' => [],
        ], config()->array('scout.algolia.index-settings'));
    }

    /**
     * Assert equal unprefixed read and write targets use the model-class key.
     */
    #[DataProvider('algoliaAndMeilisearchDrivers')]
    public function testComposesEqualUnprefixedTargetUnderModelClassKey(
        string $driver,
    ): void {
        ScoutSettingsModel::$engine = $this->externalEngine($driver);
        ScoutSettingsModel::$readIndex = 'app_scout_settings_models';
        config()->set('scout.prefix', 'tenant_');
        config()->set('tenancy.scout.models', [
            ScoutSettingsModel::class => [],
        ]);
        config()->set("scout.{$driver}.index-settings", []);

        $this->app->make(ScoutIntegration::class)->initialize();

        $this->assertSame([
            ScoutSettingsModel::class => [],
        ], config()->array("scout.{$driver}.index-settings"));
    }

    /**
     * Return drivers whose settings command supports model-class keys.
     */
    public static function algoliaAndMeilisearchDrivers(): array
    {
        return [
            ['algolia'],
            ['meilisearch'],
        ];
    }

    /**
     * Assert Typesense prepares a distinct read target from its concrete model.
     */
    public function testPreparesDistinctTypesenseReadTargetWithoutSettingsEntry(): void
    {
        $engine = new TypesenseEngine(
            Double::for(TypesenseClient::class)->strict(),
            1_000,
        );
        ScoutSettingsModel::$readIndex = 'unprefixed_read';
        $model = $this->initializeScout($engine);

        $settings = Scout::prepareIndexSettings(
            ['fields' => [['name' => 'name', 'type' => 'string']]],
            $model,
            $engine,
            $model->searchableAs(),
        );

        $this->assertSame([
            ['name' => 'name', 'type' => 'string'],
            ['name' => ScoutConfiguration::TENANT_FIELD, 'type' => 'string'],
        ], $settings['fields']);
    }

    /**
     * Assert existing list and associative settings remain their sole owner.
     */
    public function testDoesNotDuplicateExistingEffectiveSettingsTargets(): void
    {
        $engine = $this->algoliaEngine();
        ScoutSettingsModel::$engine = $engine;
        config()->set('scout.prefix', 'app_');
        config()->set('tenancy.scout.models', [
            ScoutSettingsModel::class => [
                'indexes' => ['app_scout_settings_replica'],
            ],
        ]);
        $settings = [
            ScoutSettingsModel::class,
            'scout_settings_replica' => ['custom' => true],
        ];
        config()->set('scout.algolia.index-settings', $settings);

        $this->app->make(ScoutIntegration::class)->initialize();

        $this->assertSame(
            $settings,
            config()->array('scout.algolia.index-settings'),
        );
    }

    /**
     * Assert raw additional settings resolve back to their declared owner.
     */
    public function testPreparesRawAdditionalIndexSettingsThroughItsOwner(): void
    {
        $engine = $this->algoliaEngine();
        ScoutSettingsModel::$engine = $engine;
        config()->set('tenancy.scout.models', [
            ScoutSettingsModel::class => [
                'indexes' => ['hypervel_scout_settings_replica'],
            ],
        ]);
        $this->app->make(ScoutIntegration::class)->initialize();

        $settings = Scout::prepareIndexSettings(
            ['attributesForFaceting' => ['category']],
            null,
            $engine,
            'hypervel_scout_settings_replica',
        );

        $this->assertSame([
            'category',
            'filterOnly(__tenant_id)',
        ], $settings['attributesForFaceting']);
    }

    /**
     * Assert settings outside declared tenant ownership remain untouched.
     */
    public function testLeavesUnownedAndUnscopedSettingsUntouched(): void
    {
        $engine = $this->algoliaEngine();
        $this->initializeScout($engine);
        $settings = [
            'attributesForFaceting' => ['category'],
            'custom' => ['nested' => true],
        ];

        $this->assertSame(
            $settings,
            Scout::prepareIndexSettings(
                $settings,
                null,
                $engine,
                'application_owned_index',
            ),
        );
        $this->assertSame(
            $settings,
            Scout::prepareIndexSettings(
                $settings,
                new UnscopedScoutSettingsModel,
                $engine,
                'unscoped_models',
            ),
        );
    }

    /**
     * Assert an existing non-model class cannot masquerade as an index key.
     */
    public function testRejectsExistingNonSearchableClassSettingsKey(): void
    {
        ScoutSettingsModel::$engine = $this->algoliaEngine();
        config()->set('tenancy.scout.models', [
            ScoutSettingsModel::class => [],
        ]);
        config()->set('scout.algolia.index-settings', [
            stdClass::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(Searchable::class);

        $this->app->make(ScoutIntegration::class)->initialize();
    }

    /**
     * Initialize Scout with one model and engine.
     */
    protected function initializeScout(Engine $engine): ScoutSettingsModel
    {
        ScoutSettingsModel::$engine = $engine;
        config()->set('tenancy.scout.models', [
            ScoutSettingsModel::class => [],
        ]);
        $this->app->make(ScoutIntegration::class)->initialize();

        return new ScoutSettingsModel;
    }

    /**
     * Create an Algolia engine without external I/O.
     */
    protected function algoliaEngine(): AlgoliaEngine
    {
        return new AlgoliaEngine(Double::for(SearchClient::class)->strict());
    }

    /**
     * Create a settings-capable engine without external I/O.
     */
    protected function externalEngine(string $driver): Engine
    {
        return match ($driver) {
            'algolia' => $this->algoliaEngine(),
            'meilisearch' => new MeilisearchEngine(
                Double::for(MeilisearchClient::class)->strict(),
            ),
        };
    }
}

class ScoutSettingsModel extends Model
{
    use Searchable {
        searchableAs as protected defaultSearchableAs;
    }
    use TenantScoped;

    public static ?Engine $engine = null;

    public static ?string $readIndex = null;

    /**
     * Return the model's search engine.
     */
    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    /**
     * Return the model's search target.
     */
    public function searchableAs(): string
    {
        return static::$readIndex ?? $this->defaultSearchableAs();
    }

    /**
     * Return the model's search index.
     */
    public function indexableAs(): string
    {
        return 'app_scout_settings_models';
    }
}

class UnscopedScoutSettingsModel extends Model
{
    use Searchable;
}
