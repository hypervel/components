<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Meilisearch;

use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;

/**
 * Integration tests for Scout console commands with Meilisearch.
 */
class MeilisearchCommandsIntegrationTest extends MeilisearchScoutIntegrationTestCase
{
    public function testImportCommandIndexesModels(): void
    {
        // Create models without triggering Scout indexing
        SearchableModel::withoutSyncingToSearch(function (): void {
            SearchableModel::create(['title' => 'First Document', 'body' => 'Content']);
            SearchableModel::create(['title' => 'Second Document', 'body' => 'Content']);
            SearchableModel::create(['title' => 'Third Document', 'body' => 'Content']);
        });

        // Verify models exist in DB
        $this->assertCount(3, SearchableModel::all());

        // Run the import command
        $this->artisan('scout:import', ['model' => SearchableModel::class])
            ->assertOutputContains('have been imported')
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        // Verify models are searchable
        $results = SearchableModel::search('Document')->get();

        $this->assertCount(3, $results);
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

    public function testDeleteAllIndexesCommandRemovesAllIndexes(): void
    {
        // Create models without triggering Scout indexing
        SearchableModel::withoutSyncingToSearch(function (): void {
            SearchableModel::create(['title' => 'First', 'body' => 'Content']);
        });

        $this->artisan('scout:import', ['model' => SearchableModel::class])
            ->assertSuccessful();

        $this->waitForMeilisearchTasks();

        // Verify model is indexed
        $results = SearchableModel::search('')->get();
        $this->assertCount(1, $results);

        // Run the delete-all-indexes command
        $this->artisan('scout:delete-all-indexes')
            ->assertOutputContains('All indexes deleted successfully')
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
