<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Tenancy\TenantScoutIndexPurgerTest;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Client\Request;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\Integrations\Tenancy\TenantScoutIndexPurger;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Support\Facades\Http;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Scout\Fixtures\FilterDeleteEngine;
use Hypervel\Tests\Scout\Fixtures\PartitionedEngine;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\Group;
use Typesense\Client as TypesenseClient;
use Typesense\Collection as TypesenseCollection;
use Typesense\Collections as TypesenseCollections;
use Typesense\Documents as TypesenseDocuments;

use function iterator_to_array;

class TenantScoutIndexPurgerTest extends TestCase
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

        TenantScoutPurgeModel::$engine = null;
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testPurgesOnlyTheTenantFromThePrimaryIndex(): void
    {
        $engine = Double::for(AlgoliaEngine::class)->strict();
        $engine->expects('deleteByFilter')
            ->resolves(function (Builder $builder) use ($engine): void {
                // Simulate the engine's preparer call; the Scout integration suite covers the real path.
                Scout::prepareBuilder($builder, $engine);
                $this->assertSame('', $builder->query);
                $this->assertNull($builder->index);
                $this->assertSame([], $builder->options);
                $this->assertSame([
                    [
                        'field' => ScoutConfiguration::TENANT_FIELD,
                        'operator' => '=',
                        'value' => self::TENANT_KEY,
                    ],
                ], $builder->wheres);
            });

        $tenant = $this->tenant();
        $result = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn () => $this->scoutCleanerUsing($engine)->clean($tenant),
        );

        $this->assertTrue($result->completed);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsCleanupForAMismatchedAmbientTenant(): void
    {
        $appCallbackCalled = false;
        Scout::prepareBuilderUsing(static function (Builder $builder) use (&$appCallbackCalled): void {
            $appCallbackCalled = true;
            $builder->where('status', 'published');
        });

        $engine = Double::for(AlgoliaEngine::class)->strict();
        $engine->expects('deleteByFilter')
            ->resolves(function (Builder $builder) use ($engine): void {
                // Simulate the engine's preparer call; the Scout integration suite covers the real path.
                Scout::prepareBuilder($builder, $engine);
            });
        $target = $this->tenant();
        $ambient = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781392',
        );

        try {
            $this->app->make(TenancyManager::class)->forTenant(
                $ambient,
                fn () => $this->scoutCleanerUsing($engine)->clean($target),
            );
            $this->fail('Purge accepted a mismatched ambient tenant.');
        } catch (TenantMismatchException) {
            $this->assertFalse($appCallbackCalled);
        }
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testPurgeUsesExplicitFiltersOnlyAndIgnoresModelAndAppDefaults(): void
    {
        $capturedFilter = null;
        $documents = Double::for(TypesenseDocuments::class)->strict();
        $documents->expects('delete')
            ->with(Argument::capture($capturedFilter))
            ->returns(['num_deleted' => 2]);

        $collection = Double::for(TypesenseCollection::class)->strict();
        $collection->expects('getDocuments')->returns($documents);

        $collections = Double::for(TypesenseCollections::class)->strict();
        $collections->expects('offsetGet')
            ->with('hypervel_scout_purge_models')
            ->returns($collection);
        $collections->expects('offsetUnset')
            ->with('hypervel_scout_purge_models');

        $client = Double::for(TypesenseClient::class)->strict();
        $client->expects('getCollections')->returns($collections);

        $appCallbackCalled = false;
        $engine = new TypesenseEngine($client, 1_000);
        Scout::prepareBuilderUsing(static function (Builder $builder) use (&$appCallbackCalled): void {
            $appCallbackCalled = true;
            $builder->where('account_id', 99);
        });

        $tenant = $this->tenant();
        $result = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn () => $this->scoutCleanerUsing($engine)->clean($tenant),
        );

        $this->assertTrue($result->completed);
        $this->assertFalse($appCallbackCalled);
        $this->assertSame(
            ['filter_by' => ScoutConfiguration::TENANT_FIELD . ':=' . self::TENANT_KEY],
            $capturedFilter,
        );
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testPurgesTenantDocumentsOnTurbopufferEngine(): void
    {
        config()->set('scout.turbopuffer', [
            'api_key' => 'tpuf-test-key',
            'region' => 'gcp-us-central1',
            'base_url' => 'https://turbopuffer.test',
            'retries' => 0,
        ]);

        Http::fake([
            'https://turbopuffer.test/v2/namespaces/hypervel_scout_purge_models' => Http::response([
                'rows_affected' => 2,
                'rows_remaining' => false,
            ], 200),
        ]);

        $appCallbackCalled = false;
        Scout::prepareBuilderUsing(static function (Builder $builder) use (&$appCallbackCalled): void {
            $appCallbackCalled = true;
            $builder->where('status', 'published');
        });

        $engine = $this->app->make(EngineManager::class)->engine('turbopuffer');
        $tenant = $this->tenant();
        $result = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn () => $this->scoutCleanerUsing($engine)->clean($tenant),
        );

        $this->assertTrue($result->completed);
        $this->assertFalse($appCallbackCalled);
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://turbopuffer.test/v2/namespaces/hypervel_scout_purge_models'
            && $request->data() === [
                'delete_by_filter' => [ScoutConfiguration::TENANT_FIELD, 'Eq', self::TENANT_KEY],
                'delete_by_filter_allow_partial' => true,
            ]);
    }

    public function testRejectsPartitionedEngineWithoutDeletesByFilter(): void
    {
        $cleaner = $this->scoutCleanerUsing(Double::for(PartitionedEngine::class)->strict());

        try {
            $cleaner->validate();
            $this->fail('Purge validation accepted an engine without DeletesByFilter.');
        } catch (TenantScoutException $exception) {
            $this->assertStringContainsString(DeletesByFilter::class, $exception->getMessage());
        }

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage(DeletesByFilter::class);

        $cleaner->clean($this->tenant());
    }

    public function testRejectsDeletesByFilterEngineWithoutPreparesPartitionedSearch(): void
    {
        $engine = Double::for(FilterDeleteEngine::class)->strict();
        $cleaner = $this->scoutCleanerUsing($engine);

        try {
            $cleaner->clean($this->tenant());
            $this->fail('Purge dispatched to an unpartitioned DeletesByFilter engine.');
        } catch (TenantScoutException $exception) {
            $this->assertStringContainsString(PreparesPartitionedSearch::class, $exception->getMessage());
            $engine->unused();
        }
    }

    public function testSkipsLocalScoutEngines(): void
    {
        $result = $this->scoutCleanerUsing(new NullEngine)->clean($this->tenant());

        $this->assertTrue($result->completed);
    }

    public function testTagsOneExternalStateCleanerWhenScoutIsLoaded(): void
    {
        TenantScoutPurgeModel::$engine = new NullEngine;
        $cleaners = iterator_to_array(
            $this->app->tagged(TenantExternalStateCleaner::TAG),
        );

        $this->assertCount(1, $cleaners);
        $this->assertInstanceOf(TenantScoutIndexPurger::class, $cleaners[0]);
    }

    /**
     * Return Scout's cleaner with the given engine configured.
     */
    protected function scoutCleanerUsing(Engine $engine): TenantScoutIndexPurger
    {
        TenantScoutPurgeModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            TenantScoutPurgeModel::class => [
                'indexes' => ['hypervel_read_only_replica'],
            ],
        ]);
        foreach ($this->app->tagged(TenantExternalStateCleaner::TAG) as $cleaner) {
            if ($cleaner instanceof TenantScoutIndexPurger) {
                return $cleaner;
            }
        }

        $this->fail('The Scout external-state cleaner was not registered.');
    }

    /**
     * Create the tenant passed by the purger contract.
     */
    protected function tenant(string $tenantKey = self::TENANT_KEY): Tenant
    {
        return (new Tenant)->setRawAttributes([
            'id' => $tenantKey,
        ], true);
    }
}

class TenantScoutPurgeModel extends Model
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

    /**
     * Return the model's writable primary index.
     */
    public function indexableAs(): string
    {
        return 'hypervel_scout_purge_models';
    }

    /**
     * Return default Typesense search parameters that must not narrow tenant purge.
     *
     * @return array<string, mixed>
     */
    public function typesenseSearchParameters(): array
    {
        return [
            'query_by' => 'title',
            'filter_by' => 'published:=true',
        ];
    }
}
