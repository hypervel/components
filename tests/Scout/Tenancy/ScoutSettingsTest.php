<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Tenancy\ScoutSettingsTest;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TurbopufferEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Scout\Services\Turbopuffer\TurbopufferClient;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tests\Scout\Fixtures\PartitionedEngine;
use Hypervel\Tests\Scout\Fixtures\PartitionedSettingsEngine;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Endpoints\Indexes as MeilisearchIndexes;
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
        SoftDeleteScoutSettingsModel::$engine = null;
        SoftDeleteScoutSettingsModel::$readIndex = null;
    }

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

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testNormalizesMeilisearchReservedRule(): void
    {
        $engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
        $model = $this->initializeScout($engine);
        $wildcardRule = [
            'attributePatterns' => ['*'],
            'features' => [
                'facetSearch' => true,
                'filter' => ['equality' => false, 'comparison' => true],
            ],
        ];
        $unrelatedRule = [
            'attributePatterns' => ['category'],
            'features' => ['filter' => ['equality' => true]],
        ];
        $malformedRule = ['attributePatterns' => '__tenant_id'];

        $settings = Scout::prepareIndexSettings([
            'filterableAttributes' => [
                $wildcardRule,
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
                'attributePatterns' => [ScoutConfiguration::TENANT_FIELD],
                'features' => [
                    'facetSearch' => false,
                    'filter' => [
                        'equality' => true,
                        'comparison' => false,
                    ],
                ],
            ],
            $wildcardRule,
            [
                'attributePatterns' => ['category'],
                'features' => ['filter' => ['comparison' => true]],
            ],
            $unrelatedRule,
            $malformedRule,
        ], $settings['filterableAttributes']);
    }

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

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testNormalizesTurbopufferReservedFilterableAttribute(): void
    {
        $engine = new TurbopufferEngine(Double::for(TurbopufferClient::class)->strict());
        $model = $this->initializeScout($engine);

        $settings = Scout::prepareIndexSettings([
            'schema' => [
                'title' => ['type' => 'string', 'full_text_search' => true],
                ScoutConfiguration::TENANT_FIELD => ['type' => 'int', 'filterable' => false],
            ],
        ], $model, $engine, $model->indexableAs());

        $this->assertSame([
            'title' => ['type' => 'string', 'full_text_search' => true],
            ScoutConfiguration::TENANT_FIELD => ['type' => 'string', 'filterable' => true],
        ], $settings['schema']);
    }

    public function testRejectsMalformedExternalSettingsLists(): void
    {
        foreach ([
            [$this->algoliaEngine(), 'attributesForFaceting'],
            [new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict()), 'filterableAttributes'],
            [new TurbopufferEngine(Double::for(TurbopufferClient::class)->strict()), 'schema'],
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
            } catch (ScoutException $exception) {
                $this->assertStringContainsString($key, $exception->getMessage());
            }
        }
    }

    public function testRejectsSettingsPreparationWithoutFilterAttributeCapability(): void
    {
        $engine = Double::for(PartitionedEngine::class)->strict();
        $model = $this->initializeScout($engine);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage(ConfiguresFilterAttributes::class);

        Scout::prepareIndexSettings([], $model, $engine, $model->indexableAs());
    }

    public function testComposesWriteReadAndAdditionalIndexesAtSyncTimeWithoutMutatingConfig(): void
    {
        $synced = [];
        $engine = Double::for(AlgoliaEngine::class)->strict();
        $engine->expects('setOperationRunner')->returns($engine);
        $engine->expects('configureFilterAttribute')
            ->times(3)
            ->resolves(static fn (array $settings, string $attribute): array => [
                ...$settings,
                'attributesForFaceting' => ["filterOnly({$attribute})"],
            ]);
        $engine->expects('updateIndexSettings')
            ->times(3)
            ->resolves(static function (string $index, array $settings) use (&$synced): void {
                $synced[$index] = $settings;
            });

        $manager = $this->app->make(EngineManager::class);
        $manager->extend('algolia', static fn (): Engine => $engine);
        $manager->forgetEngine('algolia');

        ScoutSettingsModel::$engine = $engine;
        ScoutSettingsModel::$readIndex = 'app_scout_settings_read';
        config()->set('scout.prefix', 'app_');
        config()->set('scout.tenancy.models', [
            ScoutSettingsModel::class => [
                'indexes' => ['app_scout_settings_replica'],
            ],
        ]);
        config()->set('scout.algolia.index-settings', []);

        $this->artisan('scout:sync-index-settings', ['--driver' => 'algolia'])
            ->assertSuccessful();

        $this->assertSame([], config()->array('scout.algolia.index-settings'));
        $this->assertSame([
            'app_scout_settings_models' => ['attributesForFaceting' => ['filterOnly(__tenant_id)']],
            'app_scout_settings_read' => ['attributesForFaceting' => ['filterOnly(__tenant_id)']],
            'app_scout_settings_replica' => ['attributesForFaceting' => ['filterOnly(__tenant_id)']],
        ], $synced);
    }

    public function testSyncAndIndexCommandsConfigureSoftDeleteAndTenantFiltersForAllOwnedTargets(): void
    {
        $synced = [];
        $client = Double::for(MeilisearchClient::class)->strict();
        $client->expects('index')
            ->times(5)
            ->resolves(static function (string $name) use (&$synced): MeilisearchIndexes {
                $index = Double::for(MeilisearchIndexes::class)->strict();
                $index->expects('updateSettings')
                    ->times(1)
                    ->resolves(static function (array $settings) use (&$synced, $name): array {
                        $synced[] = ['index' => $name, 'settings' => $settings];

                        return [];
                    });

                return $index;
            });
        $client->expects('getIndex')
            ->times(2)
            ->resolves(static function (string $name): MeilisearchIndexes {
                $index = Double::for(MeilisearchIndexes::class)->strict();
                $index->expects('getUid')->times(1)->returns($name);

                return $index;
            });

        $engine = new MeilisearchEngine($client);
        $manager = $this->app->make(EngineManager::class);
        $manager->extend('meilisearch', static fn (): Engine => $engine);
        $manager->forgetEngine('meilisearch');

        $wildcardRule = [
            'attributePatterns' => ['*'],
            'features' => [
                'facetSearch' => true,
                'filter' => ['equality' => false, 'comparison' => true],
            ],
        ];
        $expectedTenantRule = [
            'attributePatterns' => [ScoutConfiguration::TENANT_FIELD],
            'features' => [
                'facetSearch' => false,
                'filter' => [
                    'equality' => true,
                    'comparison' => false,
                ],
            ],
        ];

        SoftDeleteScoutSettingsModel::$engine = $engine;
        SoftDeleteScoutSettingsModel::$readIndex = 'app_soft_delete_read';
        config()->set('scout.driver', 'meilisearch');
        config()->set('scout.prefix', 'app_');
        config()->set('scout.soft_delete', true);
        config()->set('scout.tenancy.models', [
            SoftDeleteScoutSettingsModel::class => [
                'indexes' => ['app_soft_delete_replica'],
            ],
        ]);
        config()->set('scout.meilisearch.index-settings', [
            'soft_delete_models' => [
                'filterableAttributes' => [$wildcardRule],
            ],
        ]);

        $callbackIndexes = [];
        Scout::prepareIndexSettingsUsing(function (array $settings, ?Model $model, Engine $engine, string $index) use (&$callbackIndexes): array {
            $this->assertNull($model);
            $callbackIndexes[] = $index;

            return $settings;
        });

        $this->artisan('scout:sync-index-settings', ['--driver' => 'meilisearch'])
            ->assertSuccessful();

        $this->artisan('scout:index', ['name' => 'soft_delete_models'])
            ->assertSuccessful();
        $this->artisan('scout:index', ['name' => 'soft_delete_read'])
            ->assertSuccessful();

        $expectedWriteSettings = [
            'filterableAttributes' => [
                $expectedTenantRule,
                '__soft_deleted',
                $wildcardRule,
            ],
        ];
        $expectedReadSettings = [
            'filterableAttributes' => [
                $expectedTenantRule,
                '__soft_deleted',
            ],
        ];

        $this->assertSame([
            ['index' => 'app_soft_delete_models', 'settings' => $expectedWriteSettings],
            ['index' => 'app_soft_delete_read', 'settings' => $expectedReadSettings],
            ['index' => 'app_soft_delete_replica', 'settings' => $expectedReadSettings],
            ['index' => 'app_soft_delete_models', 'settings' => $expectedWriteSettings],
            ['index' => 'app_soft_delete_read', 'settings' => $expectedReadSettings],
        ], $synced);

        $this->assertSame([
            'app_soft_delete_models',
            'app_soft_delete_read',
            'app_soft_delete_replica',
            'app_soft_delete_models',
            'app_soft_delete_read',
        ], $callbackIndexes);
    }

    public function testSyncAndIndexCommandsIsolateOwnershipByEngineIdentity(): void
    {
        $primary = $this->algoliaEngine();
        $secondary = Double::for(PartitionedSettingsEngine::class)->strict();
        $secondary->expects('setOperationRunner')->times(1)->returns($secondary);
        $secondary->expects('createIndex')->times(1)->with('app_soft_delete_models', [])->returns(null);
        $secondary->expects('updateIndexSettings')
            ->times(2)
            ->with('app_soft_delete_models', ['custom' => true]);

        $manager = $this->app->make(EngineManager::class);
        $manager->extend('secondary', static fn (): Engine => $secondary);
        $manager->forgetEngine('secondary');

        SoftDeleteScoutSettingsModel::$engine = $primary;
        config()->set('scout.prefix', 'app_');
        config()->set('scout.soft_delete', true);
        config()->set('scout.tenancy.models', [
            SoftDeleteScoutSettingsModel::class => [],
        ]);
        config()->set('scout.driver', 'secondary');
        config()->set('scout.secondary.index-settings', [
            'soft_delete_models' => ['custom' => true],
        ]);

        $this->artisan('scout:sync-index-settings', ['--driver' => 'secondary'])
            ->assertSuccessful();
        $this->artisan('scout:index', ['name' => 'soft_delete_models'])
            ->assertSuccessful();
    }

    #[DataProvider('algoliaAndMeilisearchDrivers')]
    public function testComposesEqualUnprefixedTargetUnderModelClassKey(
        string $driver,
    ): void {
        $engine = $this->externalEngine($driver);
        ScoutSettingsModel::$engine = $engine;
        ScoutSettingsModel::$readIndex = 'app_scout_settings_models';
        config()->set('scout.prefix', 'tenant_');
        config()->set('scout.tenancy.models', [
            ScoutSettingsModel::class => [],
        ]);

        [$indexes, $owners] = Scout::prepareSyncIndexSettings([], $engine);

        $this->assertSame([ScoutSettingsModel::class => []], $indexes);
        $this->assertArrayHasKey('app_scout_settings_models', $owners);
        $this->assertInstanceOf(ScoutSettingsModel::class, $owners['app_scout_settings_models']);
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

    public function testDoesNotDuplicateExistingEffectiveSettingsTargetsAndPreservesUnownedEntries(): void
    {
        $engine = $this->algoliaEngine();
        ScoutSettingsModel::$engine = $engine;
        config()->set('scout.prefix', 'app_');
        config()->set('scout.tenancy.models', [
            ScoutSettingsModel::class => [
                'indexes' => ['app_scout_settings_replica', 'app_42'],
            ],
        ]);
        $settings = [
            ScoutSettingsModel::class,
            'scout_settings_replica' => ['custom' => true],
            '42' => ['custom' => true],
            'standalone_global_index' => ['searchableAttributes' => ['title']],
        ];

        [$indexes] = Scout::prepareSyncIndexSettings($settings, $engine);

        $this->assertSame($settings, $indexes);
    }

    public function testPreparesRawAdditionalIndexSettingsThroughItsOwner(): void
    {
        $engine = $this->algoliaEngine();
        ScoutSettingsModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutSettingsModel::class => [
                'indexes' => ['hypervel_scout_settings_replica'],
            ],
        ]);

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

    public function testRejectsExistingNonSearchableClassSettingsKey(): void
    {
        $engine = $this->algoliaEngine();
        ScoutSettingsModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutSettingsModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(Searchable::class);

        Scout::prepareSyncIndexSettings([
            stdClass::class => [],
        ], $engine);
    }

    /**
     * Initialize Scout with one model and engine.
     */
    protected function initializeScout(Engine $engine): ScoutSettingsModel
    {
        ScoutSettingsModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutSettingsModel::class => [],
        ]);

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

class SoftDeleteScoutSettingsModel extends ScoutSettingsModel
{
    use SoftDeletes;

    public static ?Engine $engine = null;

    public static ?string $readIndex = null;

    public function indexableAs(): string
    {
        return 'app_soft_delete_models';
    }
}
