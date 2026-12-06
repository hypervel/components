<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Scout\Meilisearch;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\Concerns\InteractsWithMeilisearch;
use Hypervel\Tenancy\Integrations\Scout\ScoutConfiguration;
use Hypervel\Tenancy\Integrations\Scout\TenantSearchCredentials;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Integration\Tenancy\Fixtures\TenantScoutDocument;
use Hypervel\Tests\Integration\Tenancy\Scout\TenantScoutIntegrationTestCase;
use Meilisearch\Client as MeilisearchClient;
use Throwable;

use function array_map;
use function sort;

class MeilisearchTenantScoutTest extends TenantScoutIntegrationTestCase
{
    use InteractsWithMeilisearch;

    /**
     * Share the Scout prefix with Meilisearch cleanup.
     */
    protected function computeMeilisearchTestPrefix(): void
    {
        $this->meilisearchTestPrefix = $this->searchPrefix();
    }

    /**
     * Return the selected Scout driver.
     */
    protected function searchDriver(): string
    {
        return 'meilisearch';
    }

    /**
     * Configure Meilisearch before Scout's provider boots.
     */
    protected function configureSearchEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'scout.meilisearch.host' => $this->getMeilisearchHost(),
            'scout.meilisearch.key' => env('MEILISEARCH_KEY', ''),
        ]);
    }

    /**
     * Return application-owned Meilisearch settings.
     */
    protected function applicationIndexSettings(): array
    {
        return [
            'filterableAttributes' => ['category'],
        ];
    }

    /**
     * Apply the prepared settings to a clean Meilisearch index.
     */
    protected function prepareSearchIndex(): void
    {
        $this->artisan('scout:sync-index-settings')->assertSuccessful();
        $this->waitForSearchDocuments(0);
    }

    /**
     * Wait for Meilisearch tasks owned by this test prefix.
     */
    protected function waitForSearchDocuments(int $expectedCount): void
    {
        $this->waitForMeilisearchTasks(10_000);
    }

    /**
     * Assert raw Meilisearch hits carry only the current tenant.
     */
    protected function assertTenantRawResult(mixed $result, array $expectedIds): void
    {
        $this->assertIsArray($result);
        $hits = $result['hits'] ?? [];
        $ids = [];

        foreach ($hits as $hit) {
            $this->assertSame(
                $this->app->make(TenancyManager::class)->tenantKey(),
                $hit[ScoutConfiguration::TENANT_FIELD],
            );
            $this->assertStringContainsString(
                '<em>Alpha</em>',
                $hit['_formatted']['title'],
            );
            $ids[] = (int) $hit['id'];
        }

        sort($ids);
        sort($expectedIds);
        $this->assertSame($expectedIds, $ids);
    }

    /**
     * Create a Meilisearch search-only parent key.
     */
    protected function configureDirectSearchParent(
        TenantScoutDocument $firstDocument,
        TenantScoutDocument $secondDocument,
    ): Closure {
        $indexes = $this->expectedCredentialIndexes();
        $sideIndex = $indexes[1];
        $task = $this->meilisearch->index($sideIndex)->addDocuments(
            [
                [
                    'id' => $firstDocument->id,
                    'title' => $firstDocument->title,
                    ScoutConfiguration::TENANT_FIELD => $firstDocument->tenant_id,
                ],
                [
                    'id' => $secondDocument->id,
                    'title' => $secondDocument->title,
                    ScoutConfiguration::TENANT_FIELD => $secondDocument->tenant_id,
                ],
            ],
            'id',
        );
        $this->waitForMeilisearchTask($task['taskUid'], 10_000);
        $key = $this->meilisearch->createKey([
            'name' => $this->searchPrefix() . 'credential-parent',
            'description' => 'Tenancy Scout integration test',
            'actions' => ['search'],
            'indexes' => $indexes,
            'expiresAt' => null,
        ]);
        $uid = $key->getUid();

        try {
            $this->assertNotNull($uid);
            $secret = $key->getKey();
            $this->assertNotNull($secret);
            config()->set([
                'tenancy.scout.credentials.meilisearch.parent_key' => $secret,
                'tenancy.scout.credentials.meilisearch.parent_key_uid' => $uid,
            ]);

            return function () use ($sideIndex, $uid): void {
                try {
                    $this->meilisearch->deleteKey($uid);
                } finally {
                    $task = $this->meilisearch->deleteIndex($sideIndex);
                    $this->waitForMeilisearchTask($task['taskUid'], 10_000);
                }
            };
        } catch (Throwable $exception) {
            if ($uid !== null) {
                try {
                    // Preserve the setup failure when best-effort cleanup also fails.
                    $this->meilisearch->deleteKey($uid);
                } catch (Throwable) {
                }
            }

            throw $exception;
        }
    }

    /**
     * Search Meilisearch through the issued tenant token.
     */
    protected function searchWithCredentials(TenantSearchCredentials $credentials): array
    {
        $client = new MeilisearchClient(
            $this->getMeilisearchHost(),
            $credentials->credential,
        );
        $results = [];

        foreach ($credentials->indexes as $index) {
            $ids = array_map(
                static fn (array $hit): int => (int) $hit['id'],
                $client->index($index)->search('')->getHits(),
            );
            sort($ids);
            $results[$index] = $ids;
        }

        return $results;
    }

    /**
     * Request formatted title highlights from Meilisearch.
     */
    protected function rawSearchOptions(): array
    {
        return [
            'attributesToHighlight' => ['title'],
            'filter' => 'category = "allowed" OR category = "blocked"',
        ];
    }
}
