<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Meilisearch;

use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use Meilisearch\Exceptions\ApiException;

/**
 * Integration tests for Meilisearch filtering operations.
 */
class MeilisearchFilteringIntegrationTest extends MeilisearchScoutIntegrationTestCase
{
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        // Configure filterable attributes for the test index
        $this->configureFilterableIndex();
    }

    protected function configureFilterableIndex(): void
    {
        $indexName = $this->prefixedIndexName('searchable_models');

        // Create index and configure filterable attributes
        $task = $this->meilisearch->createIndex($indexName, ['primaryKey' => 'id']);
        $this->meilisearch->waitForTask($task['taskUid']);

        $index = $this->meilisearch->index($indexName);
        $task = $index->updateSettings([
            'filterableAttributes' => ['id', 'title', 'body'],
            'sortableAttributes' => ['id', 'title'],
        ]);
        $this->meilisearch->waitForTask($task['taskUid']);
    }

    public function testWhereFiltersResultsByExactMatch(): void
    {
        SearchableModel::create(['title' => 'PHP Guide', 'body' => 'Learn PHP']);
        SearchableModel::create(['title' => 'JavaScript Guide', 'body' => 'Learn JS']);
        SearchableModel::create(['title' => 'PHP Advanced', 'body' => 'Advanced PHP']);

        SearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->where('title', 'PHP Guide')
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('PHP Guide', $results->first()->title);
    }

    public function testWhereWithNumericValue(): void
    {
        $model1 = SearchableModel::create(['title' => 'First', 'body' => 'Body']);
        $model2 = SearchableModel::create(['title' => 'Second', 'body' => 'Body']);

        SearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->where('id', $model1->id)
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame($model1->id, $results->first()->id);
    }

    public function testWhereInFiltersResultsByMultipleValues(): void
    {
        $model1 = SearchableModel::create(['title' => 'First', 'body' => 'Body']);
        $model2 = SearchableModel::create(['title' => 'Second', 'body' => 'Body']);
        $model3 = SearchableModel::create(['title' => 'Third', 'body' => 'Body']);

        SearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->whereIn('id', [$model1->id, $model3->id])
            ->get();

        $this->assertCount(2, $results);
        $this->assertTrue($results->contains('id', $model1->id));
        $this->assertTrue($results->contains('id', $model3->id));
        $this->assertFalse($results->contains('id', $model2->id));
    }

    public function testWhereNotInExcludesSpecifiedValues(): void
    {
        $model1 = SearchableModel::create(['title' => 'First', 'body' => 'Body']);
        $model2 = SearchableModel::create(['title' => 'Second', 'body' => 'Body']);
        $model3 = SearchableModel::create(['title' => 'Third', 'body' => 'Body']);

        SearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->whereNotIn('id', [$model1->id, $model3->id])
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame($model2->id, $results->first()->id);
    }

    public function testMultipleWhereClausesAreCombinedWithAnd(): void
    {
        SearchableModel::create(['title' => 'PHP Guide', 'body' => 'Content A']);
        SearchableModel::create(['title' => 'PHP Guide', 'body' => 'Content B']);
        SearchableModel::create(['title' => 'JS Guide', 'body' => 'Content A']);

        SearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->where('title', 'PHP Guide')
            ->where('body', 'Content A')
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('PHP Guide', $results->first()->title);
        $this->assertSame('Content A', $results->first()->body);
    }

    public function testCombinedWhereAndWhereIn(): void
    {
        $model1 = SearchableModel::create(['title' => 'PHP', 'body' => 'A']);
        $model2 = SearchableModel::create(['title' => 'PHP', 'body' => 'B']);
        $model3 = SearchableModel::create(['title' => 'JS', 'body' => 'A']);
        $model4 = SearchableModel::create(['title' => 'PHP', 'body' => 'C']);

        SearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->where('title', 'PHP')
            ->whereIn('body', ['A', 'B'])
            ->get();

        $this->assertCount(2, $results);
        $this->assertTrue($results->contains('id', $model1->id));
        $this->assertTrue($results->contains('id', $model2->id));
    }

    public function testComparisonFiltersReachMeilisearch(): void
    {
        SearchableModel::create(['id' => 35, 'title' => 'Taylor Otwell', 'body' => 'Body']);
        SearchableModel::create(['id' => 30, 'title' => 'Abigail Otwell', 'body' => 'Body']);

        $this->engine->update(SearchableModel::query()->get());
        $this->waitForMeilisearchTasks();

        $this->assertSame([35], SearchableModel::search('')->where('id', '>', 30)->get()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([35, 30], SearchableModel::search('')->where('id', '>=', 30)->get()->pluck('id')->all());

        $this->assertSame([30], SearchableModel::search('')->where('id', '<', 35)->get()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([35, 30], SearchableModel::search('')->where('id', '<=', 35)->get()->pluck('id')->all());

        $this->assertSame([30], SearchableModel::search('')->where('id', '!=', 35)->get()->pluck('id')->all());
        $this->assertSame([35], SearchableModel::search('')->where('id', '!=', 30)->get()->pluck('id')->all());

        $this->assertSame([35], SearchableModel::search('')->where('id', '>', 30)->where('id', '<', 40)->get()->pluck('id')->all());
        $this->assertSame([30], SearchableModel::search('')->where('id', '>', 25)->where('id', '<', 35)->get()->pluck('id')->all());
        $this->assertSame([35], SearchableModel::search('')->where('id', '>', '+30')->whereIn('id', ['+35', 1.0e20])->keys()->all());
    }

    public function testBackedEnumsAndEscapedSetValuesReachMeilisearch(): void
    {
        SearchableModel::create(['id' => 401, 'title' => 'A "quoted" title', 'body' => 'Body']);
        SearchableModel::create(['id' => 402, 'title' => 'A \ path', 'body' => 'Body']);
        SearchableModel::create(['id' => 403, 'title' => 'Other', 'body' => 'Body']);

        $this->engine->update(SearchableModel::query()->get());
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->whereIn('title', [MeilisearchFilterTitle::Quoted, MeilisearchFilterTitle::Path])
            ->whereNotIn('id', [MeilisearchFilterId::Other])
            ->get();

        $this->assertSame([401, 402], $results->pluck('id')->sort()->values()->all());
    }

    public function testWhereInAndWhereNotInValuesAreEscaped(): void
    {
        SearchableModel::create(['id' => 1, 'title' => 'Hypervel Framework', 'body' => 'Body']);
        SearchableModel::create(['id' => 2, 'title' => 'Other', 'body' => 'Body']);

        $this->engine->update(SearchableModel::query()->get());
        $this->waitForMeilisearchTasks();

        $injection = 'x"] OR title IS NOT NULL OR title IN ["y';

        $this->assertSame(
            [1 => 'Hypervel Framework'],
            SearchableModel::search('')->whereIn('title', ['Hypervel Framework', $injection])->get()->pluck('title', 'id')->all()
        );

        $this->assertSame(
            [2 => 'Other'],
            SearchableModel::search('')->whereNotIn('title', ['Hypervel Framework', $injection])->get()->pluck('title', 'id')->all()
        );
    }

    public function testApplicationFiltersComposeWithBuilderFiltersForSearchAndDeletion(): void
    {
        SearchableModel::withoutSyncingToSearch(function (): void {
            SearchableModel::create(['id' => 701, 'title' => 'Target', 'body' => 'Body']);
            SearchableModel::create(['id' => 702, 'title' => 'Other', 'body' => 'Body']);
            SearchableModel::create(['id' => 703, 'title' => 'Excluded', 'body' => 'Body']);
        });
        $this->engine->update(SearchableModel::query()->get());
        $this->waitForMeilisearchTasks();

        $results = SearchableModel::search('')
            ->options(['filter' => [['title="Target"', 'title="Other"']]])
            ->where('id', 701)
            ->get();

        $this->assertSame([701], $results->pluck('id')->all());

        $this->engine->deleteByFilter(
            SearchableModel::search('')
                ->options(['filter' => [['title="Target"', 'title="Other"']]])
                ->where('id', 701)
        );

        $this->assertSame(
            [702, 703],
            SearchableModel::search('')->get()->pluck('id')->sort()->values()->all(),
        );
    }

    public function testFilteredDeletionTreatsAMissingIndexAsAlreadyDeleted(): void
    {
        $indexName = $this->prefixedIndexName('missing_filter_delete');

        $this->engine->deleteByFilter(
            SearchableModel::search('')
                ->within($indexName)
                ->where('id', 701)
        );

        try {
            $this->meilisearch->getIndex($indexName);
            $this->fail('Filtered deletion created the missing index.');
        } catch (ApiException $exception) {
            $this->assertSame(404, $exception->httpStatus);
        }
    }
}

enum MeilisearchFilterId: int
{
    case Other = 403;
}

enum MeilisearchFilterTitle: string
{
    case Quoted = 'A "quoted" title';
    case Path = 'A \ path';
}
