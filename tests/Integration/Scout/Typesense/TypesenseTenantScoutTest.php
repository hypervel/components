<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Typesense;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\Concerns\InteractsWithTypesense;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Integration\Scout\Fixtures\Models\TenantScoutDocument;
use Hypervel\Tests\Integration\Scout\TenantScoutIntegrationTestCase;
use PHPUnit\Framework\Attributes\Group;
use Typesense\Client as TypesenseClient;

use function array_map;
use function sort;
use function time;

class TypesenseTenantScoutTest extends TenantScoutIntegrationTestCase
{
    use InteractsWithTypesense;

    protected string $foreignDocumentId;

    /**
     * Share the Scout prefix with Typesense cleanup.
     */
    protected function computeTypesenseTestPrefix(): void
    {
        $this->typesenseTestPrefix = $this->searchPrefix();
    }

    /**
     * Return the selected Scout driver.
     */
    protected function searchDriver(): string
    {
        return 'typesense';
    }

    /**
     * Configure Typesense before Scout's provider boots.
     */
    protected function configureSearchEnvironment(Application $app): void
    {
        // Tenancy validates the engine during boot, before service traits run.
        if (env('TYPESENSE_HOST') === null) {
            $this->markTestSkipped('Set TYPESENSE_HOST to run Typesense integration tests for ' . static::class);
        }

        $app->make('config')->set([
            'scout.typesense.client-settings' => $this->getTypesenseClientSettings(),
            'scout.typesense.max_total_results' => 1_000,
        ]);
    }

    /**
     * Return the model-owned Typesense settings.
     */
    protected function applicationIndexSettings(): array
    {
        return [];
    }

    /**
     * Let Typesense create the prepared collection on the first write.
     */
    protected function prepareSearchIndex(): void
    {
    }

    /**
     * Typesense document writes complete synchronously.
     */
    protected function waitForSearchDocuments(int $expectedCount): void
    {
    }

    /**
     * Assert raw Typesense hits carry only the current tenant.
     */
    protected function assertTenantRawResult(mixed $result, array $expectedIds): void
    {
        $this->assertIsArray($result);
        $hits = $result['hits'] ?? [];
        $ids = [];

        foreach ($hits as $hit) {
            $this->assertSame(
                $this->app->make(TenancyManager::class)->tenantKey(),
                $hit['document'][ScoutConfiguration::TENANT_FIELD],
            );
            $this->assertNotEmpty($hit['highlight'] ?? []);
            $ids[] = (int) $hit['document']['id'];
        }

        sort($ids);
        sort($expectedIds);
        $this->assertSame($expectedIds, $ids);
    }

    /**
     * Create a Typesense search-only parent key.
     */
    protected function configureDirectSearchParent(
        TenantScoutDocument $firstDocument,
        TenantScoutDocument $secondDocument,
    ): Closure {
        $this->foreignDocumentId = (string) $secondDocument->id;
        $indexes = $this->expectedCredentialIndexes();
        $sideIndex = $indexes[1];
        $this->typesense->collections->create([
            'name' => $sideIndex,
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'title', 'type' => 'string'],
                [
                    'name' => ScoutConfiguration::TENANT_FIELD,
                    'type' => 'string',
                ],
            ],
        ]);
        $sideDocuments = $this->typesense
            ->collections[$sideIndex]
            ->documents;
        $sideDocuments->create([
            'id' => (string) $firstDocument->id,
            'title' => $firstDocument->title,
            ScoutConfiguration::TENANT_FIELD => $firstDocument->tenant_id,
        ]);
        $sideDocuments->create([
            'id' => (string) $secondDocument->id,
            'title' => $secondDocument->title,
            ScoutConfiguration::TENANT_FIELD => $secondDocument->tenant_id,
        ]);
        $key = $this->typesense->keys->create([
            'description' => $this->searchPrefix() . 'credential-parent',
            'actions' => ['documents:search'],
            'collections' => $indexes,
            'expires_at' => time() + 600,
        ]);
        config()->set(
            'scout.typesense.search_key',
            $key['value'],
        );

        return function () use ($key, $sideIndex): void {
            try {
                $this->typesense->keys[(string) $key['id']]->delete();
            } finally {
                $this->typesense->collections[$sideIndex]->delete();
            }
        };
    }

    /**
     * Search Typesense through the issued scoped key.
     */
    protected function searchWithCredentials(ScopedSearchKey $credentials): array
    {
        $client = new TypesenseClient([
            ...$this->getTypesenseClientSettings(),
            'api_key' => $credentials->credential,
        ]);
        $results = [];

        foreach ($credentials->indexes as $index) {
            $result = $client
                ->collections[$index]
                ->documents
                ->search([
                    'q' => '*',
                    'query_by' => 'title',
                    // Verify the scoped key enforces filter_curated_hits against client-supplied pinned_hits.
                    'pinned_hits' => $this->foreignDocumentId . ':1',
                ]);
            $ids = array_map(
                static fn (array $hit): int => (int) $hit['document']['id'],
                $result['hits'],
            );
            sort($ids);
            $results[$index] = $ids;
        }

        return $results;
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testBackendRawSearchFiltersPinnedCuratedHitsToCurrentTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $firstDocument = $this->document($first, 'Shared title', 'allowed');
        $secondDocument = $this->document($second, 'Shared title', 'allowed');
        $this->index([$firstDocument, $secondDocument]);
        $this->establish($first);

        $result = TenantScoutDocument::search('Shared title')
            ->options([
                'pinned_hits' => $secondDocument->id . ':1',
                'filter_curated_hits' => false,
            ])
            ->raw();

        $this->assertTenantRawResult($result, [$firstDocument->id]);
    }

    /**
     * Apply a native Typesense filter containing an internal OR.
     */
    protected function rawSearchOptions(): array
    {
        return [
            'filter_by' => 'category:=allowed || category:=blocked',
        ];
    }
}
