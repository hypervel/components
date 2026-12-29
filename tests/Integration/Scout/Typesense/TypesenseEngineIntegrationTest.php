<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Typesense;

use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Jobs\RemoveFromSearch;
use Hypervel\Scout\Searchable;
use Hypervel\Tests\Integration\Scout\Typesense\Fixtures\Models\TypesenseSearchableModel;

use function array_column;
use function array_fill;
use function array_merge;
use function implode;
use function serialize;
use function sort;
use function strlen;
use function unserialize;

/**
 * Integration tests for TypesenseEngine core operations.
 */
class TypesenseEngineIntegrationTest extends TypesenseScoutIntegrationTestCase
{
    public function testUpdateIndexesModelsInTypesense(): void
    {
        $model = TypesenseSearchableModel::create(['title' => 'Test Document', 'body' => 'Content here']);

        $this->engine->update(new EloquentCollection([$model]));

        $results = $this->typesense->collections[$model->searchableAs()]->documents->search([
            'q' => 'Test',
            'query_by' => 'title',
        ]);

        $this->assertSame(1, $results['found']);
        $this->assertSame('Test Document', $results['hits'][0]['document']['title']);
    }

    public function testUpdateWithMultipleModels(): void
    {
        $models = new EloquentCollection([
            TypesenseSearchableModel::create(['title' => 'First', 'body' => 'Body 1']),
            TypesenseSearchableModel::create(['title' => 'Second', 'body' => 'Body 2']),
            TypesenseSearchableModel::create(['title' => 'Third', 'body' => 'Body 3']),
        ]);

        $this->engine->update($models);

        $results = $this->typesense->collections[$models->first()->searchableAs()]->documents->search([
            'q' => '*',
            'query_by' => 'title',
        ]);

        $this->assertSame(3, $results['found']);
    }

    public function testDeleteRemovesModelsFromTypesense(): void
    {
        $model = TypesenseSearchableModel::create(['title' => 'To Delete', 'body' => 'Content']);

        $this->engine->update(new EloquentCollection([$model]));

        // Verify it exists
        $results = $this->typesense->collections[$model->searchableAs()]->documents->search([
            'q' => 'Delete',
            'query_by' => 'title',
        ]);
        $this->assertSame(1, $results['found']);

        // Delete it
        $this->engine->delete(new EloquentCollection([$model]));

        // Verify it's gone
        $results = $this->typesense->collections[$model->searchableAs()]->documents->search([
            'q' => 'Delete',
            'query_by' => 'title',
        ]);
        $this->assertSame(0, $results['found']);
    }

    public function testDeleteMatchesExactIdsAndTreatsCommasLiterally(): void
    {
        $models = new EloquentCollection;
        foreach (['01', 'a..b', 'x,y', '1', 'x', 'y'] as $id) {
            $models->push((new TypesenseSearchableModel(['id' => $id, 'title' => 'Article']))->setKeyType('string'));
        }
        $this->engine->update($models);

        $this->engine->delete($models->take(3));

        $results = $this->typesense->collections[$models->first()->indexableAs()]->documents->search([
            'q' => '*',
            'query_by' => 'title',
        ]);

        $remaining = array_column(array_column($results['hits'], 'document'), 'id');
        sort($remaining);

        $this->assertSame(['1', 'x', 'y'], $remaining);
    }

    public function testSearchReturnsMatchingResults(): void
    {
        TypesenseSearchableModel::create(['title' => 'PHP Programming', 'body' => 'Learn PHP']);
        TypesenseSearchableModel::create(['title' => 'JavaScript Guide', 'body' => 'Learn JS']);
        TypesenseSearchableModel::create(['title' => 'PHP Best Practices', 'body' => 'Advanced PHP']);

        TypesenseSearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));

        $results = TypesenseSearchableModel::search('PHP')->get();

        $this->assertCount(2, $results);
        $this->assertTrue($results->contains('title', 'PHP Programming'));
        $this->assertTrue($results->contains('title', 'PHP Best Practices'));
    }

    public function testSearchWithEmptyQueryReturnsAllDocuments(): void
    {
        TypesenseSearchableModel::create(['title' => 'First', 'body' => 'Body']);
        TypesenseSearchableModel::create(['title' => 'Second', 'body' => 'Body']);

        TypesenseSearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));

        $results = TypesenseSearchableModel::search('')->get();

        $this->assertCount(2, $results);
    }

    public function testPaginateReturnsCorrectPage(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            TypesenseSearchableModel::create(['title' => "Item {$i}", 'body' => 'Body']);
        }

        TypesenseSearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));

        $page1 = TypesenseSearchableModel::search('')->paginate(3, 'page', 1);
        $page2 = TypesenseSearchableModel::search('')->paginate(3, 'page', 2);

        $this->assertCount(3, $page1);
        $this->assertCount(3, $page2);
        $this->assertSame(10, $page1->total());
    }

    public function testFlushRemovesAllDocumentsFromCollection(): void
    {
        $models = new EloquentCollection([
            TypesenseSearchableModel::create(['title' => 'First', 'body' => 'Body']),
            TypesenseSearchableModel::create(['title' => 'Second', 'body' => 'Body']),
        ]);

        $this->engine->update($models);

        // Verify documents exist
        $results = $this->typesense->collections[$models->first()->searchableAs()]->documents->search([
            'q' => '*',
            'query_by' => 'title',
        ]);
        $this->assertSame(2, $results['found']);

        // Flush
        $this->engine->flush($models->first());

        // Verify collection is deleted (Typesense flush deletes the collection)
        $this->expectException(\Typesense\Exceptions\ObjectNotFound::class);
        $this->typesense->collections[$models->first()->searchableAs()]->retrieve();
    }

    public function testGetTotalCountReturnsCorrectCount(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            TypesenseSearchableModel::create(['title' => "Item {$i}", 'body' => 'Body']);
        }

        TypesenseSearchableModel::query()->get()->each(fn ($m) => $this->engine->update(new EloquentCollection([$m])));

        $builder = TypesenseSearchableModel::search('');
        $results = $this->engine->search($builder);

        $this->assertSame(5, $this->engine->getTotalCount($results));
    }

    public function testMapIdsReturnsCollectionOfIds(): void
    {
        $models = new EloquentCollection([
            TypesenseSearchableModel::create(['title' => 'First', 'body' => 'Body']),
            TypesenseSearchableModel::create(['title' => 'Second', 'body' => 'Body']),
        ]);

        $this->engine->update($models);

        $builder = TypesenseSearchableModel::search('');
        $results = $this->engine->search($builder);
        $ids = $this->engine->mapIds($results);

        $this->assertCount(2, $ids);
        $this->assertTrue($ids->contains((string) $models[0]->id));
        $this->assertTrue($ids->contains((string) $models[1]->id));
    }

    public function testKeysReturnsScoutKeys(): void
    {
        $models = new EloquentCollection([
            TypesenseSearchableModel::create(['title' => 'First', 'body' => 'Body']),
            TypesenseSearchableModel::create(['title' => 'Second', 'body' => 'Body']),
        ]);

        $this->engine->update($models);

        $keys = TypesenseSearchableModel::search('')->keys();

        $this->assertCount(2, $keys);
    }

    public function testGroupedSearchReturnsTheFirstHitOfEachGroupInSearchOrder(): void
    {
        $models = new EloquentCollection([
            TypesenseSearchableModel::createQuietly(['title' => 'First']),
            TypesenseSearchableModel::createQuietly(['title' => 'Second']),
            TypesenseSearchableModel::createQuietly(['title' => 'First']),
        ]);
        $this->engine->update($models);

        $search = TypesenseSearchableModel::search('*')
            ->options(['group_by' => 'title', 'sort_by' => 'ranking:desc'])
            ->take(250);

        $this->assertSame([$models[2]->id, $models[1]->id], $search->get()->modelKeys());
        $this->assertSame([(string) $models[2]->id, (string) $models[1]->id], $search->keys()->all());
        $this->assertSame([$models[2]->id, $models[1]->id], $search->cursor()->pluck('id')->all());
        $this->assertCount(0, $search->paginate(2, 'page', 2));
    }

    public function testResolvedWriteTargetOverridesSchemaName(): void
    {
        $model = TypesenseReadWriteSearchableModel::create([
            'title' => 'Write target',
            'body' => 'Content',
        ]);

        $this->engine->update(new EloquentCollection([$model]));

        $results = TypesenseReadWriteSearchableModel::search('Write')
            ->within($model->indexableAs())
            ->get();

        $this->assertSame([$model->id], $results->pluck('id')->all());
    }

    public function testQueuedRemovalDeletesStoredCustomScoutKeyAfterModelIsGone(): void
    {
        $model = TypesenseCustomScoutKeyModel::withoutSyncingToSearch(function () {
            return TypesenseCustomScoutKeyModel::create([
                'title' => 'Custom key',
                'body' => 'Content',
            ]);
        });

        $this->engine->update(new EloquentCollection([$model]));

        $document = $this->typesense->collections[$model->indexableAs()]
            ->documents[(string) $model->getScoutKey()]
            ->retrieve();

        $this->assertSame($model->getScoutKey(), $document['id']);

        $job = new RemoveFromSearch(new EloquentCollection([$model]));

        TypesenseCustomScoutKeyModel::query()->whereKey($model->getKey())->delete();

        unserialize(serialize($job))->handle();

        $this->expectException(\Typesense\Exceptions\ObjectNotFound::class);

        $this->typesense->collections[$model->indexableAs()]
            ->documents[(string) $model->getScoutKey()]
            ->retrieve();
    }

    public function testItCanUseUserProvidedEmbeddingsForSemanticSearch(): void
    {
        $model = new TypesenseEmbeddingModel;
        $dimensions = 384;

        config()->set('scout.typesense.model-settings.' . TypesenseEmbeddingModel::class, [
            'collection-schema' => [
                'fields' => [
                    ['name' => 'id', 'type' => 'string'],
                    ['name' => 'name', 'type' => 'string'],
                    ['name' => 'embedding', 'type' => 'float[]', 'num_dim' => $dimensions],
                ],
            ],
            'search-parameters' => [
                'query_by' => 'name',
            ],
        ]);

        $engine = new TypesenseEngine($this->typesense, 1000, [
            'model-settings' => [
                TypesenseEmbeddingModel::class => [
                    'embedding' => [
                        'attribute' => 'embedding',
                        'dimensions' => $dimensions,
                    ],
                ],
            ],
        ]);

        $catVector = array_fill(0, $dimensions, 0.001953125);
        $catVector[0] = 1.0;

        $rocketVector = array_fill(0, $dimensions, 0.001953125);
        $rocketVector[$dimensions - 1] = 1.0;

        $cat = new TypesenseEmbeddingModel(['id' => 1, 'name' => 'A sleeping cat']);
        $cat->setAttribute('embedding', $catVector);

        $rocket = new TypesenseEmbeddingModel(['id' => 2, 'name' => 'A rocket launch']);
        $rocket->setAttribute('embedding', $rocketVector);

        $engine->update($model->newCollection([$cat, $rocket]));

        // The serialized query vector exceeds Typesense's 4,000 character query string limit.
        $this->assertGreaterThan(4000, strlen(implode(', ', $catVector)));

        $results = $engine->search(
            (new Builder($model, 'a relaxed pet'))
                ->options(['vector' => $catVector])
                ->semantic()
        );

        $this->assertSame('1', $results['hits'][0]['document']['id']);

        $results = $engine->search(
            (new Builder($model, 'rocket'))
                ->options(['vector' => $rocketVector])
                ->hybrid()
        );

        $this->assertSame('2', $results['hits'][0]['document']['id']);
    }

    public function testItCreatesMissingCollectionsUsingTheIndexableName(): void
    {
        $model = new TypesenseVersionedModel;

        config()->set('scout.typesense.model-settings.' . TypesenseVersionedModel::class, [
            'collection-schema' => [
                'fields' => [
                    ['name' => 'id', 'type' => 'string'],
                    ['name' => 'name', 'type' => 'string'],
                ],
            ],
        ]);

        $engine = new TypesenseEngine($this->typesense, 1000);

        $engine->update($model->newCollection([
            new TypesenseVersionedModel(['id' => 1, 'name' => 'Hypervel Scout']),
            new TypesenseVersionedModel(['id' => 2, 'name' => 'Hypervel Framework']),
        ]));

        $this->assertSame(2, $this->typesense->collections[$model->indexableAs()]->retrieve()['num_documents']);
        $this->assertFalse(rescue(fn () => $this->typesense->collections[$model->searchableAs()]->retrieve(), false, false));
    }
}

class TypesenseEmbeddingModel extends Model
{
    use Searchable;

    protected array $fillable = ['id', 'name'];

    public bool $timestamps = false;

    /**
     * Get the index name for the model when searching.
     */
    public function searchableAs(): string
    {
        return config()->string('scout.prefix') . 'semantic';
    }

    /**
     * Get the indexable data array for the model.
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
        ];
    }

    /**
     * Get the precomputed vector to index.
     *
     * @return array<int, float|int>
     */
    public function toSearchableEmbedding(): array
    {
        return $this->embedding;
    }
}

class TypesenseVersionedModel extends Model
{
    use Searchable;

    protected array $fillable = ['id', 'name'];

    public bool $timestamps = false;

    /**
     * Get the index name for the model when searching.
     */
    public function searchableAs(): string
    {
        return config()->string('scout.prefix') . 'versioned';
    }

    /**
     * Get the index name for the model when indexing.
     */
    public function indexableAs(): string
    {
        return $this->searchableAs() . '_v2';
    }

    /**
     * Get the indexable data array for the model.
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
        ];
    }
}

class TypesenseReadWriteSearchableModel extends TypesenseSearchableModel
{
    public function indexableAs(): string
    {
        return $this->searchableAs() . '_write';
    }

    public function typesenseCollectionSchema(): array
    {
        return array_merge(parent::typesenseCollectionSchema(), [
            'name' => $this->searchableAs() . '_stale',
        ]);
    }
}

class TypesenseCustomScoutKeyModel extends TypesenseSearchableModel
{
    public function getScoutKey(): mixed
    {
        return 'custom-key.' . $this->id;
    }

    public function toSearchableArray(): array
    {
        return array_merge(parent::toSearchableArray(), [
            'id' => (string) $this->getScoutKey(),
        ]);
    }
}
