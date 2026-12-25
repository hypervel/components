<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit\Jobs;

use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Jobs\RemoveableScoutCollection;
use Hypervel\Scout\Jobs\RemoveFromSearch;
use Hypervel\Scout\Jobs\RemoveFromSearchUniquely;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Scout\Fixtures\Models\CustomScoutKeyModel;
use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use Hypervel\Tests\Scout\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

use function hash;
use function json_encode;
use function serialize;
use function unserialize;

/**
 * Tests for RemoveFromSearch job.
 */
class RemoveFromSearchTest extends TestCase
{
    use VerifiesDoubles;

    public function testHandleCallsEngineDelete(): void
    {
        $model1 = new SearchableModel(['title' => 'First', 'body' => 'Content']);
        $model1->id = 1;

        $model2 = new SearchableModel(['title' => 'Second', 'body' => 'Content']);
        $model2->id = 2;

        $collection = new Collection([$model1, $model2]);

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('runDelete')
            ->with(Argument::satisfies(function ($models) {
                return $models instanceof RemoveableScoutCollection
                    && $models->count() === 2;
            }));

        $manager = Double::for(EngineManager::class)->strict();
        $manager->allows('engine')->returns($engine);
        $this->app->instance(EngineManager::class, $manager);

        $job = new RemoveFromSearch($collection);
        $job->handle();
    }

    public function testHandleDoesNothingForEmptyCollection(): void
    {
        $collection = new Collection([]);

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('runDelete')->never();

        $manager = Double::for(EngineManager::class)->strict();
        $manager->allows('engine')->returns($engine);
        $this->app->instance(EngineManager::class, $manager);

        $job = new RemoveFromSearch($collection);
        $job->handle();
    }

    public function testConstructorWrapsCollectionInRemoveableScoutCollection(): void
    {
        $model = new SearchableModel(['title' => 'Test', 'body' => 'Content']);
        $model->id = 1;

        $collection = new Collection([$model]);

        $job = new RemoveFromSearch($collection);

        $this->assertInstanceOf(RemoveableScoutCollection::class, $job->models);
        $this->assertCount(1, $job->models);
    }

    public function testModelsAreRestoredWithoutQueryingTheDatabase(): void
    {
        $model = SearchableModel::create(['title' => 'Removed', 'body' => 'Content']);
        $job = new RemoveFromSearch(Collection::make([$model]));

        SearchableModel::query()->whereKey($model->getKey())->delete();

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        /** @var RemoveFromSearch $restored */
        $restored = unserialize(serialize($job));

        $this->assertSame([], $connection->getQueryLog());
        $this->assertInstanceOf(SearchableModel::class, $restored->models->first());
        $this->assertSame($model->getScoutKey(), $restored->models->first()->getAttribute('id'));
    }

    public function testCustomScoutKeyAndConnectionAreRestoredExactly(): void
    {
        $model = (new CustomScoutKeyModel)->setConnection('archive');
        $model->id = 42;

        /** @var RemoveFromSearch $restored */
        $restored = unserialize(serialize(new RemoveFromSearch(Collection::make([$model]))));
        $restoredModel = $restored->models->first();

        $this->assertInstanceOf(CustomScoutKeyModel::class, $restoredModel);
        $this->assertSame('archive', $restoredModel->getConnectionName());
        $this->assertSame('string', $restoredModel->getKeyType());
        $this->assertSame('custom-key-42', $restoredModel->getAttribute('id'));
    }

    public function testMorphAliasesAreResolvedWhileRestoringModels(): void
    {
        Relation::morphMap(['searchable' => SearchableModel::class]);
        ModelIdentifier::useMorphMap();

        $model = new SearchableModel;
        $model->id = 1;

        /** @var RemoveFromSearch $restored */
        $restored = unserialize(serialize(new RemoveFromSearch(Collection::make([$model]))));

        $this->assertInstanceOf(SearchableModel::class, $restored->models->first());
        $this->assertSame(1, $restored->models->first()->getAttribute('id'));
    }

    public function testJobPropertiesAreSetFromConfig(): void
    {
        config()->set('scout.jobs', [
            'tries' => 3,
            'backoff' => [1, 5, 10],
            'max_exceptions' => 2,
        ]);

        $job = new RemoveFromSearch(Collection::make([$this->model(1)]));

        $this->assertSame(3, $job->tries);
        $this->assertSame([1, 5, 10], $job->backoff);
        $this->assertSame(2, $job->maxExceptions);
    }

    public function testJobPropertiesAreNotSetWithoutConfig(): void
    {
        $job = new RemoveFromSearch(Collection::make([$this->model(1)]));

        $this->assertNull($job->tries);
        $this->assertNull($job->backoff);
        $this->assertNull($job->maxExceptions);
    }

    public function testSubclassJobPropertiesAreNotOverriddenByConfig(): void
    {
        config()->set('scout.jobs', [
            'tries' => 1,
            'backoff' => [1, 5, 10],
            'max_exceptions' => 1,
        ]);

        $job = new OverriddenRemoveFromSearch(Collection::make([$this->model(1)]));

        $this->assertSame(5, $job->tries);
        $this->assertSame([2, 4, 8, 16, 32], $job->backoff());
        $this->assertSame(3, $job->maxExceptions);
    }

    public function testJobFailsOnTimeoutByDefault(): void
    {
        $job = new RemoveFromSearch(Collection::make([$this->model(1)]));

        $this->assertTrue($job->failOnTimeout);
    }

    public function testSubclassCanOptOutOfFailingOnTimeout(): void
    {
        $job = new OverriddenRemoveFromSearch(Collection::make([$this->model(1)]));

        $this->assertFalse($job->failOnTimeout);
    }

    public function testUniqueIdIsBasedOnTheClassAndScoutKeys(): void
    {
        $models = Collection::make([$this->model(2), $this->model(1)]);

        $expected = hash('sha256', json_encode([
            $models->first()->indexableAs(),
            $models->first()->getConnectionName(),
            SearchableModel::class,
            [1, 2],
        ], JSON_THROW_ON_ERROR));

        $job = new RemoveFromSearchUniquely($models);

        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame(3600, $job->uniqueFor);
        $this->assertSame($expected, $job->uniqueId());
    }

    public function testUniqueIdIsNotAffectedByModelOrder(): void
    {
        $models = Collection::make([$this->model(3), $this->model(1), $this->model(2)]);

        $this->assertSame(
            (new RemoveFromSearchUniquely($models))->uniqueId(),
            (new RemoveFromSearchUniquely($models->reverse()->values()))->uniqueId()
        );
    }

    public function testUniqueIdDiffersForDifferentModels(): void
    {
        $this->assertNotSame(
            (new RemoveFromSearchUniquely(Collection::make([$this->model(1), $this->model(2)])))->uniqueId(),
            (new RemoveFromSearchUniquely(Collection::make([$this->model(3), $this->model(4)])))->uniqueId()
        );
    }

    private function model(int $id): SearchableModel
    {
        return (new SearchableModel)->setAttribute('id', $id);
    }
}

class OverriddenRemoveFromSearch extends RemoveFromSearch
{
    public $tries = 5;

    public $maxExceptions = 3;

    public bool $failOnTimeout = false;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [2, 4, 8, 16, 32];
    }
}
