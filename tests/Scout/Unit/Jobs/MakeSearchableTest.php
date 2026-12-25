<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit\Jobs;

use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Jobs\MakeSearchable;
use Hypervel\Scout\Jobs\MakeSearchableUniquely;
use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use Hypervel\Tests\Scout\Fixtures\Models\SoftDeletableSearchableModel;
use Hypervel\Tests\Scout\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use JsonException;

use function hash;
use function json_encode;

class MakeSearchableTest extends TestCase
{
    use VerifiesDoubles;

    public function testHandlePassesTheCollectionToEngine(): void
    {
        $job = new MakeSearchable($collection = Collection::make([
            $this->model(1),
        ]));

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('runUpdate')->with(Argument::same($collection));

        $manager = Double::for(EngineManager::class)->strict();
        $manager->allows('engine')->returns($engine);
        $this->app->instance(EngineManager::class, $manager);

        $job->handle();
    }

    public function testHandleSkipsModelsSoftDeletedAfterTheJobWasDispatched(): void
    {
        $job = new MakeSearchable(Collection::make([
            $this->softDeletableModel(1),
            $this->softDeletableModel(2, trashed: true),
            $this->softDeletableModel(3),
        ]));

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('runUpdate')
            ->with(Argument::satisfies(fn (Collection $models): bool => $models->modelKeys() === [1, 3]));

        $manager = Double::for(EngineManager::class)->strict();
        $manager->allows('engine')->returns($engine);
        $this->app->instance(EngineManager::class, $manager);

        $job->handle();
    }

    public function testHandleDoesNotCallEngineWhenAllModelsWereSoftDeleted(): void
    {
        $job = new MakeSearchable(Collection::make([
            $this->softDeletableModel(1, trashed: true),
            $this->softDeletableModel(2, trashed: true),
        ]));

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('runUpdate')->never();

        $manager = Double::for(EngineManager::class)->strict();
        $manager->allows('engine')->returns($engine);
        $this->app->instance(EngineManager::class, $manager);

        $job->handle();
    }

    public function testHandleKeepsSoftDeletedModelsWhenSoftDeleteIsEnabled(): void
    {
        config()->set('scout.soft_delete', true);

        $job = new MakeSearchable(Collection::make([
            $this->softDeletableModel(1),
            $this->softDeletableModel(2, trashed: true),
        ]));

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('runUpdate')
            ->with(Argument::satisfies(fn (Collection $models): bool => $models->modelKeys() === [1, 2]));

        $manager = Double::for(EngineManager::class)->strict();
        $manager->allows('engine')->returns($engine);
        $this->app->instance(EngineManager::class, $manager);

        $job->handle();
    }

    public function testJobPropertiesAreSetFromConfig(): void
    {
        config()->set('scout.jobs', [
            'tries' => 3,
            'backoff' => [1, 5, 10],
            'max_exceptions' => 2,
        ]);

        $job = new MakeSearchable(Collection::make([$this->model(1)]));

        $this->assertSame(3, $job->tries);
        $this->assertSame([1, 5, 10], $job->backoff);
        $this->assertSame(2, $job->maxExceptions);
    }

    public function testJobPropertiesAreNotSetWithoutConfig(): void
    {
        $job = new MakeSearchable(Collection::make([$this->model(1)]));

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

        $job = new OverriddenMakeSearchable(Collection::make([$this->model(1)]));

        $this->assertSame(5, $job->tries);
        $this->assertSame([2, 4, 8, 16, 32], $job->backoff());
        $this->assertSame(3, $job->maxExceptions);
    }

    public function testJobFailsOnTimeoutByDefault(): void
    {
        $job = new MakeSearchable(Collection::make([$this->model(1)]));

        $this->assertTrue($job->failOnTimeout);
    }

    public function testSubclassCanOptOutOfFailingOnTimeout(): void
    {
        $job = new OverriddenMakeSearchable(Collection::make([$this->model(1)]));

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

        $job = new MakeSearchableUniquely($models);

        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame(3600, $job->uniqueFor);
        $this->assertSame($expected, $job->uniqueId());
    }

    public function testUniqueIdIsNotAffectedByModelOrder(): void
    {
        $models = Collection::make([$this->model(3), $this->model(1), $this->model(2)]);

        $this->assertSame(
            (new MakeSearchableUniquely($models))->uniqueId(),
            (new MakeSearchableUniquely($models->reverse()->values()))->uniqueId()
        );
    }

    public function testUniqueIdDiffersForDifferentModels(): void
    {
        $this->assertNotSame(
            (new MakeSearchableUniquely(Collection::make([$this->model(1), $this->model(2)])))->uniqueId(),
            (new MakeSearchableUniquely(Collection::make([$this->model(3), $this->model(4)])))->uniqueId()
        );
    }

    public function testUniqueIdDiffersForDifferentModelClasses(): void
    {
        $first = Collection::make([$this->model(1)]);
        $second = Collection::make([(new OtherUniqueSearchableModel)->setAttribute('id', 1)]);

        $this->assertNotSame(
            (new MakeSearchableUniquely($first))->uniqueId(),
            (new MakeSearchableUniquely($second))->uniqueId()
        );
    }

    public function testUniqueIdDiffersForDifferentIndexesAndConnections(): void
    {
        $uniqueId = static function (string $index, string $connection): string {
            $model = (new IndexRoutedUniqueSearchableModel)->setAttribute('id', 1)->setConnection($connection);
            $model->index = $index;

            return (new MakeSearchableUniquely(Collection::make([$model])))->uniqueId();
        };

        $this->assertNotSame($uniqueId('tenant_a', 'shared'), $uniqueId('tenant_b', 'shared'));
        $this->assertNotSame($uniqueId('shared', 'tenant_a'), $uniqueId('shared', 'tenant_b'));
    }

    public function testUniqueIdCanBeReadAfterEveryModelWasDeleted(): void
    {
        $this->assertSame(
            hash('sha256', json_encode([null, null, null, []], JSON_THROW_ON_ERROR)),
            (new MakeSearchableUniquely(new Collection))->uniqueId(),
        );
    }

    public function testInvalidScoutKeyJsonFailsLoudly(): void
    {
        $models = Collection::make([(new InvalidUniqueSearchableModel)->setAttribute('id', 1)]);

        $this->expectException(JsonException::class);

        (new MakeSearchableUniquely($models))->uniqueId();
    }

    private function model(int $id): SearchableModel
    {
        return (new SearchableModel)->setAttribute('id', $id);
    }

    /**
     * Create a soft-deletable searchable model instance.
     */
    private function softDeletableModel(int $id, bool $trashed = false): SoftDeletableSearchableModel
    {
        return (new SoftDeletableSearchableModel)->forceFill([
            'id' => $id,
            'deleted_at' => $trashed ? now() : null,
        ]);
    }
}

class OverriddenMakeSearchable extends MakeSearchable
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

class OtherUniqueSearchableModel extends SearchableModel
{
}

class IndexRoutedUniqueSearchableModel extends SearchableModel
{
    public string $index;

    /**
     * Get the index name for the model when indexing.
     */
    public function indexableAs(): string
    {
        return $this->index;
    }
}

class InvalidUniqueSearchableModel extends SearchableModel
{
    public function getScoutKey(): mixed
    {
        return "\xB1\x31";
    }
}
