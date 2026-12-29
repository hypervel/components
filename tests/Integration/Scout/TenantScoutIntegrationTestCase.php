<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\SearchTestPrefix;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Integrations\Tenancy\TenantScoutIndexPurger;
use Hypervel\Scout\Integrations\Tenancy\TenantSearchCredentialIssuer;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Integration\Scout\Fixtures\Models\TenantScoutDocument;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_fill_keys;
use function count;
use function sort;
use function ucfirst;

abstract class TenantScoutIntegrationTestCase extends TestCase
{
    use RefreshDatabase;

    protected Engine $engine;

    private string $searchPrefix;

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
     * Configure the shared-index Scout test application.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $prefix = $this->searchPrefix();
        $driver = $this->searchDriver();
        $credentialIndexes = $this->expectedCredentialIndexes();
        $app->make('config')->set([
            'scout.driver' => $driver,
            'scout.prefix' => $prefix,
            'scout.queue.enabled' => false,
            'scout.tenancy.models' => [
                TenantScoutDocument::class => [
                    'indexes' => [
                        $credentialIndexes[1],
                    ],
                ],
            ],
            'scout.tenancy.credentials.models' => [
                TenantScoutDocument::class,
            ],
            "scout.{$driver}.index-settings" => [
                TenantScoutDocument::class => $this->applicationIndexSettings(),
            ],
        ]);

        $this->configureSearchEnvironment($app);
    }

    /**
     * Create the searchable table.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        Schema::create('tenant_scout_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id')->index();
            $table->string('title');
            $table->string('category');
        });
    }

    /**
     * Prepare the search engine and its index for the test.
     */
    protected function setUpInCoroutine(): void
    {
        $this->engine = $this->app
            ->make(EngineManager::class)
            ->engine($this->searchDriver());
        $this->prepareSearchIndex();
    }

    /**
     * Assert every application-facing result stays inside the current tenant.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testSearchResultSurfacesStayTenantScoped(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $firstAllowed = $this->document($first, 'Alpha release', 'allowed');
        $firstBlocked = $this->document($first, 'Beta release', 'blocked');
        $secondAllowed = $this->document($second, 'Alpha release', 'allowed');
        $this->index([$firstAllowed, $firstBlocked, $secondAllowed]);
        $this->establish($first);

        $this->assertSame(
            [$firstAllowed->id, $firstBlocked->id],
            $this->integerKeys(TenantScoutDocument::search('')->keys()),
        );
        $this->assertSame(
            [$firstAllowed->id, $firstBlocked->id],
            TenantScoutDocument::search('')->get()->pluck('id')->sort()->values()->all(),
        );
        $this->assertSame(
            [$firstAllowed->id, $firstBlocked->id],
            TenantScoutDocument::search('')->cursor()->pluck('id')->sort()->values()->all(),
        );
        $this->assertSame(
            $first->id,
            TenantScoutDocument::search('')->first()?->tenant_id,
        );
        $this->assertSame(
            [$firstAllowed->id],
            $this->integerKeys(TenantScoutDocument::search('')
                ->where('category', 'allowed')
                ->keys()),
        );

        $simplePage = TenantScoutDocument::search('')->simplePaginate(
            1,
            'page',
            1,
        );
        $this->assertCount(1, $simplePage->items());
        $this->assertSame($first->id, $simplePage->items()[0]->tenant_id);

        $page = TenantScoutDocument::search('')
            ->where('category', 'allowed')
            ->query(static fn ($query) => $query->select(['id', 'tenant_id']))
            ->paginate(1, 'page', 1);

        $this->assertSame(1, $page->total());
        $this->assertSame([$firstAllowed->id], $page->pluck('id')->all());

        foreach (['paginateRaw', 'simplePaginateRaw'] as $method) {
            $rawResult = null;
            TenantScoutDocument::search('Alpha')
                ->options($this->rawSearchOptions())
                ->withRawResults(function (mixed $result) use (&$rawResult): void {
                    $rawResult = $result;
                })
                ->{$method}(1, 'page', 1);
            $this->assertTenantRawResult(
                $rawResult,
                [$firstAllowed->id],
            );
        }

        $this->assertTenantRawResult(
            TenantScoutDocument::search('Alpha')
                ->options($this->rawSearchOptions())
                ->raw(),
            [$firstAllowed->id],
        );
    }

    /**
     * Assert queued writes and selective purge preserve tenant isolation.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testQueuedIndexingAndSelectivePurgeStayTenantScoped(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $firstDocument = $this->document($first, 'First queued', 'allowed');
        $secondDocument = $this->document($second, 'Second queued', 'allowed');
        config()->set('scout.queue.enabled', true);

        $this->establish($first);
        $firstDocument->searchable();
        $this->establish($second);
        $secondDocument->searchable();
        $this->waitForSearchDocuments(2);

        $this->establish($first);
        $this->assertSame(
            [$firstDocument->id],
            $this->integerKeys(TenantScoutDocument::search('')->keys()),
        );
        $this->establish($second);
        $this->assertSame(
            [$secondDocument->id],
            $this->integerKeys(TenantScoutDocument::search('')->keys()),
        );

        $this->cleanScout($first);
        $this->establish($first);
        $this->assertSame(
            [],
            $this->integerKeys(TenantScoutDocument::search('')->keys()),
        );
        $this->establish($second);
        $this->assertSame(
            [$secondDocument->id],
            $this->integerKeys(TenantScoutDocument::search('')->keys()),
        );
    }

    /**
     * Return Scout's registered external-state cleaner.
     */
    protected function scoutCleaner(): TenantScoutIndexPurger
    {
        foreach ($this->app->tagged(TenantExternalStateCleaner::TAG) as $cleaner) {
            if ($cleaner instanceof TenantScoutIndexPurger) {
                return $cleaner;
            }
        }

        $this->fail('The Scout external-state cleaner was not registered.');
    }

    /**
     * Run Scout cleanup inside the target tenant scope.
     */
    protected function cleanScout(Tenant $tenant): void
    {
        $result = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn () => $this->scoutCleaner()->clean($tenant),
        );

        $this->assertTrue($result->completed);
    }

    /**
     * Assert native direct-search credentials cannot cross tenant boundaries.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testDirectSearchCredentialsStayTenantScoped(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $firstDocument = $this->document($first, 'Shared title', 'allowed');
        $secondDocument = $this->document($second, 'Shared title', 'allowed');
        $this->assertSame($first->id, $firstDocument->tenant_id);
        $this->assertSame($second->id, $secondDocument->tenant_id);
        $this->index([$firstDocument, $secondDocument]);
        $this->establish($first);
        $cleanup = $this->configureDirectSearchParent(
            $firstDocument,
            $secondDocument,
        );

        try {
            $this->app->make(EngineManager::class)->forgetEngine($this->searchDriver());
            $credentials = $this->app
                ->make(TenantSearchCredentialIssuer::class)
                ->issue();

            $this->assertSame(
                $this->expectedCredentialIndexes(),
                $credentials->indexes,
            );
            $this->assertSame(
                array_fill_keys(
                    $this->expectedCredentialIndexes(),
                    [$firstDocument->id],
                ),
                $this->searchWithCredentials($credentials),
            );
        } finally {
            $cleanup();
        }
    }

    /**
     * Return the selected Scout driver.
     *
     * @return 'meilisearch'|'typesense'
     */
    abstract protected function searchDriver(): string;

    /**
     * Configure service-specific Scout settings before providers boot.
     */
    abstract protected function configureSearchEnvironment(Application $app): void;

    /**
     * Return application-owned settings for the primary index.
     *
     * @return array<string, mixed>
     */
    abstract protected function applicationIndexSettings(): array;

    /**
     * Prepare one clean external index for a test.
     */
    abstract protected function prepareSearchIndex(): void;

    /**
     * Wait for service-owned asynchronous work.
     */
    abstract protected function waitForSearchDocuments(int $expectedCount): void;

    /**
     * Assert a raw result contains only the expected tenant documents.
     *
     * @param list<int> $expectedIds
     */
    abstract protected function assertTenantRawResult(mixed $result, array $expectedIds): void;

    /**
     * Create a search-only parent and return its cleanup callback.
     *
     * @return Closure(): void
     */
    abstract protected function configureDirectSearchParent(
        TenantScoutDocument $firstDocument,
        TenantScoutDocument $secondDocument,
    ): Closure;

    /**
     * Search the primary index with issued native credentials.
     *
     * @return array<string, list<int>>
     */
    abstract protected function searchWithCredentials(ScopedSearchKey $credentials): array;

    /**
     * Return service-specific raw search options.
     *
     * @return array<string, mixed>
     */
    protected function rawSearchOptions(): array
    {
        return [];
    }

    /**
     * Return the parallel-safe prefix shared with the service test trait.
     */
    protected function searchPrefix(): string
    {
        return $this->searchPrefix ??= SearchTestPrefix::generate('tenancy');
    }

    /**
     * Return the literal indexes exposed by the direct-search fixture.
     *
     * @return non-empty-list<string>
     */
    protected function expectedCredentialIndexes(): array
    {
        return [
            $this->searchPrefix() . 'tenant_scout_documents',
            $this->searchPrefix() . 'tenant_scout_side',
        ];
    }

    /**
     * Create an active tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Create a document without indexing it yet.
     */
    protected function document(
        Tenant $tenant,
        string $title,
        string $category,
    ): TenantScoutDocument {
        $this->establish($tenant);

        return TenantScoutDocument::withoutSyncingToSearch(
            static fn (): TenantScoutDocument => TenantScoutDocument::create([
                'title' => $title,
                'category' => $category,
            ]),
        );
    }

    /**
     * Write documents through Scout's selected engine.
     *
     * @param list<TenantScoutDocument> $documents
     */
    protected function index(array $documents): void
    {
        $this->engine->update(new EloquentCollection($documents));
        $this->waitForSearchDocuments(count($documents));
    }

    /**
     * Normalize engine-owned Scout key representations for comparison.
     *
     * @return list<int>
     */
    protected function integerKeys(iterable $keys): array
    {
        $normalized = [];

        foreach ($keys as $key) {
            $normalized[] = (int) $key;
        }

        sort($normalized);

        return $normalized;
    }

    /**
     * Establish the current tenant.
     */
    protected function establish(Tenant $tenant): void
    {
        $this->app->make(TenancyManager::class)->setTenant($tenant);
    }
}
