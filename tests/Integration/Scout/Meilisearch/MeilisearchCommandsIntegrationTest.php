<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Meilisearch;

use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Integration tests for Scout console commands with Meilisearch.
 */
class MeilisearchCommandsIntegrationTest extends MeilisearchScoutIntegrationTestCase
{
    #[TestWith(['scout:import', 'Records scanned: 3.', ['--fresh' => true]])]
    #[TestWith(['scout:queue-import', 'Queued import jobs for'])]
    public function testImportCommandIndexesModels(string $command, string $message, array $options = []): void
    {
        SearchableModel::withoutSyncingToSearch(function (): void {
            SearchableModel::create(['title' => 'First Document', 'body' => 'Content']);
            SearchableModel::create(['title' => 'Second Document', 'body' => 'Content']);
            SearchableModel::create(['title' => 'Third Document', 'body' => 'Content']);
        });

        $this->assertCount(3, SearchableModel::all());

        $this->artisan($command, ['model' => SearchableModel::class, ...$options])
            ->assertOutputContains($message)
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('Document')->get();

        $this->assertCount(3, $results);
    }

    public function testFreshImportClearsStaleDocumentsEvenWhenTheTableIsEmpty(): void
    {
        $index = $this->meilisearch->index((new SearchableModel)->indexableAs());
        $task = $index->addDocuments([['id' => 1, 'title' => 'Stale document']], 'id');
        $this->waitForMeilisearchTask($task['taskUid']);

        $this->artisan('scout:import', ['model' => SearchableModel::class, '--fresh' => true])
            ->assertSuccessful()
            ->assertOutputContains('Requested a flush')
            ->assertOutputContains('No records found');

        $this->assertSame([], $index->search('')->getHits());
    }

    public function testFlushCommandRemovesModels(): void
    {
        // Create models without triggering Scout indexing
        SearchableModel::withoutSyncingToSearch(function (): void {
            SearchableModel::create(['title' => 'First', 'body' => 'Content']);
            SearchableModel::create(['title' => 'Second', 'body' => 'Content']);
        });

        $this->artisan('scout:import', ['model' => SearchableModel::class])
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        // Verify models are indexed
        $results = SearchableModel::search('')->get();
        $this->assertCount(2, $results);

        // Run the flush command
        $this->artisan('scout:flush', ['model' => SearchableModel::class])
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        // Verify models are removed from the index
        $results = SearchableModel::search('')->get();
        $this->assertCount(0, $results);
    }

    #[TestWith(['scout:delete-index', 'Requested deletion of index'])]
    #[TestWith(['scout:delete-all-indexes', 'Requested deletion of matching indexes'])]
    public function testDeleteCommandRemovesIndex(string $command, string $message): void
    {
        SearchableModel::withoutSyncingToSearch(function (): void {
            SearchableModel::create(['title' => 'First', 'body' => 'Content']);
        });

        $this->artisan('scout:import', ['model' => SearchableModel::class])
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')->get();
        $this->assertCount(1, $results);

        $parameters = $command === 'scout:delete-index' ? ['name' => (new SearchableModel)->indexableAs()] : [];
        $this->artisan($command, $parameters)
            ->assertOutputContains($message)
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        $this->assertSame([], $this->meilisearchIndexNames());
    }

    public function testScopedDeleteAllIndexesPreservesUnrelatedIndexes(): void
    {
        $names = [
            $this->prefixedIndexName('scoped_a'),
            $this->prefixedIndexName('scoped_b'),
            $this->prefixedIndexName('unrelated'),
        ];
        foreach ($names as $name) {
            $task = $this->meilisearch->createIndex($name);
            $this->waitForMeilisearchTask($task['taskUid']);
        }

        $this->assertEqualsCanonicalizing($names, $this->meilisearchIndexNames());

        $tasks = $this->engine->deleteAllIndexes($this->prefixedIndexName('scoped_'));
        foreach ($tasks as $task) {
            $this->waitForMeilisearchTask($task['taskUid']);
        }

        $this->assertSame([$this->prefixedIndexName('unrelated')], $this->meilisearchIndexNames());
    }
}
