<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit\Engines;

use Algolia\AlgoliaSearch\Api\SearchClient as AlgoliaSearchClient;
use Algolia\AlgoliaSearch\Exceptions\NotFoundException;
use Hypervel\Context\RequestContext;
use Hypervel\Coroutine\WaitGroup;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Http\Request;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\EngineOperationObserver;
use Hypervel\Scout\EngineOperation;
use Hypervel\Scout\EngineOperationRunner;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Exceptions\NotSupportedException;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Jobs\RemoveableScoutCollection;
use Hypervel\Scout\Scout;
use Hypervel\Scout\Searchable;
use Hypervel\Support\LazyCollection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

use function array_column;
use function Hypervel\Coroutine\go;
use function sort;
use function usleep;

class AlgoliaEngineTest extends TestCase
{
    use VerifiesDoubles;

    public function testUpdateSavesObjects(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('saveObjects')
            ->with('users', [
                ['id' => 1, 'name' => 'Taylor', 'objectID' => 1],
            ]);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('users');
        $model->allows('toSearchableArray')->returns(['id' => 1, 'name' => 'Taylor']);
        $model->allows('scoutMetadata')->returns([]);
        $model->allows('getScoutKey')->returns(1);

        $engine->update(new EloquentCollection([$model]));
    }

    public function testUpdateEmptyCollectionDoesNothing(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('saveObjects')->never();

        $engine = new AlgoliaEngine($client);
        $engine->update(new EloquentCollection);
    }

    public function testUpdateFiltersOutEmptySearchableArrays(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('saveObjects')->never();

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('users');
        $model->allows('toSearchableArray')->returns([]);

        $engine->update(new EloquentCollection([$model]));
    }

    public function testUpdateIncludesScoutMetadata(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('saveObjects')
            ->with('users', [
                ['id' => 1, 'name' => 'Taylor', 'foo' => 'bar', 'objectID' => 1],
            ]);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('users');
        $model->allows('toSearchableArray')->returns(['id' => 1, 'name' => 'Taylor']);
        $model->allows('scoutMetadata')->returns(['foo' => 'bar']);
        $model->allows('getScoutKey')->returns(1);

        $engine->update(new EloquentCollection([$model]));
    }

    public function testUpdatePreparesTheFinalSearchableDocument(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('saveObjects')
            ->with('users', [[
                'name' => 'Taylor',
                '__soft_deleted' => 0,
                'objectID' => 1,
                'tenant_id' => 42,
            ]]);

        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('users');
        $model->allows('toSearchableArray')->returns(['name' => 'Taylor']);
        $model->allows('scoutMetadata')->returns(['__soft_deleted' => 0]);
        $model->allows('getScoutKey')->returns(1);

        Scout::prepareSearchableDocumentUsing(function (
            array $document,
            Model $givenModel,
            Engine $givenEngine
        ) use ($model, $engine): array {
            $this->assertSame([
                'name' => 'Taylor',
                '__soft_deleted' => 0,
                'objectID' => 1,
            ], $document);
            $this->assertSame($model, $givenModel);
            $this->assertSame($engine, $givenEngine);

            return [...$document, 'tenant_id' => 42];
        });

        $engine->update(new EloquentCollection([$model]));
    }

    public function testUpdateWithSoftDeletesAddsSoftDeleteMetadata(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('saveObjects')
            ->with('users', Argument::satisfies(function ($objects) {
                return isset($objects[0]['__soft_deleted']);
            }));

        $engine = new AlgoliaEngine($client, softDelete: true);

        $model = Double::for(AlgoliaTestSoftDeleteModel::class)->strict();
        $model->allows('indexableAs')->returns('users');
        $model->allows('toSearchableArray')->returns(['id' => 1, 'name' => 'Taylor']);
        $model->allows('scoutMetadata')->returns(['__soft_deleted' => 0]);
        $model->allows('getScoutKey')->returns(1);
        $model->expects('pushSoftDeleteMetadata');

        $engine->update(new EloquentCollection([$model]));
    }

    public function testDeleteRemovesObjects(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('deleteObjects')
            ->with('users', [1]);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('users');
        $model->allows('getScoutKey')->returns(1);
        $model->allows('getScoutKeyName')->returns('id');

        $engine->delete(new EloquentCollection([$model]));
    }

    public function testDeleteWithCustomScoutKey(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('deleteObjects')
            ->with('chirps', ['my-key']);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('chirps');
        $model->allows('getScoutKey')->returns('my-key');
        $model->allows('getScoutKeyName')->returns('scout_id');

        $engine->delete(new EloquentCollection([$model]));
    }

    public function testDeleteWithRemoveableScoutCollection(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('deleteObjects')
            ->with('chirps', ['my-key']);

        $engine = new AlgoliaEngine($client);

        // RemoveableScoutCollection reads attributes through pluck(), so use a real model.
        $model = new AlgoliaTestChirpModel;
        $model->setRawAttributes(['scout_id' => 'my-key']);

        $collection = new RemoveableScoutCollection([$model]);

        $engine->delete($collection);
    }

    public function testDeleteEmptyCollection(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteObjects')->never();

        $engine = new AlgoliaEngine($client);
        $engine->delete(new EloquentCollection);
    }

    public function testDeleteIndex(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('deleteIndex')
            ->with('users')
            ->returns(['taskID' => 123]);

        $engine = new AlgoliaEngine($client);

        $result = $engine->deleteIndex('users');

        $this->assertEquals(['taskID' => 123], $result);
    }

    public function testFlush(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('clearObjects')
            ->with('users');

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('indexableAs')->returns('users');

        $engine->flush($model);
    }

    public function testDeleteByFilterPreparesTheBuilderAndUsesTheDefaultWriteIndex(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteBy')
            ->with('users_write', [
                'filters' => "(visibility:public) AND (status:'active' AND tenant_id = 42)",
            ])
            ->returns(['taskID' => 123]);
        $client->expects('waitForTask')
            ->with('users_write', 123)
            ->returns(['status' => 'published']);

        $runner = new EngineOperationRunner;
        $observer = new AlgoliaEngineOperationObserver;
        $runner->observe($observer);
        $engine = (new AlgoliaEngine($client))->setOperationRunner($runner, 'algolia');
        $this->assertInstanceOf(DeletesByFilter::class, $engine);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('indexableAs')->returns('users_write');
        $model->expects('searchableAs')->never();
        $builder = (new Builder($model, ''))
            ->options(['filters' => 'visibility:public'])
            ->where('status', 'active');

        Scout::prepareBuilderUsing(function (Builder $givenBuilder, Engine $givenEngine) use ($builder, $engine): void {
            $this->assertSame($builder, $givenBuilder);
            $this->assertSame($engine, $givenEngine);
            $givenBuilder->where('tenant_id', 42);
        });

        $engine->deleteByFilter($builder);

        $this->assertCount(1, $observer->operations);
        $this->assertSame('delete_by_filter', $observer->operations[0]->operation);
        $this->assertSame('users_write', $observer->operations[0]->index);
    }

    public function testDeleteByFilterUsesAnExplicitIndex(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteBy')
            ->with('users_v2', ['filters' => 'tenant_id = 42'])
            ->returns(['taskID' => 123]);
        $client->expects('waitForTask')
            ->with('users_v2', 123)
            ->returns(['status' => 'published']);

        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('indexableAs')->never();
        $builder = (new Builder($model, ''))->within('users_v2')->where('tenant_id', 42);

        $engine->deleteByFilter($builder);
    }

    public function testDeleteByFilterTreatsAMissingIndexAsAlreadyDeleted(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteBy')
            ->with('users', ['filters' => 'tenant_id = 42'])
            ->throws(new NotFoundException('Index not found', 404));
        $client->expects('waitForTask')->never();

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('indexableAs')->returns('users');
        $builder = (new Builder($model, ''))->where('tenant_id', 42);

        (new AlgoliaEngine($client))->deleteByFilter($builder);
    }

    public function testDeleteByFilterRejectsAnEmptyFilterBeforeIo(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteBy')->never();
        $client->expects('waitForTask')->never();
        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('indexableAs')->never();
        $builder = new Builder($model, '');
        $prepared = false;

        Scout::prepareBuilderUsing(function () use (&$prepared): void {
            $prepared = true;
        });

        try {
            $engine->deleteByFilter($builder);
            $this->fail('Expected empty filter deletion to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Algolia filter deletion requires a non-empty filter.', $exception->getMessage());
        }

        $this->assertTrue($prepared);
    }

    public function testDeleteByFilterDoesNotNotifyObserversForAnEmptyFilter(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteBy')->never();
        $client->expects('waitForTask')->never();
        $observer = Double::for(EngineOperationObserver::class)->strict();
        $observer->expects('starting')->never();
        $observer->expects('finished')->never();
        $runner = new EngineOperationRunner;
        $runner->observe($observer);
        $engine = (new AlgoliaEngine($client))->setOperationRunner($runner, 'algolia');
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('indexableAs')->never();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Algolia filter deletion requires a non-empty filter.');

        $engine->deleteByFilter(new Builder($model, ''));
    }

    #[DataProvider('incompleteFilterDeletionTasks')]
    public function testDeleteByFilterRejectsAnIncompleteTask(?array $task): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('deleteBy')
            ->with('users', ['filters' => 'tenant_id = 42'])
            ->returns(['taskID' => 123]);
        $client->expects('waitForTask')
            ->with('users', 123)
            ->returns($task);

        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('indexableAs')->returns('users');
        $builder = (new Builder($model, ''))->where('tenant_id', 42);

        $this->expectException(ScoutException::class);
        $this->expectExceptionMessageIs('Algolia filter deletion did not complete successfully.');

        $engine->deleteByFilter($builder);
    }

    /**
     * Provide incomplete Algolia filter-deletion tasks.
     *
     * @return array<string, array{null|array{status: string}}>
     */
    public static function incompleteFilterDeletionTasks(): array
    {
        return [
            'swallowed polling failure' => [null],
            'non-published task' => [['status' => 'processing']],
        ];
    }

    public function testUpdateIndexSettings(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('setSettings')
            ->with('users', ['searchableAttributes' => ['name', 'email']]);

        $engine = new AlgoliaEngine($client);
        $engine->updateIndexSettings('users', ['searchableAttributes' => ['name', 'email']]);
    }

    public function testCreateIndexThrows(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $this->expectException(NotSupportedException::class);

        $engine->createIndex('users');
    }

    public function testSearchSendsCorrectParameters(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', ['query' => 'zonda', 'filters' => 'foo = 1'], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('foo', 1);

        $engine->search($builder);
    }

    #[DataProvider('filterCombinations')]
    public function testSearchComposesApplicationAndBuilderFilters(
        ?string $applicationFilters,
        bool $hasBuilderFilter,
        ?string $expectedFilters
    ): void {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $expected = ['query' => 'zonda'];

        if ($expectedFilters !== null) {
            $expected['filters'] = $expectedFilters;
        }

        $client->expects('searchSingleIndex')
            ->with('users', $expected, []);

        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');
        $builder = new Builder($model, 'zonda');

        if ($applicationFilters !== null) {
            $builder->options(['filters' => $applicationFilters]);
        }

        if ($hasBuilderFilter) {
            $builder->where('tenant_id', 42);
        }

        $engine->search($builder);
    }

    /**
     * Provide application and Builder filter combinations.
     *
     * @return array<string, array{null|string, bool, null|string}>
     */
    public static function filterCombinations(): array
    {
        return [
            'neither side' => [null, false, null],
            'application only' => ['status:active OR status:trial', false, 'status:active OR status:trial'],
            'builder only' => [null, true, 'tenant_id = 42'],
            'both sides' => [
                'status:active OR status:trial',
                true,
                '(status:active OR status:trial) AND (tenant_id = 42)',
            ],
        ];
    }

    public function testPaginateComposesApplicationAndBuilderFilters(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('searchSingleIndex')
            ->with('users', [
                'query' => 'zonda',
                'filters' => '(status:active OR status:trial) AND (tenant_id = 42)',
                'hitsPerPage' => 15,
                'page' => 1,
            ], []);

        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');
        $builder = (new Builder($model, 'zonda'))
            ->options(['filters' => 'status:active OR status:trial'])
            ->where('tenant_id', 42);

        $engine->paginate($builder, 15, 2);
    }

    public function testSearchCallbackReceivesFinalComposedOptions(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('searchSingleIndex')->never();
        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');
        $builder = new Builder($model, 'zonda', function ($givenClient, $query, $options) use ($client) {
            $this->assertSame($client, $givenClient);
            $this->assertSame('zonda', $query);
            $this->assertSame([
                'filters' => '(status:active OR status:trial) AND (tenant_id = 42)',
            ], $options);

            return ['hits' => [], 'nbHits' => 0];
        });
        $builder->options(['filters' => 'status:active OR status:trial'])->where('tenant_id', 42);

        $engine->search($builder);
    }

    public function testSearchSendsBooleanInequalityAndEscapedFilters(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', [
                'query' => 'zonda',
                'filters' => "is_live:true AND is_archived:false AND NOT status:'draft' AND NOT label:'manager\\'s draft\\\\review' AND NOT is_deleted:true AND is_featured>1 AND is_disabled<=0 AND rank>=10 AND score>=9223372036854775808 AND ratio<1.25 AND precise_ratio<1.2345678901234567 AND (is_featured:true OR is_featured:false) AND NOT is_hidden:true AND NOT is_hidden:false",
            ], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('is_live', true)
            ->where('is_archived', '=', false)
            ->where('status', '!=', 'draft')
            ->where('label', '!=', "manager's draft\\review")
            ->where('is_deleted', '!=', true)
            ->where('is_featured', '>', true)
            ->where('is_disabled', '<=', false)
            ->where('rank', '>=', 10)
            ->where('score', '>=', '9223372036854775808')
            ->where('ratio', '<', 1.25)
            ->where('precise_ratio', '<', 1.2345678901234567)
            ->whereIn('is_featured', [true, false])
            ->whereNotIn('is_hidden', [true, false]);

        $engine->search($builder);
    }

    public function testSearchPreservesNumericAndStringValueCategories(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', [
                'query' => 'zonda',
                'filters' => "integer = -10 AND decimal = 1.25 AND precise = 1.2345678901234567 AND large = 1234567890123456 AND small = 1.0e-5 AND NOT excluded = 42 AND numeric_string:'42' AND (numbers = 1 OR numbers = 2.5) AND NOT blocked = 3 AND NOT blocked = 4",
            ], []);

        $engine = new AlgoliaEngine($client);
        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('integer', -10)
            ->where('decimal', 1.25)
            ->where('precise', 1.2345678901234567)
            ->where('large', 1234567890123456.0)
            ->where('small', 0.00001)
            ->where('excluded', '!=', 42)
            ->where('numeric_string', '42')
            ->whereIn('numbers', [1, 2.5])
            ->whereNotIn('blocked', [3, 4]);

        $engine->search($builder);
    }

    public function testCustomFilterFormattingAppliesToNumericFilters(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', [
                'query' => 'zonda',
                'filters' => 'number = custom AND ordered>custom AND (numbers = custom OR numbers = custom)',
            ], []);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('number', 1)
            ->where('ordered', '>', 2)
            ->whereIn('numbers', [3, 4]);

        (new CustomFormattingAlgoliaEngine($client))->search($builder);
    }

    #[DataProvider('invalidFilterValues')]
    public function testSearchRejectsInvalidFilters(string $operator, mixed $value, string $message): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('searchSingleIndex')->never();

        $engine = new AlgoliaEngine($client);
        $builder = new Builder(Double::for(AlgoliaTestSearchableModel::class)->strict(), 'zonda');
        $builder->where('value', $operator, $value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $engine->search($builder);
    }

    /**
     * Provide invalid Algolia filter values.
     *
     * @return array<string, array{string, mixed, string}>
     */
    public static function invalidFilterValues(): array
    {
        return [
            'unsupported operator' => ['LIKE', "a' OR x:'y", 'Unsupported Algolia filter operator [LIKE].'],
            'null equality' => ['=', null, 'Algolia filters do not support null values.'],
            'null inequality' => ['!=', null, 'Algolia filters do not support null values.'],
            'null ordering' => ['>', null, 'Algolia filters do not support null values.'],
            'nonnumeric string ordering' => ['>', "1 OR x:'2", 'Algolia ordering filters require a numeric value.'],
            'leading-zero string ordering' => ['>', '01', 'Algolia ordering filters require a numeric value.'],
            'exponent string ordering' => ['>', '1e3', 'Algolia ordering filters require a numeric value.'],
            'non-scalar ordering' => ['>', [1, 2], 'Algolia filters require scalar values.'],
            'infinite float' => ['>', INF, 'Algolia filters require finite numeric values.'],
            'not-a-number float' => ['=', NAN, 'Algolia filters require finite numeric values.'],
            'array equality' => ['=', [1, 2], 'Algolia filters require scalar values.'],
        ];
    }

    public function testSearchSendsBackedEnumFilters(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', [
                'query' => 'zonda',
                'filters' => "status:'published' AND priority = 1 AND (statuses:'draft' OR statuses:'published') AND NOT priorities = 1 AND NOT priorities = 2",
            ], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('status', AlgoliaStringStatus::Published)
            ->where('priority', AlgoliaIntegerPriority::High)
            ->whereIn('statuses', [AlgoliaStringStatus::Draft, AlgoliaStringStatus::Published])
            ->whereNotIn('priorities', [AlgoliaIntegerPriority::High, AlgoliaIntegerPriority::Low]);

        $engine->search($builder);
    }

    public function testSearchPreservesStringZeroIndex(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('0', ['query' => 'zonda'], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->expects('searchableAs')->never();

        $builder = new Builder($model, 'zonda');
        $builder->within('0');

        $engine->search($builder);
    }

    public function testSearchSendsCorrectParametersForWhereInSearch(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', ['query' => 'zonda', 'filters' => 'foo = 1 AND (bar = 1 OR bar = 2)'], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('foo', 1)->whereIn('bar', [1, 2]);

        $engine->search($builder);
    }

    public function testSearchSendsCorrectParametersForEmptyWhereInSearch(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', ['query' => 'zonda', 'filters' => 'foo = 1 AND 0:1'], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('foo', 1)->whereIn('bar', []);

        $engine->search($builder);
    }

    public function testSearchSendsCorrectParametersForWhereNotInSearch(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', ['query' => 'zonda', 'filters' => 'NOT foo = 1 AND NOT foo = 2'], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->whereNotIn('foo', [1, 2]);

        $engine->search($builder);
    }

    public function testSearchIgnoresEmptyWhereNotIn(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', ['query' => 'zonda'], []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->whereNotIn('foo', []);

        $engine->search($builder);
    }

    public function testSearchSendsCorrectParametersForMixedSearch(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with(
                'users',
                ['query' => 'zonda', 'filters' => 'foo = 1 AND (bar = 1 OR bar = 2) AND NOT baz = 1 AND NOT baz = 2'],
                [],
            );

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'zonda');
        $builder->where('foo', 1)
            ->whereIn('bar', [1, 2])
            ->whereNotIn('baz', [1, 2]);

        $engine->search($builder);
    }

    public function testSearchWithCallbackUsesCallback(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('searchSingleIndex')->never();

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $called = false;
        $builder = new Builder($model, 'zonda', function ($c, $query, $options) use ($client, &$called) {
            $called = true;
            $this->assertSame($client, $c);
            $this->assertSame('zonda', $query);

            return ['hits' => [], 'nbHits' => 0];
        });

        $result = $engine->search($builder);

        $this->assertTrue($called);
        $this->assertEquals(['hits' => [], 'nbHits' => 0], $result);
    }

    public function testPaginateComputesCorrectPage(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', Argument::satisfies(function ($params) {
                return $params['hitsPerPage'] === 15 && $params['page'] === 1;
            }), []);

        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        $engine->paginate($builder, 15, 2);
    }

    public function testMapReturnsEmptyWhenNoHits(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('newCollection')->returns(new EloquentCollection);

        $builder = Double::for(Builder::class)->strict();

        $results = $engine->map($builder, ['hits' => []], $model);

        $this->assertCount(0, $results);
    }

    public function testMapPopulatesScoutMetadataFromUnderscoreKeys(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $searchableModel = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $searchableModel->allows('getScoutKey')->returns(1);
        $searchableModel->expects('withScoutMetadata')
            ->with('_rankingInfo', ['nbTypos' => 0]);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('getScoutModelsByIds')->returns(new EloquentCollection([$searchableModel]));

        $builder = Double::for(Builder::class)->strict();

        $results = $engine->map($builder, [
            'nbHits' => 1,
            'hits' => [
                ['objectID' => 1, 'id' => 1, '_rankingInfo' => ['nbTypos' => 0]],
            ],
        ], $model);

        $this->assertCount(1, $results);
    }

    public function testMapRespectsOrder(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $mockModels = [];
        // A database can also return "01" for the hit 1, which isn't the same key.
        foreach ([1, 2, 3, 4, '01'] as $id) {
            $mock = Double::for(AlgoliaTestSearchableModel::class)->strict();
            $mock->allows('getScoutKey')->returns($id);
            $mockModels[] = $mock;
        }

        $models = new EloquentCollection($mockModels);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('getScoutModelsByIds')->returns($models);

        $builder = Double::for(Builder::class)->strict();

        $results = $engine->map($builder, [
            'nbHits' => 4,
            'hits' => [
                ['objectID' => 1, 'id' => 1],
                ['objectID' => 2, 'id' => 2],
                ['objectID' => 4, 'id' => 4],
                ['objectID' => 3, 'id' => 3],
            ],
        ], $model);

        $this->assertCount(4, $results);
        $resultIds = $results->map(fn ($m) => $m->getScoutKey())->all();
        $this->assertSame([1, 2, 4, 3], $resultIds);
    }

    public function testLazyMapRespectsOrder(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $mockModels = [];
        // A database can also return "01" for the hit 1, which isn't the same key.
        foreach ([1, 2, 3, 4, '01'] as $id) {
            $mock = Double::for(AlgoliaTestSearchableModel::class)->strict();
            $mock->allows('getScoutKey')->returns($id);
            $mockModels[] = $mock;
        }

        $lazy = LazyCollection::make($mockModels);

        $queryBuilder = Double::for(EloquentBuilder::class)->strict();
        $queryBuilder->allows('cursor')->returns($lazy);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('queryScoutModelsByIds')->returns($queryBuilder);

        $builder = Double::for(Builder::class)->strict();

        $results = $engine->lazyMap($builder, [
            'nbHits' => 4,
            'hits' => [
                ['objectID' => 1, 'id' => 1],
                ['objectID' => 2, 'id' => 2],
                ['objectID' => 4, 'id' => 4],
                ['objectID' => 3, 'id' => 3],
            ],
        ], $model);

        $this->assertInstanceOf(LazyCollection::class, $results);
        $resultIds = $results->map(fn ($m) => $m->getScoutKey())->all();
        $this->assertSame([1, 2, 4, 3], $resultIds);
    }

    public function testGetTotalCount(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $this->assertEquals(42, $engine->getTotalCount(['nbHits' => 42]));
    }

    public function testMapIdsReturnsObjectIDs(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $results = $engine->mapIds([
            'nbHits' => 3,
            'hits' => [
                ['objectID' => 'a', 'id' => 1],
                ['objectID' => 'b', 'id' => 2],
                ['objectID' => 'c', 'id' => 3],
            ],
        ]);

        $this->assertEquals(['a', 'b', 'c'], $results->all());
    }

    public function testConfigureSoftDeleteFilter(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $engine = new AlgoliaEngine($client);

        $result = $engine->configureSoftDeleteFilter([
            'attributesForFaceting' => ['existing'],
        ]);

        $this->assertEquals(
            ['attributesForFaceting' => ['existing', 'filterOnly(__soft_deleted)']],
            $result,
        );
    }

    public function testIdentifyDisabledSendsEmptyRequestOptions(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', Argument::any(), []);

        $engine = new AlgoliaEngine($client, identify: false);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        $engine->search($builder);
    }

    public function testIdentifyEnabledSendsHeadersFromRequest(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', Argument::any(), ['headers' => ['X-Forwarded-For' => '203.0.113.10']]);

        $engine = new AlgoliaEngine($client, identify: true);

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        RequestContext::set($request);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        $engine->search($builder);
    }

    public function testIdentifyEnabledWithAuthenticatedUserAddsUserToken(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', Argument::any(), Argument::satisfies(function ($requestOptions) {
                return isset($requestOptions['headers']['X-Algolia-UserToken'])
                    && $requestOptions['headers']['X-Algolia-UserToken'] === '42';
            }));

        $engine = new AlgoliaEngine($client, identify: true);

        $user = new AlgoliaTestUser(42);

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $request->setUserResolver(fn () => $user);
        RequestContext::set($request);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        $engine->search($builder);
    }

    public function testIdentifyIgnoresPrivateIPs(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('searchSingleIndex')
            ->with('users', Argument::any(), []);

        $engine = new AlgoliaEngine($client, identify: true);

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        RequestContext::set($request);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        $engine->search($builder);
    }

    public function testIdentifyHeadersReflectTheCurrentRequestNotTheCachedOne(): void
    {
        // Reuse one engine across requests to catch an IP address captured during construction.
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $capturedHeaders = [];
        $client->expects('searchSingleIndex')
            ->times(2)
            ->with('users', Argument::any(), Argument::any())
            ->resolves(static function (string $indexName, mixed $searchParams, array $requestOptions) use (&$capturedHeaders): void {
                $capturedHeaders[] = $requestOptions['headers']['X-Forwarded-For'] ?? null;
            });

        $engine = new AlgoliaEngine($client, identify: true);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        try {
            RequestContext::set(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']));
            $engine->search($builder);
        } finally {
            RequestContext::forget();
        }

        try {
            RequestContext::set(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.20']));
            $engine->search($builder);
        } finally {
            RequestContext::forget();
        }

        $this->assertSame(['203.0.113.10', '198.51.100.20'], $capturedHeaders);
    }

    public function testIdentifyHeadersDoNotLeakAcrossCoroutines(): void
    {
        // Companion regression test: RequestContext is coroutine-local, so
        // two concurrent coroutines each seeding their own request must each
        // see their own headers in the resulting search call — never the
        // other coroutine's.
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $capturedHeaders = [];
        $client->expects('searchSingleIndex')
            ->times(2)
            ->with('users', Argument::any(), Argument::any())
            ->resolves(static function (string $indexName, mixed $searchParams, array $requestOptions) use (&$capturedHeaders): void {
                $capturedHeaders[] = $requestOptions['headers']['X-Forwarded-For'] ?? null;
            });

        $engine = new AlgoliaEngine($client, identify: true);

        $model = Double::for(AlgoliaTestSearchableModel::class)->strict();
        $model->allows('searchableAs')->returns('users');

        $builder = new Builder($model, 'query');

        $waiter = new WaitGroup;
        $waiter->add(2);

        go(function () use ($engine, $builder, $waiter) {
            try {
                RequestContext::set(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']));
                usleep(5000);
                $engine->search($builder);
            } finally {
                $waiter->done();
            }
        });

        go(function () use ($engine, $builder, $waiter) {
            try {
                RequestContext::set(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.20']));
                usleep(5000);
                $engine->search($builder);
            } finally {
                $waiter->done();
            }
        });

        $waiter->wait();

        sort($capturedHeaders);
        $this->assertSame(['198.51.100.20', '203.0.113.10'], $capturedHeaders);
    }

    public function testUpdateSoftDeletedWithEmptySearchableArrayDoesNotSave(): void
    {
        // With soft deletes enabled, metadata is added before the empty check.
        // An empty searchable array must still skip saveObjects().
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('saveObjects')->never();

        $engine = new AlgoliaEngine($client, softDelete: true);

        $model = Double::for(AlgoliaTestSoftDeleteModel::class)->strict();
        $model->allows('indexableAs')->returns('chirps');
        $model->allows('toSearchableArray')->returns([]);
        $model->expects('pushSoftDeleteMetadata');

        $engine->update(new EloquentCollection([$model]));
    }

    public function testCallForwardsUnknownMethodsToClient(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('getSettings')
            ->with('users')
            ->returns(['searchableAttributes' => ['name']]);

        $engine = new AlgoliaEngine($client);

        $this->assertSame(['searchableAttributes' => ['name']], $engine->getSettings('users'));
    }

    public function testDeleteAllIndexesWithPrefixScopesToPrefixedIndexes(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('listIndices')
            ->returns([
                'items' => [
                    ['name' => 'test_users'],
                    ['name' => 'test_posts'],
                    ['name' => 'other_data'],
                ],
            ]);

        $client->expects('deleteIndex')->with('test_users');
        $client->expects('deleteIndex')->with('test_posts');
        $client->expects('deleteIndex')->never()->with('other_data');

        $engine = new AlgoliaEngine($client);
        $engine->deleteAllIndexes('test_');
    }

    public function testDeleteAllIndexesWaitsOnceForThePrimaryBeforeDeletingItsReplicas(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('listIndices')->returns(['items' => [
            ['name' => 'app_recent', 'primary' => 'app_posts'],
            ['name' => 'app_users'],
            ['name' => 'app_posts'],
            ['name' => 'app_popular', 'primary' => 'app_posts', 'virtual' => true],
            ['name' => 'other_users', 'primary' => 'app_users'],
        ]]);
        $client->expects('deleteIndex')->with('app_users')->returns(['taskID' => 1]);
        $client->expects('deleteIndex')->with('app_posts')->ordered()->returns(['taskID' => 2]);
        $client->expects('waitForTask')->with('app_posts', 2)->ordered()->returns(['status' => 'published']);
        $client->expects('deleteIndex')->with('app_recent')->ordered()->returns(['taskID' => 3]);
        $client->expects('deleteIndex')->with('app_popular')->ordered()->returns(['taskID' => 4]);

        $responses = (new AlgoliaEngine($client))->deleteAllIndexes('app_');

        $this->assertSame([1, 2, 3, 4], array_column($responses, 'taskID'));
    }

    public function testDeleteAllIndexesRejectsAnUnselectedPrimaryBeforeAnyDeletion(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('listIndices')->returns(['items' => [
            ['name' => 'app_users'],
            ['name' => 'app_recent', 'primary' => 'other_posts'],
            ['name' => 'other_posts'],
        ]]);
        $client->expects('deleteIndex')->never();

        $this->expectException(ScoutException::class);
        $this->expectExceptionMessageIsOrContains('other_posts');

        (new AlgoliaEngine($client))->deleteAllIndexes('app_');
    }

    public function testDeleteAllIndexesStopsWhenPrimaryDeletionIsUnconfirmed(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();
        $client->expects('listIndices')->returns(['items' => [
            ['name' => 'posts'],
            ['name' => 'recent', 'primary' => 'posts'],
        ]]);
        $client->expects('deleteIndex')->with('posts')->returns(['taskID' => 1]);
        $client->expects('waitForTask')->with('posts', 1)->returns(null);

        $this->expectException(ScoutException::class);
        $this->expectExceptionMessageIsOrContains('posts');

        (new AlgoliaEngine($client))->deleteAllIndexes();
    }

    public function testDeleteAllIndexesWithNullPrefixDeletesEverything(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('listIndices')
            ->returns([
                'items' => [
                    ['name' => 'test_users'],
                    ['name' => 'test_posts'],
                    ['name' => 'other_data'],
                ],
            ]);

        $client->expects('deleteIndex')->with('test_users');
        $client->expects('deleteIndex')->with('test_posts');
        $client->expects('deleteIndex')->with('other_data');

        $engine = new AlgoliaEngine($client);
        $engine->deleteAllIndexes(null);
    }

    public function testDeleteAllIndexesWithEmptyStringPrefixDeletesEverything(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('listIndices')
            ->returns([
                'items' => [
                    ['name' => 'test_users'],
                    ['name' => 'test_posts'],
                    ['name' => 'other_data'],
                ],
            ]);

        $client->expects('deleteIndex')->with('test_users');
        $client->expects('deleteIndex')->with('test_posts');
        $client->expects('deleteIndex')->with('other_data');

        $engine = new AlgoliaEngine($client);
        $engine->deleteAllIndexes('');
    }

    public function testDeleteAllIndexesReturnsResponses(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('listIndices')
            ->returns([
                'items' => [
                    ['name' => 'test_users'],
                    ['name' => 'test_posts'],
                ],
            ]);

        $client->allows('deleteIndex')->with('test_users')->returns(['taskID' => 1]);
        $client->allows('deleteIndex')->with('test_posts')->returns(['taskID' => 2]);

        $engine = new AlgoliaEngine($client);
        $responses = $engine->deleteAllIndexes('test_');

        $this->assertEquals([['taskID' => 1], ['taskID' => 2]], $responses);
    }

    public function testDeleteAllIndexesWithNoIndexesReturnsEmptyArray(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('listIndices')
            ->returns(['items' => []]);

        $client->expects('deleteIndex')->never();

        $engine = new AlgoliaEngine($client);
        $result = $engine->deleteAllIndexes('test_');

        $this->assertEquals([], $result);
    }

    public function testDeleteAllIndexesSkipsEntriesWithoutStringNames(): void
    {
        $client = Double::for(AlgoliaSearchClient::class)->strict();

        $client->expects('listIndices')
            ->returns([
                'items' => [
                    ['name' => 'test_users'],
                    ['name' => 42],          // non-string, should skip
                    ['no_name_field' => 'x'], // missing name, should skip
                    ['name' => 'test_posts'],
                ],
            ]);

        $client->expects('deleteIndex')->with('test_users');
        $client->expects('deleteIndex')->with('test_posts');
        $client->expects('deleteIndex')->never()->with(42);

        $engine = new AlgoliaEngine($client);
        $responses = $engine->deleteAllIndexes('test_');

        $this->assertCount(2, $responses);
    }
}

class AlgoliaEngineOperationObserver implements EngineOperationObserver
{
    /**
     * The observed operations.
     *
     * @var array<EngineOperation>
     */
    public array $operations = [];

    public function starting(EngineOperation $operation): mixed
    {
        $this->operations[] = $operation;

        return null;
    }

    public function finished(
        EngineOperation $operation,
        mixed $token,
        ?Throwable $exception
    ): void {
    }
}

/**
 * Test model for AlgoliaEngine tests.
 */
class AlgoliaTestSearchableModel extends Model
{
    use Searchable;

    protected array $guarded = [];

    public bool $timestamps = false;
}

/**
 * Test model with soft deletes for AlgoliaEngine tests.
 */
class AlgoliaTestSoftDeleteModel extends Model
{
    use Searchable;
    use SoftDeletes;

    protected array $guarded = [];

    public bool $timestamps = false;
}

/**
 * Test model with a custom scout key for AlgoliaEngine tests.
 *
 * Exercises the RemoveableScoutCollection delete path, which uses
 * pluck($scoutKeyName) — reading attribute values directly rather than
 * calling getScoutKey(). Needs a real Eloquent model so setRawAttributes
 * populates the attributes array for data_get to find.
 *
 * Deliberately does NOT use the Searchable trait: bootSearchable()
 * instantiates ModelObserver, which in its constructor reads from the
 * Config facade. Without a facade root (bare unit test), that throws.
 * The engine's delete() path only calls getScoutKeyName() and
 * indexableAs() at runtime; no SearchableInterface runtime check.
 */
class AlgoliaTestChirpModel extends Model
{
    protected ?string $table = 'chirps';

    protected array $guarded = [];

    public bool $timestamps = false;

    public function getScoutKey(): mixed
    {
        return $this->getAttribute('scout_id');
    }

    public function getScoutKeyName(): string
    {
        return 'scout_id';
    }

    public function indexableAs(): string
    {
        return $this->getTable();
    }
}

class AlgoliaTestUser
{
    public function __construct(private mixed $key)
    {
    }

    public function getKey(): mixed
    {
        return $this->key;
    }
}

enum AlgoliaStringStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

enum AlgoliaIntegerPriority: int
{
    case Low = 2;
    case High = 1;
}

class CustomFormattingAlgoliaEngine extends AlgoliaEngine
{
    protected function formatFilterValue(mixed $value): string
    {
        return 'custom';
    }
}
