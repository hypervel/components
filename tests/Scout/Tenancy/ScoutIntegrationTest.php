<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Tenancy\ScoutIntegrationTest;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\Jobs\MakeSearchable;
use Hypervel\Scout\Jobs\RemoveFromSearch;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Scout\Fixtures\FilterDeleteEngine;
use Hypervel\Tests\Scout\Fixtures\PartitionedSettingsEngine;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Endpoints\Indexes as MeilisearchIndexes;
use PHPUnit\Framework\Attributes\Group;
use Typesense\Client as TypesenseClient;

use function array_push;
use function usort;

class ScoutIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    private const string TENANT_KEY = '018f89b4-8c37-7af8-a207-cc7ca9781391';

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
     * Reset the test model's engine.
     */
    protected function setUp(): void
    {
        parent::setUp();

        ScoutIntegrationModel::$engine = null;
        ScoutUnscopedIntegrationModel::$engine = null;
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testPreparesExternalBuilderForCurrentTenant(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $queryCallback = static fn (): null => null;
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where('status', 'active')
            ->where(ScoutConfiguration::TENANT_FIELD, self::TENANT_KEY)
            ->where(ScoutConfiguration::TENANT_FIELD, self::TENANT_KEY)
            ->query($queryCallback);

        Scout::prepareBuilder($builder, $engine);

        $this->assertSame([
            [
                'field' => 'status',
                'operator' => '=',
                'value' => 'active',
            ],
            [
                'field' => ScoutConfiguration::TENANT_FIELD,
                'operator' => '=',
                'value' => self::TENANT_KEY,
            ],
        ], $builder->wheres);
        $this->assertSame($queryCallback, $builder->queryCallback);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsConflictingTenantEquality(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where(
                ScoutConfiguration::TENANT_FIELD,
                '018f89b4-8c37-7af8-a207-cc7ca9781392',
            );

        $this->expectException(TenantMismatchException::class);

        Scout::prepareBuilder($builder, $engine);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testReexecutingPreparedBuilderForAnotherTenantFailsWithFreshSearchRemediation(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $builder = new Builder(new ScoutIntegrationModel, 'release');
        Scout::prepareBuilder($builder, $engine);
        $this->establishTenant('018f89b4-8c37-7af8-a207-cc7ca9781392');

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('build a fresh search for each tenant');

        Scout::prepareBuilder($builder, $engine);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsNonEqualityTenantFilter(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where(ScoutConfiguration::TENANT_FIELD, '!=', self::TENANT_KEY);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage('exactly one [__tenant_id] equality');

        Scout::prepareBuilder($builder, $engine);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsSetValuedTenantFilters(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();

        foreach (['whereIn', 'whereNotIn'] as $method) {
            $builder = new Builder(new ScoutIntegrationModel, 'release');
            $builder->{$method}(
                ScoutConfiguration::TENANT_FIELD,
                [self::TENANT_KEY],
            );

            try {
                Scout::prepareBuilder($builder, $engine);
                $this->fail("Scout [{$method}] accepted the reserved tenant field.");
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(
                    'exactly one [__tenant_id] equality',
                    $exception->getMessage(),
                );
            }
        }
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRawCallbacksRequireTenantScopeBypass(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $callback = static fn (): array => [];
        $builder = new Builder(new ScoutIntegrationModel, 'release', $callback);

        try {
            Scout::prepareBuilder($builder, $engine);
            $this->fail('Scout accepted a raw callback in tenant scope.');
        } catch (TenantScoutException $exception) {
            $this->assertStringContainsString(
                'raw engine callback',
                $exception->getMessage(),
            );
        }

        $this->app->make(TenancyManager::class)->withoutTenantScope(
            function () use ($builder, $engine): void {
                Scout::prepareBuilder($builder, $engine);

                $this->assertSame([], $builder->wheres);
            },
        );
    }

    public function testExternalSearchRequiresTenantContext(): void
    {
        $engine = $this->initializeExternalScout();

        $this->expectException(TenantContextMissingException::class);

        Scout::prepareBuilder(
            new Builder(new ScoutIntegrationModel, 'release'),
            $engine,
        );
    }

    public function testLocalEngineDoesNotRequireDeclarationOrContext(): void
    {
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where('status', 'active');
        $engine = new NullEngine;

        Scout::prepareBuilder($builder, $engine);

        $this->assertSame([
            [
                'field' => 'status',
                'operator' => '=',
                'value' => 'active',
            ],
        ], $builder->wheres);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testUndeclaredExternalModelFailsLoudly(): void
    {
        $engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
        ScoutIntegrationModel::$engine = $engine;
        $model = (new ScoutIntegrationModel)->setRawAttributes([
            'tenant_id' => self::TENANT_KEY,
        ], true);

        foreach ([
            static fn () => Scout::prepareBuilder(
                new Builder($model, 'release'),
                $engine,
            ),
            static fn () => Scout::prepareSearchableDocument(
                [],
                $model,
                $engine,
            ),
            static fn () => Scout::guardModelFlush($model, $engine, true),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Scout accepted an undeclared tenant model.');
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(
                    'conventional Models directory nor declared',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testUnscopedExternalModelIsNotChanged(): void
    {
        $engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
        ScoutUnscopedIntegrationModel::$engine = $engine;
        $model = new ScoutUnscopedIntegrationModel;
        $builder = (new Builder($model, 'release'))->where(
            'status',
            'active',
        );
        $document = ['name' => 'Release'];

        Scout::prepareBuilder($builder, $engine);

        $this->assertCount(1, $builder->wheres);
        $this->assertSame(
            $document,
            Scout::prepareSearchableDocument(
                $document,
                $model,
                $engine,
            ),
        );
        Scout::guardModelFlush($model, $engine, false);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testExternalDocumentOwnerCannotBeOmittedOrSpoofed(): void
    {
        $engine = $this->initializeExternalScout();
        $model = (new ScoutIntegrationModel)->setRawAttributes([
            'tenant_id' => self::TENANT_KEY,
        ], true);

        $document = Scout::prepareSearchableDocument([
            'name' => 'Release',
            ScoutConfiguration::TENANT_FIELD => 'spoofed',
        ], $model, $engine);

        $this->assertSame(self::TENANT_KEY, $document[ScoutConfiguration::TENANT_FIELD]);

        foreach ([null, '', 42] as $tenantKey) {
            $model->setRawAttributes(['tenant_id' => $tenantKey], true);

            try {
                Scout::prepareSearchableDocument([], $model, $engine);
                $this->fail('Scout accepted a document without a valid tenant owner.');
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(
                    'non-empty string [tenant_id]',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testLocalDocumentIsNotStamped(): void
    {
        $document = ['name' => 'Release'];

        $this->assertSame(
            $document,
            Scout::prepareSearchableDocument(
                $document,
                new ScoutIntegrationModel,
                new NullEngine,
            ),
        );
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testExternalFlushRequiresForceOrTenantScopeBypass(): void
    {
        $engine = $this->initializeExternalScout();
        $model = new ScoutIntegrationModel;

        try {
            Scout::guardModelFlush($model, $engine, false);
            $this->fail('Scout accepted an unforced shared-index flush.');
        } catch (TenantScoutException $exception) {
            $this->assertStringContainsString(
                'would flush its shared index',
                $exception->getMessage(),
            );
        }

        Scout::guardModelFlush($model, $engine, true);

        $this->app->make(TenancyManager::class)->withoutTenantScope(
            static fn () => Scout::guardModelFlush($model, $engine, false),
        );

        Scout::guardModelFlush($model, new NullEngine, false);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsEngineWithoutPreparesPartitionedSearchBeforeDispatching(): void
    {
        $engine = Double::for(FilterDeleteEngine::class)->strict();
        ScoutIntegrationModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutIntegrationModel::class => [],
        ]);
        $this->establishTenant();

        $model = (new ScoutIntegrationModel)->setRawAttributes([
            'id' => 1,
            'tenant_id' => self::TENANT_KEY,
        ], true);
        $models = new EloquentCollection([$model]);

        foreach ([
            static fn () => $model->searchableSync(),
            static fn () => $model->unsearchableSync(),
            static fn () => (new MakeSearchable($models))->handle(),
            static fn () => (new RemoveFromSearch($models))->handle(),
            static fn () => ScoutIntegrationModel::search('release')->raw(),
            static fn () => ScoutIntegrationModel::search('release')->paginate(),
            static fn () => ScoutIntegrationModel::removeAllFromSearch(force: true),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Scout dispatched a tenant operation to an unpartitioned engine.');
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(PreparesPartitionedSearch::class, $exception->getMessage());
            }
        }

        $engine->unused();
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testAppCallbacksRunBeforeTenancyAndCannotWeakenIsolation(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $model = (new ScoutIntegrationModel)->setRawAttributes([
            'id' => 1,
            'tenant_id' => self::TENANT_KEY,
        ], true);

        Scout::prepareBuilderUsing(static function (Builder $builder): void {
            $builder->where('account_id', 7);
        });
        $builder = new Builder($model, 'release');
        Scout::prepareBuilder($builder, $engine);
        $this->assertSame([
            ['field' => 'account_id', 'operator' => '=', 'value' => 7],
            ['field' => ScoutConfiguration::TENANT_FIELD, 'operator' => '=', 'value' => self::TENANT_KEY],
        ], $builder->wheres);

        Scout::prepareBuilderUsing(static function (Builder $builder): void {
            $builder->where(ScoutConfiguration::TENANT_FIELD, '018f89b4-8c37-7af8-a207-cc7ca9781392');
        });
        try {
            Scout::prepareBuilder(new Builder($model, 'release'), $engine);
            $this->fail('App builder callback overrode the tenant filter.');
        } catch (TenantMismatchException) {
        }

        Scout::prepareSearchableDocumentUsing(static function (array $document): array {
            $document['custom'] = true;
            $document[ScoutConfiguration::TENANT_FIELD] = 'spoofed';

            return $document;
        });
        $document = Scout::prepareSearchableDocument(['name' => 'Release'], $model, $engine);
        $this->assertTrue($document['custom']);
        $this->assertSame(self::TENANT_KEY, $document[ScoutConfiguration::TENANT_FIELD]);

        Scout::prepareIndexSettingsUsing(static function (array $settings): array {
            $settings['filterableAttributes'] = ['category', ScoutConfiguration::TENANT_FIELD];

            return $settings;
        });
        $settings = Scout::prepareIndexSettings([], $model, $engine, $model->indexableAs());
        $this->assertSame([
            [
                'attributePatterns' => [ScoutConfiguration::TENANT_FIELD],
                'features' => [
                    'facetSearch' => false,
                    'filter' => ['equality' => true, 'comparison' => false],
                ],
            ],
            'category',
        ], $settings['filterableAttributes']);

        $appFlushSawModel = false;
        Scout::guardModelFlushUsing(static function () use (&$appFlushSawModel): void {
            $appFlushSawModel = true;
        });
        try {
            Scout::guardModelFlush($model, $engine, false);
            $this->fail('App flush callback bypassed Tenancy flush protection.');
        } catch (TenantScoutException) {
            $this->assertTrue($appFlushSawModel);
        }
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testTypesenseTenantSearchForcesFilterCuratedHits(): void
    {
        $engine = new TypesenseEngine(Double::for(TypesenseClient::class)->strict(), 1_000);
        ScoutIntegrationModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutIntegrationModel::class => [],
        ]);
        $this->establishTenant();

        Scout::prepareBuilderUsing(static function (Builder $builder): void {
            $builder->options['filter_curated_hits'] = false;
        });

        $tenantBuilder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->options(['pinned_hits' => '99:1', 'filter_curated_hits' => false]);
        Scout::prepareBuilder($tenantBuilder, $engine);

        $this->assertTrue($tenantBuilder->options['filter_curated_hits']);
        $this->assertSame('99:1', $tenantBuilder->options['pinned_hits']);

        $bypassedBuilder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->options(['filter_curated_hits' => false]);
        $this->app->make(TenancyManager::class)->withoutTenantScope(
            static fn () => Scout::prepareBuilder($bypassedBuilder, $engine),
        );
        $this->assertFalse($bypassedBuilder->options['filter_curated_hits']);

        $unscopedBuilder = (new Builder(new ScoutUnscopedIntegrationModel, 'release'))
            ->options(['filter_curated_hits' => false]);
        Scout::prepareBuilder($unscopedBuilder, $engine);
        $this->assertFalse($unscopedBuilder->options['filter_curated_hits']);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testScoutImportIndexesOnlyCurrentTenantStampedDocuments(): void
    {
        Schema::create('scout_integration_models', static function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('name');
        });

        try {
            $otherTenantKey = '018f89b4-8c37-7af8-a207-cc7ca9781392';
            DB::table('scout_integration_models')->insert([
                ['id' => 1, 'tenant_id' => self::TENANT_KEY, 'name' => 'Alpha'],
                ['id' => 2, 'tenant_id' => $otherTenantKey, 'name' => 'Foreign'],
                ['id' => 3, 'tenant_id' => self::TENANT_KEY, 'name' => 'Beta'],
            ]);

            $indexed = [];
            $seenTenants = [];
            $tenancy = $this->app->make(TenancyManager::class);
            $client = Double::for(MeilisearchClient::class)->strict();
            $index = Double::for(MeilisearchIndexes::class)->strict();
            $client->expects('index')->times(2)->with('hypervel_scout_integration_models')->returns($index);
            $index->expects('addDocuments')->times(2)->resolves(
                static function (array $documents) use (&$indexed, &$seenTenants, $tenancy): array {
                    $seenTenants[] = $tenancy->tenantKey();
                    array_push($indexed, ...$documents);

                    return [];
                },
            );

            ScoutIntegrationModel::$engine = new MeilisearchEngine($client);
            config()->set('scout.tenancy.models', [
                ScoutIntegrationModel::class => [],
            ]);
            $this->establishTenant();

            $this->artisan('scout:import', [
                'model' => ScoutIntegrationModel::class,
                '--chunk' => 1,
            ])->assertExitCode(0);

            $this->assertSame([self::TENANT_KEY, self::TENANT_KEY], $seenTenants);
            usort($indexed, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

            $this->assertSame([
                [
                    'id' => 1,
                    'tenant_id' => self::TENANT_KEY,
                    'name' => 'Alpha',
                    ScoutConfiguration::TENANT_FIELD => self::TENANT_KEY,
                ],
                [
                    'id' => 3,
                    'tenant_id' => self::TENANT_KEY,
                    'name' => 'Beta',
                    ScoutConfiguration::TENANT_FIELD => self::TENANT_KEY,
                ],
            ], $indexed);
        } finally {
            Schema::dropIfExists('scout_integration_models');
        }
    }

    public function testIndexCommandFailsBeforeCreateIndexOnUnsupportedEngines(): void
    {
        $manager = $this->app->make(EngineManager::class);
        config()->set('scout.tenancy.models', [
            ScoutIntegrationModel::class => [],
        ]);

        foreach ([
            ['unpartitioned', FilterDeleteEngine::class, PreparesPartitionedSearch::class],
            ['no-filter-config', PartitionedSettingsEngine::class, ConfiguresFilterAttributes::class],
        ] as [$driver, $engineClass, $expectedMessage]) {
            $engine = Double::for($engineClass)->strict();
            $engine->expects('setOperationRunner')->times(1)->returns($engine);

            $manager->extend($driver, static fn (): Engine => $engine);
            $manager->forgetEngine($driver);
            config()->set('scout.driver', $driver);
            ScoutIntegrationModel::$engine = $engine;

            try {
                (void) $this->artisan('scout:index', ['name' => ScoutIntegrationModel::class]);
                $this->fail("scout:index created an index on unsupported driver [{$driver}].");
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString($expectedMessage, $exception->getMessage());
            }
        }
    }

    /**
     * Initialize the integration with one declared external model.
     */
    protected function initializeExternalScout(): MeilisearchEngine
    {
        $engine = new MeilisearchEngine(Double::for(MeilisearchClient::class)->strict());
        ScoutIntegrationModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutIntegrationModel::class => [],
        ]);

        return $engine;
    }

    /**
     * Establish an active ordinary tenant.
     */
    protected function establishTenant(string $key = self::TENANT_KEY): void
    {
        $tenant = (new Tenant)->newInstance([], true)->setRawAttributes([
            'id' => $key,
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
        ], true);

        $this->app->make(TenancyManager::class)->setTenant($tenant);
    }
}

class ScoutIntegrationModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    /**
     * Return the model's search engine.
     */
    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }
}

class ScoutUnscopedIntegrationModel extends Model
{
    use Searchable;

    public static ?Engine $engine = null;

    /**
     * Return the model's search engine.
     */
    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }
}
