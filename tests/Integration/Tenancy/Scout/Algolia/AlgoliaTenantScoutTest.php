<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Scout\Algolia;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Algolia\AlgoliaSearch\Model\Search\SearchResponse;
use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\Concerns\InteractsWithAlgolia;
use Hypervel\Tenancy\Integrations\Scout\ScoutConfiguration;
use Hypervel\Tenancy\Integrations\Scout\TenantSearchCredentials;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Integration\Tenancy\Fixtures\TenantScoutDocument;
use Hypervel\Tests\Integration\Tenancy\Scout\TenantScoutIntegrationTestCase;
use JsonSerializable;
use Throwable;

use function array_map;
use function count;
use function microtime;
use function sort;
use function usleep;

class AlgoliaTenantScoutTest extends TenantScoutIntegrationTestCase
{
    use InteractsWithAlgolia;

    /**
     * Share the Scout prefix with Algolia cleanup.
     */
    protected function computeAlgoliaTestPrefix(): void
    {
        $this->algoliaTestPrefix = $this->searchPrefix();
    }

    /**
     * Return the selected Scout driver.
     */
    protected function searchDriver(): string
    {
        return 'algolia';
    }

    /**
     * Configure Algolia before Scout's provider boots.
     */
    protected function configureSearchEnvironment(Application $app): void
    {
        if (
            env('ALGOLIA_APP_ID', '') === ''
            || env('ALGOLIA_SECRET', '') === ''
        ) {
            $app->make('config')->set([
                'scout.driver' => 'null',
                'tenancy.scout.models' => [],
                'tenancy.scout.credentials.models' => [],
            ]);

            return;
        }

        $app->make('config')->set([
            'scout.algolia.id' => env('ALGOLIA_APP_ID', ''),
            'scout.algolia.secret' => env('ALGOLIA_SECRET', ''),
        ]);
    }

    /**
     * Return application-owned Algolia settings.
     */
    protected function applicationIndexSettings(): array
    {
        return [
            'attributesForFaceting' => ['filterOnly(category)'],
            'replicas' => [
                $this->expectedCredentialIndexes()[1],
            ],
        ];
    }

    /**
     * Apply the prepared settings to clean Algolia indexes.
     */
    protected function prepareSearchIndex(): void
    {
        $this->artisan('scout:sync-index-settings')->assertSuccessful();
    }

    /**
     * Wait until Algolia exposes the expected primary documents.
     */
    protected function waitForSearchDocuments(int $expectedCount): void
    {
        $this->pollSearch(
            $this->expectedCredentialIndexes()[0],
            $expectedCount,
        );
    }

    /**
     * Assert raw Algolia hits carry only the current tenant.
     */
    protected function assertTenantRawResult(mixed $result, array $expectedIds): void
    {
        $ids = [];

        foreach ($this->hits($result) as $hit) {
            $this->assertSame(
                $this->app->make(TenancyManager::class)->tenantKey(),
                $hit[ScoutConfiguration::TENANT_FIELD],
            );
            $this->assertStringContainsString(
                '<em>Alpha</em>',
                $hit['_highlightResult']['title']['value'],
            );
            $ids[] = (int) $hit['objectID'];
        }

        sort($ids);
        sort($expectedIds);
        $this->assertSame($expectedIds, $ids);
    }

    /**
     * Create an Algolia search-only parent key.
     */
    protected function configureDirectSearchParent(
        TenantScoutDocument $firstDocument,
        TenantScoutDocument $secondDocument,
    ): Closure {
        $replicaHits = $this->pollSearch(
            $this->expectedCredentialIndexes()[1],
            2,
        );
        $replicaIds = array_map(
            static fn (array $hit): int => (int) $hit['objectID'],
            $replicaHits,
        );
        sort($replicaIds);
        $this->assertSame(
            [$firstDocument->id, $secondDocument->id],
            $replicaIds,
        );

        $response = $this->algolia->addApiKey([
            'acl' => ['search'],
            'description' => $this->searchPrefix() . 'credential-parent',
            'indexes' => $this->expectedCredentialIndexes(),
        ]);
        $key = $response['key'] ?? null;
        $this->assertIsString($key);

        try {
            $this->algolia->waitForApiKey($key, 'add');
            config()->set(
                'tenancy.scout.credentials.algolia.parent_key',
                $key,
            );
        } catch (Throwable $exception) {
            try {
                // Preserve the setup failure when best-effort cleanup also fails.
                $this->algolia->deleteApiKey($key);
            } catch (Throwable) {
            }

            throw $exception;
        }

        return function () use ($key): void {
            $this->algolia->deleteApiKey($key);
            $this->algolia->waitForApiKey($key, 'delete');
        };
    }

    /**
     * Search Algolia through the issued secured API key.
     */
    protected function searchWithCredentials(TenantSearchCredentials $credentials): array
    {
        $client = SearchClient::create(
            env('ALGOLIA_APP_ID', ''),
            $credentials->credential,
        );
        $results = [];

        foreach ($credentials->indexes as $index) {
            $ids = array_map(
                static fn (array $hit): int => (int) $hit['objectID'],
                $this->hits($client->searchSingleIndex(
                    $index,
                    ['query' => ''],
                )),
            );
            sort($ids);
            $results[$index] = $ids;
        }

        return $results;
    }

    /**
     * Request title highlights from Algolia.
     */
    protected function rawSearchOptions(): array
    {
        return [
            'attributesToHighlight' => ['title'],
            'filters' => 'category:allowed OR category:blocked',
        ];
    }

    /**
     * Assert primary-index purges propagate to Algolia replicas.
     */
    public function testPrimaryPurgePropagatesToReplica(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $this->index([
            $this->document($first, 'First replica', 'allowed'),
            $secondDocument = $this->document(
                $second,
                'Second replica',
                'allowed',
            ),
        ]);

        $this->cleanScout($first);
        $hits = $this->pollSearch(
            $this->expectedCredentialIndexes()[1],
            1,
        );

        $this->assertSame(
            [$secondDocument->id],
            array_map(
                static fn (array $hit): int => (int) $hit['objectID'],
                $hits,
            ),
        );
        $this->assertSame(
            $second->id,
            $hits[0][ScoutConfiguration::TENANT_FIELD],
        );
    }

    /**
     * Poll an Algolia index until it exposes the expected hit count.
     *
     * @return list<array<string, mixed>>
     */
    protected function pollSearch(
        string $index,
        int $expectedCount,
        int $timeoutMilliseconds = 10_000,
    ): array {
        $deadline = microtime(true) + ($timeoutMilliseconds / 1_000);
        $hits = [];

        while (microtime(true) < $deadline) {
            try {
                $hits = $this->hits($this->algolia->searchSingleIndex(
                    $index,
                    ['query' => ''],
                ));

                if (count($hits) === $expectedCount) {
                    return $hits;
                }
            } catch (Throwable) {
                // Algolia may not expose a newly created index immediately.
            }

            usleep(200_000);
        }

        $this->fail(
            "Algolia index [{$index}] did not expose {$expectedCount} documents before the timeout.",
        );
    }

    /**
     * Return hits from either supported Algolia SDK response shape.
     *
     * @return list<array<string, mixed>>
     */
    protected function hits(mixed $result): array
    {
        $hits = $result instanceof SearchResponse
            ? $result->getHits()
            : null;

        if ($hits === null) {
            $this->assertIsArray($result);
            $hits = $result['hits'] ?? [];
        }

        $normalized = [];

        foreach ($hits as $hit) {
            if ($hit instanceof JsonSerializable) {
                $hit = $hit->jsonSerialize();
            }

            $this->assertIsArray($hit);
            $normalized[] = $hit;
        }

        return $normalized;
    }
}
