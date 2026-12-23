<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Feature;

use Hypervel\Scout\Engines\CollectionEngine;
use Hypervel\Tests\Scout\Fixtures\Models\EnumKeySearchableModel;
use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use Hypervel\Tests\Scout\TestCase;

class CollectionEngineTest extends TestCase
{
    public function testSearchReturnsMatchingModels(): void
    {
        SearchableModel::create(['title' => 'Hello World', 'body' => 'This is a test']);
        SearchableModel::create(['title' => 'Foo Bar', 'body' => 'Another test']);
        SearchableModel::create(['title' => 'Baz Qux', 'body' => 'No match here']);

        $results = SearchableModel::search('Hello')->get();

        $this->assertCount(1, $results);
        $this->assertEquals('Hello World', $results->first()->title);
    }

    public function testSearchMatchesEnumKeysByTheirStoredValues(): void
    {
        SearchableModel::create(['id' => 1, 'title' => 'First', 'body' => 'Body']);
        SearchableModel::create(['id' => 2, 'title' => 'Second', 'body' => 'Body']);

        $search = EnumKeySearchableModel::search('');

        $this->assertSame(['Second', 'First'], $search->get()->pluck('title')->all());
        $this->assertSame([2, 1], $search->keys()->all());
    }

    public function testSearchReturnsAllModelsWithEmptyQuery(): void
    {
        SearchableModel::create(['title' => 'First', 'body' => 'Body 1']);
        SearchableModel::create(['title' => 'Second', 'body' => 'Body 2']);
        SearchableModel::create(['title' => 'Third', 'body' => 'Body 3']);

        $results = SearchableModel::search('')->get();

        $this->assertCount(3, $results);
    }

    public function testSearchWithWhereClause(): void
    {
        $model1 = SearchableModel::create(['title' => 'Test A', 'body' => 'Body']);
        $model2 = SearchableModel::create(['title' => 'Test B', 'body' => 'Body']);

        $results = SearchableModel::search('')
            ->where('id', $model1->id)
            ->get();

        $this->assertCount(1, $results);
        $this->assertEquals($model1->id, $results->first()->id);
    }

    public function testItCanFilterWithGreaterThan(): void
    {
        $this->createAbigailAndTaylor();

        $models = SearchableModel::search()->where('title', '>', 'B')->get();

        $this->assertSame(['Taylor Otwell'], $models->pluck('title')->all());
    }

    public function testItCanFilterWithLessThan(): void
    {
        $this->createAbigailAndTaylor();

        $models = SearchableModel::search()->where('title', '<', 'B')->get();

        $this->assertSame(['Abigail Otwell'], $models->pluck('title')->all());
    }

    public function testItCanFilterWithGreaterThanOrEqual(): void
    {
        $this->createAbigailAndTaylor();

        $this->assertSame(['Taylor Otwell'], SearchableModel::search()->where('title', '>=', 'T')->get()->pluck('title')->all());
        $this->assertCount(2, SearchableModel::search()->where('title', '>=', 'A')->get());
    }

    public function testItCanFilterWithLessThanOrEqual(): void
    {
        $this->createAbigailAndTaylor();

        $this->assertSame(['Abigail Otwell'], SearchableModel::search()->where('title', '<=', 'Abigail Otwell')->get()->pluck('title')->all());
        $this->assertCount(2, SearchableModel::search()->where('title', '<=', 'Taylor Otwell')->get());
    }

    public function testItCanFilterWithNotEqual(): void
    {
        $this->createAbigailAndTaylor();

        $this->assertSame(['Taylor Otwell'], SearchableModel::search()->where('title', '!=', 'Abigail Otwell')->get()->pluck('title')->all());
        $this->assertSame(['Abigail Otwell'], SearchableModel::search()->where('title', '!=', 'Taylor Otwell')->get()->pluck('title')->all());
    }

    public function testItCanFilterWithMultipleWhereComparisons(): void
    {
        SearchableModel::create(['title' => 'First', 'body' => 'Body']);
        $second = SearchableModel::create(['title' => 'Second', 'body' => 'Body']);
        $third = SearchableModel::create(['title' => 'Third', 'body' => 'Body']);
        SearchableModel::create(['title' => 'Fourth', 'body' => 'Body']);

        $results = SearchableModel::search('')
            ->where('id', '>=', $second->id)
            ->where('id', '<=', $third->id)
            ->get();

        $this->assertSame([$third->id, $second->id], $results->pluck('id')->all());
    }

    public function testSearchWithWhereInClause(): void
    {
        $model1 = SearchableModel::create(['title' => 'Test A', 'body' => 'Body']);
        $model2 = SearchableModel::create(['title' => 'Test B', 'body' => 'Body']);
        $model3 = SearchableModel::create(['title' => 'Test C', 'body' => 'Body']);

        $results = SearchableModel::search('')
            ->whereIn('id', [$model1->id, $model2->id])
            ->get();

        $this->assertCount(2, $results);
    }

    public function testSearchWithLimit(): void
    {
        SearchableModel::create(['title' => 'First', 'body' => 'Body']);
        SearchableModel::create(['title' => 'Second', 'body' => 'Body']);
        SearchableModel::create(['title' => 'Third', 'body' => 'Body']);

        $results = SearchableModel::search('')->take(2)->get();

        $this->assertCount(2, $results);
    }

    public function testSearchWithPagination(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            SearchableModel::create(['title' => "Item {$i}", 'body' => 'Body']);
        }

        $page1 = SearchableModel::search('')->paginate(3, 'page', 1);
        $page2 = SearchableModel::search('')->paginate(3, 'page', 2);

        $this->assertCount(3, $page1->items());
        $this->assertCount(3, $page2->items());
        $this->assertEquals(10, $page1->total());
    }

    public function testSearchWithOrderBy(): void
    {
        SearchableModel::create(['title' => 'B Item', 'body' => 'Body']);
        SearchableModel::create(['title' => 'A Item', 'body' => 'Body']);
        SearchableModel::create(['title' => 'C Item', 'body' => 'Body']);

        $results = SearchableModel::search('')
            ->orderBy('title', 'asc')
            ->get();

        $this->assertEquals('A Item', $results->first()->title);
        $this->assertEquals('C Item', $results->last()->title);
    }

    public function testSearchMatchesInBody(): void
    {
        SearchableModel::create(['title' => 'No match', 'body' => 'The quick brown fox']);
        SearchableModel::create(['title' => 'Also no match', 'body' => 'Lazy dog']);

        $results = SearchableModel::search('fox')->get();

        $this->assertCount(1, $results);
        $this->assertEquals('No match', $results->first()->title);
    }

    public function testSearchIsCaseInsensitive(): void
    {
        SearchableModel::create(['title' => 'UPPERCASE', 'body' => 'Body']);
        SearchableModel::create(['title' => 'lowercase', 'body' => 'Body']);

        $results = SearchableModel::search('uppercase')->get();
        $this->assertCount(1, $results);

        $results = SearchableModel::search('LOWERCASE')->get();
        $this->assertCount(1, $results);
    }

    public function testItCanRetrieveResultsWithNullSearch(): void
    {
        $this->createAbigailAndTaylor();

        $this->assertCount(2, SearchableModel::search(null)->get());
    }

    public function testItSearchesForWhitespaceLiterally(): void
    {
        $this->createAbigailAndTaylor();

        $this->assertCount(0, SearchableModel::search('  ')->get());
    }

    public function testItCanRetrieveResultsForZero(): void
    {
        SearchableModel::create(['title' => 'Contains 0', 'body' => 'Body']);
        SearchableModel::create(['title' => 'No match', 'body' => 'Body']);

        $results = SearchableModel::search('0')->get();

        $this->assertCount(1, $results);
        $this->assertSame('Contains 0', $results->first()->title);
    }

    public function testItCanPaginateResultsForZero(): void
    {
        SearchableModel::create(['title' => 'Agent 0', 'body' => 'Body']);
        $second = SearchableModel::create(['title' => 'Agent 00', 'body' => 'Body']);
        SearchableModel::create(['title' => 'No match', 'body' => 'Body']);

        $page = SearchableModel::search('0')->orderBy('id')->paginate(1, 'page', 2);

        $this->assertSame(2, $page->total());
        $this->assertSame([$second->id], $page->getCollection()->modelKeys());
    }

    public function testUpdateAndDeleteAreNoOps(): void
    {
        $model = SearchableModel::create(['title' => 'Test', 'body' => 'Body']);
        $engine = new CollectionEngine;

        // These should not throw exceptions
        $engine->update($model->newCollection([$model]));
        $engine->delete($model->newCollection([$model]));
        $engine->flush($model);

        $this->assertTrue(SearchableModel::query()->whereKey($model->getKey())->exists());
    }

    public function testCreateAndDeleteIndexAreNoOps(): void
    {
        $engine = new CollectionEngine;

        $this->assertNull($engine->createIndex('test'));
        $this->assertNull($engine->deleteIndex('test'));
    }

    public function testGetTotalCountReturnsCorrectCount(): void
    {
        SearchableModel::create(['title' => 'First', 'body' => 'Body']);
        SearchableModel::create(['title' => 'Second', 'body' => 'Body']);

        $builder = SearchableModel::search('');
        $engine = new CollectionEngine;
        $results = $engine->search($builder);

        $this->assertEquals(2, $engine->getTotalCount($results));
    }

    /**
     * Create the models used by the where comparison tests.
     */
    private function createAbigailAndTaylor(): void
    {
        SearchableModel::create(['title' => 'Taylor Otwell', 'body' => 'Body']);
        SearchableModel::create(['title' => 'Abigail Otwell', 'body' => 'Body']);
    }
}
