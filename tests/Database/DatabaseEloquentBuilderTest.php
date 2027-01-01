<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentBuilderTest;

use BackedEnum;
use BadMethodCallException;
use Closure;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\ClassMorphViolationException;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\RelationNotFoundException;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Iteration;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder as BaseBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\Database\Fixtures\Enums\Bar;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Stringable;
use TypeError;
use WeakReference;

use function array_column;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_values;
use function count;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function hex2bin;
use function preg_replace;
use function str_replace;
use function strtolower;
use function vsprintf;

class DatabaseEloquentBuilderTest extends TestCase
{
    use InteractsWithInMemoryConnection;
    use VerifiesDoubles;

    public function testFindMethod(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $builder->setModel($model);
        $model->expects('getKeyType')->returns('int');
        $builder->getQuery()->expects('where')->with('foo_table.foo', '=', 'bar', 'and');
        $expectedModel = Double::for(Model::class)->strict();
        $builder->expects('first')->with(['column'])->returns($expectedModel);

        $result = $builder->find('bar', ['column']);
        $this->assertSame($expectedModel, $result);
    }

    #[TestWith(['find'])]
    #[TestWith(['findOrFail'])]
    #[TestWith(['findOrNew'])]
    #[TestWith(['findOr'])]
    public function testFindMethodsUseModelPrimaryKey(string $method): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->setModel($model);

        $target = (new Stub)->forceFill(['id' => 1, 'other_id' => 2]);
        $builder->getQuery()->expects('where')->with('foo_table.foo', '=', 1, 'and');
        $builder->expects('first')->with(['column'])->returns($target);

        $this->assertSame($target, $builder->{$method}($target, ['column']));
    }

    public function testFindOrFailThrowsForMissingModelArgument(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->setModel($model);
        $builder->getQuery()->expects('where')->with('foo_table.foo', '=', 1, 'and');
        $builder->expects('first')->with(['column'])->returns(null);

        $this->expectExceptionObject((new ModelNotFoundException)->setModel($model::class, 1));

        $builder->findOrFail((new Stub)->forceFill(['id' => 1, 'other_id' => 2]), ['column']);
    }

    public function testFindSoleMethod(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $builder->setModel($model);
        $model->expects('getKeyType')->returns('int');
        $builder->getQuery()->expects('where')->with('foo_table.foo', '=', 'bar', 'and');
        $expectedModel = Double::for(Model::class)->strict();
        $builder->expects('sole')->with(['column'])->returns($expectedModel);

        $result = $builder->findSole('bar', ['column']);
        $this->assertSame($expectedModel, $result);
    }

    public function testFindManyMethod(): void
    {
        // ids are not empty
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->setModel($model);
        $builder->getQuery()->expects('whereIntegerInRaw')->with('foo_table.foo', ['one', 'two'], 'and', false);
        $expectedCollection = new Collection(['baz']);
        $builder->expects('get')->with(['column'])->returns($expectedCollection);

        $result = $builder->findMany(['one', 'two'], ['column']);
        $this->assertEquals($expectedCollection, $result);

        // ids are empty array
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $emptyCollection = new Collection;
        $model->expects('newCollection')->with(Argument::none())->returns($emptyCollection);
        $model->allows('getKeyType')->returns('int');
        $builder->setModel($model);
        $builder->getQuery()->expects('whereIntegerInRaw')->never();
        $builder->expects('get')->never();

        $result = $builder->findMany([], ['column']);
        $this->assertSame($emptyCollection, $result);

        // ids are empty collection
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $emptyCollection2 = new Collection;
        $model->expects('newCollection')->with(Argument::none())->returns($emptyCollection2);
        $builder->setModel($model);
        $builder->getQuery()->expects('whereIn')->never();
        $builder->expects('get')->never();

        $result = $builder->findMany(collect(), ['column']);
        $this->assertSame($emptyCollection2, $result);
    }

    public function testFindOrFailMethodThrowsModelNotFoundException(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->setModel($model);
        $builder->getQuery()->expects('where')->with('foo_table.foo', '=', 'bar', 'and');
        $builder->expects('first')->with(['column'])->returns(null);
        $builder->findOrFail('bar', ['column']);
    }

    public function testFindOrFailMethodThrowsModelNotFoundExceptionWithBackedEnum(): void
    {
        $exception = new ModelNotFoundException;
        $exception->setModel('Foo', BuilderTestBackedEnum::Bar);

        $this->assertSame('No query results for model [Foo] bar', $exception->getMessage());
        $this->assertSame(['bar'], $exception->getIds());
    }

    public function testFindOrFailMethodThrowsModelNotFoundExceptionWithUnitEnum(): void
    {
        $exception = new ModelNotFoundException;
        $exception->setModel('Foo', BuilderTestUnitEnum::Baz);

        $this->assertSame('No query results for model [Foo] Baz', $exception->getMessage());
        $this->assertSame(['Baz'], $exception->getIds());
    }

    public function testFindOrFailMethodWithManyThrowsModelNotFoundException(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $model = $this->getMockModel();
        $model->expects('offsetExists')->with('foo')->returns(true);
        $model->expects('getKeyForDatabase')->returns(1);
        $model->expects('getKeyType')->times(minimum: 1)->returns('int');

        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->setModel($model);
        $builder->getQuery()->expects('whereIntegerInRaw')->with('foo_table.foo', [1, 2], 'and', false);
        $builder->expects('get')->with(['column'])->returns(new Collection([$model]));
        $builder->findOrFail([1, 2], ['column']);
    }

    public function testFindOrFailMethodWithManyUsingCollectionThrowsModelNotFoundException(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $model = $this->getMockModel();
        $model->expects('offsetExists')->with('foo')->returns(true);
        $model->expects('getKeyForDatabase')->returns(1);
        $model->expects('getKeyType')->times(minimum: 1)->returns('int');

        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->setModel($model);
        $builder->getQuery()->expects('whereIntegerInRaw')->with('foo_table.foo', [1, 2], 'and', false);
        $builder->expects('get')->with(['column'])->returns(new Collection([$model]));
        $builder->findOrFail(new Collection([1, 2]), ['column']);
    }

    #[DataProvider('enumIdsProvider')]
    public function testFindOrFailWithEnumIds(BackedEnum $id, int|string $value, bool $useCollection): void
    {
        $connection = $this->useInMemoryConnection();
        $model = new Stub;
        $model->setAttribute($model->getKeyName(), $value);

        $builder = Double::for(new Builder($connection->query()))->passthru();
        $builder->setModel($model);
        $models = new Collection([$model]);
        $ids = [$id, $id, $value];
        $ids = $useCollection ? new BaseCollection($ids) : $ids;
        $builder->expects('find')->with(Argument::same($ids), ['column'])->returns($models);

        $this->assertSame($models, $builder->findOrFail($ids, ['column']));
    }

    #[DataProvider('enumIdsProvider')]
    public function testFindOrFailWithMissingEnumIds(BackedEnum $id, int|string $value, bool $useCollection): void
    {
        $connection = $this->useInMemoryConnection();
        $model = new Stub;
        $model->setKeyType('string');
        $model->setAttribute($model->getKeyName(), 'existing');

        $builder = Double::for(new Builder($connection->query()))->passthru();
        $builder->setModel($model);
        $ids = ['existing', $id];
        $ids = $useCollection ? new BaseCollection($ids) : $ids;
        $builder->expects('find')->with(Argument::same($ids), ['*'])->returns(new Collection([$model]));

        try {
            $builder->findOrFail($ids);
            $this->fail('Expected ModelNotFoundException was not thrown.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Stub::class, $exception->getModel());
            $this->assertSame([$value], array_values($exception->getIds()));
        }
    }

    /**
     * Provide enum IDs and collection variants.
     */
    public static function enumIdsProvider(): iterable
    {
        foreach ([false, true] as $useCollection) {
            yield [Bar::Foo, 5, $useCollection];
            yield [BuilderTestBackedEnum::Bar, 'bar', $useCollection];
        }
    }

    public function testFirstOrFailMethodThrowsModelNotFoundException(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->setModel($this->getMockModel());
        $builder->expects('first')->with(['column'])->returns(null);
        $builder->firstOrFail(['column']);
    }

    public function testFindWithMany(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->getQuery()->expects('whereIntegerInRaw')->with('foo_table.foo', [1, 2], 'and', false);
        $builder->setModel($model);
        $expectedCollection = new Collection(['baz']);
        $builder->expects('get')->with(['column'])->returns($expectedCollection);

        $result = $builder->find([1, 2], ['column']);
        $this->assertSame($expectedCollection, $result);
    }

    public function testFindWithManyUsingCollection(): void
    {
        $ids = collect([1, 2]);
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->getQuery()->expects('whereIntegerInRaw')->with('foo_table.foo', [1, 2], 'and', false);
        $builder->setModel($model);
        $expectedCollection = new Collection(['baz']);
        $builder->expects('get')->with(['column'])->returns($expectedCollection);

        $result = $builder->find($ids, ['column']);
        $this->assertSame($expectedCollection, $result);
    }

    public function testFirstMethod(): void
    {
        $connection = $this->newConnection();
        $builder = $this->newBuilder($connection);

        $result = $builder->first();

        $this->assertSame('taylor', $result->name);
        $this->assertSame('select * from "table" limit 1', $connection->getQueryLog()[0]['query']);
    }

    public function testQualifyColumn(): void
    {
        $builder = new Builder(Double::for(BaseBuilder::class)->strict());
        $builder->expects('from')->with('foo_table');
        $builder->getQuery()->allows('getFromAlias')->returns(null);

        $builder->setModel(new StubStringPrimaryKey);

        $this->assertSame('foo_table.column', $builder->qualifyColumn('column'));
    }

    public function testQualifyColumns(): void
    {
        $builder = new Builder(Double::for(BaseBuilder::class)->strict());
        $builder->expects('from')->with('foo_table');
        $builder->getQuery()->allows('getFromAlias')->returns(null);

        $builder->setModel(new StubStringPrimaryKey);

        $this->assertEquals(['foo_table.column', 'foo_table.name'], $builder->qualifyColumns(['column', 'name']));
    }

    public function testQualifyColumnWithTableAlias(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $builder->setModel(new StubStringPrimaryKey);
        $builder->from('foo_table as alias');

        $this->assertSame('alias.column', $builder->qualifyColumn('column'));
        $this->assertSame('alias.1', $builder->qualifyColumn(new Expression(1)));
        $this->assertSame('alias.column', $builder->qualifyColumn('foo_table.column'));
        $this->assertSame('other_table.column', $builder->qualifyColumn('other_table.column'));
        $this->assertEquals(['alias.column', 'alias.name'], $builder->qualifyColumns(['column', 'name']));

        $builder->fromSub('select * from foo_table', 'sub');
        $this->assertSame('sub.column', $builder->qualifyColumn('foo_table.column'));

        $builder->from(new Expression('foo_table'), 'expression_alias');
        $this->assertSame('expression_alias.column', $builder->qualifyColumn('column'));

        $builder->from('foo_archive');
        $this->assertSame('foo_archive.column', $builder->qualifyColumn('foo_table.column'));

        $builder->fromRaw('foo_table as opaque');
        $this->assertSame('foo_table.column', $builder->qualifyColumn('column'));
    }

    public function testKeyLookupsRespectModelQualificationAndExplicitAliases(): void
    {
        $model = new class extends Stub {
            /**
             * Leave column names unqualified.
             */
            public function qualifyColumn(string $column): string
            {
                return $column;
            }
        };

        $this->assertSame('select * from "table" where "id" = ?', $model->newQuery()->whereKey(1)->toSql());
        $this->assertSame('t.id', $model->newQuery()->from('table as t')->qualifyColumn('id'));

        $keyOnly = new class extends Stub {
            /**
             * Use the key exposed by an unaliased subquery.
             */
            public function getQualifiedKeyName(): string
            {
                return 'id';
            }
        };

        $query = $keyOnly->newQuery()->fromRaw('(select id from items)')->whereKey(2);
        $this->assertSame('select * from (select id from items) where "id" = ?', $query->toSql());
    }

    public function testMergingConstraintsUsesBothSourceAliases(): void
    {
        $from = StubStringPrimaryKey::query()->fromSub('select * from foo_table', 'source')->where('source.id', 1);
        $query = StubStringPrimaryKey::query()->from('foo_table', 'target')->mergeConstraintsFrom($from);

        $this->assertSame('select * from "foo_table" as "target" where "target"."id" = ?', $query->toSql());
    }

    public function testGetMethodLoadsModelsAndHydratesEagerRelations(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->expects('getModels')->with(['foo'])->returns(['bar']);
        $builder->expects('eagerLoadRelations')->with(['bar'])->returns(['bar', 'baz']);
        $builder->setModel($this->getMockModel());
        $builder->getModel()->expects('newCollection')->with(['bar', 'baz'])->returns(new Collection(['bar', 'baz']));

        $results = $builder->get(['foo']);
        $this->assertEquals(['bar', 'baz'], $results->all());
    }

    public function testGetMethodDoesntHydrateEagerRelationsWhenNoResultsAreReturned(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->expects('getModels')->with(['foo'])->returns([]);
        $builder->expects('eagerLoadRelations')->never();
        $builder->setModel($this->getMockModel());
        $builder->getModel()->expects('newCollection')->with([])->returns(new Collection([]));

        $results = $builder->get(['foo']);
        $this->assertSame([], $results->all());
    }

    public function testValueMethodWithModelFound(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $mockModel = new class extends Model {};
        $mockModel->name = 'foo';
        $builder->expects('first')->with(['name'])->returns($mockModel);

        $this->assertSame('foo', $builder->value('name'));
    }

    public function testValueMethodWithModelNotFound(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->expects('first')->with(['name'])->returns(null);

        $this->assertNull($builder->value('name'));
    }

    public function testValueOrFailMethodWithModelFound(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $mockModel = new Stub;
        $mockModel->forceFill(['name' => 'foo']);
        $builder->expects('first')->with(['name'])->returns($mockModel);

        $this->assertSame('foo', $builder->valueOrFail('name'));
    }

    public function testValueOrFailMethodWithModelNotFoundThrowsModelNotFoundException(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $model = $this->getMockModel();
        $model->expects('getKeyType')->returns('int');
        $builder->setModel($model);
        $builder->getQuery()->expects('where')->with('foo_table.foo', '=', 'bar', 'and');
        $builder->expects('first')->with(['column'])->returns(null);
        $builder->whereKey('bar')->valueOrFail('column');
    }

    public function testChunkWithLastChunkComplete(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3, 4]);

        $chunks = [];
        $builder->orderBy('id')->chunk(2, function (Collection $results) use (&$chunks): void {
            $chunks[] = $results->pluck('id')->all();
        });

        $this->assertSame([[1, 2], [3, 4]], $chunks);
        $this->assertSame([
            'select * from "table" order by "id" asc limit 2 offset 0',
            'select * from "table" order by "id" asc limit 2 offset 2',
            'select * from "table" order by "id" asc limit 2 offset 4',
        ], array_column($connection->getQueryLog(), 'query'));
    }

    public function testChunkWithLastChunkPartial(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3]);

        $chunks = [];
        $builder->orderBy('id')->chunk(2, function (Collection $results) use (&$chunks): void {
            $chunks[] = $results->pluck('id')->all();
        });

        $this->assertSame([[1, 2], [3]], $chunks);
        $this->assertSame([
            'select * from "table" order by "id" asc limit 2 offset 0',
            'select * from "table" order by "id" asc limit 2 offset 2',
        ], array_column($connection->getQueryLog(), 'query'));
    }

    public function testChunkCanBeStoppedExplicitly(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3]);

        $chunks = [];
        $completed = $builder->orderBy('id')->chunk(2, function (Collection $results) use (&$chunks): Iteration {
            $chunks[] = $results->pluck('id')->all();

            return Iteration::Stop;
        });

        $this->assertFalse($completed);
        $this->assertSame([[1, 2]], $chunks);
        $this->assertSame([
            'select * from "table" order by "id" asc limit 2 offset 0',
        ], array_column($connection->getQueryLog(), 'query'));
    }

    public function testChunkWithCountZero(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3]);
        $builder->orderBy('id');

        foreach ([0, -1] as $count) {
            try {
                $builder->chunk($count, function (): never {
                    $this->fail('Should not be called.');
                });
                $this->fail('The nonpositive chunk size was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('The chunk size should be at least 1', $exception->getMessage());
            }
        }

        $this->assertSame([], $connection->getQueryLog());
    }

    public function testChunkPaginatesUsingIdWithLastChunkComplete(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 10, 11], 'someIdField');

        $chunks = [];
        $builder->chunkById(2, function (Collection $results) use (&$chunks): void {
            $chunks[] = $results->pluck('someIdField')->all();
        }, 'someIdField');

        $this->assertSame([[1, 2], [10, 11]], $chunks);
        $this->assertSame([[], [2], [11]], $this->pagedBindings($connection));
        $this->assertSame(['select * from "table" where "someIdField" is not null order by "someIdField" asc limit 2', 'select * from "table" where "someIdField" > ? order by "someIdField" asc limit 2', 'select * from "table" where "someIdField" > ? order by "someIdField" asc limit 2'], array_column($connection->getQueryLog(), 'query'));
    }

    public function testChunkPaginatesUsingIdWithLastChunkPartial(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 10], 'someIdField');

        $chunks = [];
        $builder->chunkById(2, function (Collection $results) use (&$chunks): void {
            $chunks[] = $results->pluck('someIdField')->all();
        }, 'someIdField');

        $this->assertSame([[1, 2], [10]], $chunks);
        $this->assertSame([[], [2]], $this->pagedBindings($connection));
        $this->assertSame(['select * from "table" where "someIdField" is not null order by "someIdField" asc limit 2', 'select * from "table" where "someIdField" > ? order by "someIdField" asc limit 2'], array_column($connection->getQueryLog(), 'query'));
    }

    public function testChunkPaginatesUsingIdWithCountZero(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 10], 'someIdField');

        foreach ([0, -1] as $count) {
            try {
                $builder->chunkById($count, function (): never {
                    $this->fail('Should never be called.');
                }, 'someIdField');
                $this->fail('The nonpositive chunk size was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('The chunk size should be at least 1', $exception->getMessage());
            }
        }

        $this->assertSame([], $connection->getQueryLog());
    }

    public function testChunkDoesNotMutateTheOriginalBuilder(): void
    {
        $model = new Stub;

        $connection = $this->mockConnectionForModel($model, '');
        $connection->allows('getName')->returns('default');
        $connection->allows('getWritableName')->returns('default');
        $connection->allows('select')->returns(
            [(object) ['id' => 1], (object) ['id' => 2]],
            [(object) ['id' => 3]],
            [(object) ['id' => 1], (object) ['id' => 2]],
            [(object) ['id' => 3]],
        );

        $builder = $model->newQuery();

        $builder->chunk(2, fn (Collection $results) => null);

        $this->assertNull($builder->getQuery()->offset);
        $this->assertNull($builder->getQuery()->limit);
        $this->assertEmpty($builder->getQuery()->orders);

        $results = [];
        $builder->chunk(2, function (Collection $chunk) use (&$results): void {
            $results = array_merge($results, $chunk->pluck('id')->all());
        });

        $this->assertSame([1, 2, 3], $results);
    }

    public function testLazyWithLastChunkComplete(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3, 4]);

        $this->assertSame([1, 2, 3, 4], $builder->orderBy('id')->lazy(2)->map(fn (Stub $model): int => $model->id)->all());
        $this->assertSame([
            'select * from "table" order by "id" asc limit 2 offset 0',
            'select * from "table" order by "id" asc limit 2 offset 2',
            'select * from "table" order by "id" asc limit 2 offset 4',
        ], array_column($connection->getQueryLog(), 'query'));
    }

    public function testLazyWithLastChunkPartial(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3]);

        $this->assertSame([1, 2, 3], $builder->orderBy('id')->lazy(2)->map(fn (Stub $model): int => $model->id)->all());
        $this->assertSame([
            'select * from "table" order by "id" asc limit 2 offset 0',
            'select * from "table" order by "id" asc limit 2 offset 2',
        ], array_column($connection->getQueryLog(), 'query'));
    }

    public function testLazyIsLazy(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 3, 4]);

        $this->assertSame([1, 2], $builder->orderBy('id')->lazy(2)->take(2)->map(fn (Stub $model): int => $model->id)->all());
        $this->assertSame([
            'select * from "table" order by "id" asc limit 2 offset 0',
        ], array_column($connection->getQueryLog(), 'query'));
    }

    public function testLazyDoesNotMutateTheOriginalBuilder(): void
    {
        $model = new Stub;

        $connection = $this->mockConnectionForModel($model, '');
        $connection->allows('getName')->returns('default');
        $connection->allows('getWritableName')->returns('default');
        $connection->allows('select')->returns(
            [(object) ['id' => 1], (object) ['id' => 2]],
            [(object) ['id' => 3]],
            [(object) ['id' => 1], (object) ['id' => 2]],
            [(object) ['id' => 3]],
        );

        $builder = $model->newQuery();

        $builder->lazy(2)->all();

        $this->assertNull($builder->getQuery()->offset);
        $this->assertNull($builder->getQuery()->limit);
        $this->assertEmpty($builder->getQuery()->orders);

        $this->assertSame([1, 2, 3], $builder->lazy(2)->pluck('id')->all());
    }

    public function testLazyByIdWithLastChunkComplete(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 10, 11], 'someIdField');

        $ids = [];
        foreach ($builder->lazyById(2, 'someIdField') as $model) {
            $ids[] = $model->someIdField;
            $model->someIdField = 20;
            $model->syncOriginal();
        }

        $this->assertSame([1, 2, 10, 11], $ids);
        $this->assertSame([[], [2], [11]], $this->pagedBindings($connection));
    }

    public function testLazyByIdWithLastChunkPartial(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 10], 'someIdField');

        $this->assertSame([1, 2, 10], $builder->lazyById(2, 'someIdField')->map(fn (Stub $model): int => $model->someIdField)->all());
        $this->assertSame([[], [2]], $this->pagedBindings($connection));
    }

    public function testLazyByIdIsLazy(): void
    {
        [$connection, $builder] = $this->newPagedBuilder([1, 2, 10, 11], 'someIdField');

        $this->assertSame([1, 2], $builder->lazyById(2, 'someIdField')->take(2)->map(fn (Stub $model): int => $model->someIdField)->all());
        $this->assertSame([[]], $this->pagedBindings($connection));
    }

    public function testChunkByIdUsesTheRawKeyOfCastModels(): void
    {
        [$connection, $builder, $ids] = $this->newBinaryUuidPagedBuilder();

        $chunks = [];
        $builder->chunkById(2, function (Collection $results) use (&$chunks): ?Iteration {
            $chunks[] = $results->pluck('id')->all();

            return count($chunks) >= 3 ? Iteration::Stop : null;
        });

        $this->assertSame([[$ids[0], $ids[1]], [$ids[2]]], $chunks);
        $this->assertEquals([[], [new BinaryParameter(hex2bin(str_replace('-', '', $ids[1])))]], $this->pagedBindings($connection));
    }

    public function testLazyByIdUsesTheRawKeyOfCastModels(): void
    {
        [$connection, $builder, $ids] = $this->newBinaryUuidPagedBuilder();

        $this->assertSame($ids, $builder->lazyById(2)->take(4)->map(fn (BinaryUuidStub $model): string => $model->id)->all());
        $this->assertEquals([[], [new BinaryParameter(hex2bin(str_replace('-', '', $ids[1])))]], $this->pagedBindings($connection));
    }

    #[TestWith(['chunkById', false])]
    #[TestWith(['lazyById', false])]
    #[TestWith(['chunkById', true])]
    #[TestWith(['lazyById', true])]
    public function testPagingUsesCursorAliasesAddedAfterHydration(string $method, bool $accessor): void
    {
        [, $builder] = $this->newPagedBuilder([1, 2, 3]);

        if ($accessor) {
            $builder->setModel(new CursorAliasStub);
        } else {
            $builder->afterQuery(static function (Collection $models): void {
                foreach ($models as $model) {
                    $model->setAttribute('cursor', $model->getRawOriginal('id'));
                }
            });
        }

        $actual = [];

        if ($method === 'lazyById') {
            $actual = $builder->lazyById(2, 'id', 'cursor')->take(4)->pluck('id')->all();
        } else {
            $builder->chunkById(2, function (Collection $models) use (&$actual): ?Iteration {
                array_push($actual, ...$models->pluck('id')->all());

                return count($actual) >= 4 ? Iteration::Stop : null;
            }, 'id', 'cursor');
        }

        $this->assertSame([1, 2, 3], $actual);
    }

    #[TestWith(['chunkById', 'id'])]
    #[TestWith(['lazyById', 'id'])]
    #[TestWith(['chunkById', 'table.id'])]
    #[TestWith(['lazyById', 'table.id'])]
    #[TestWith(['lazyById', 'main.table.id'])]
    #[TestWith(['chunkById', 't.id'])]
    #[TestWith(['lazyById', 't.id'])]
    #[TestWith(['chunkById', 't.id', true])]
    public function testPagingPreservesBinaryBindingsForSelectedAliases(string $method, string $column, bool $castAlias = false): void
    {
        [$connection, $builder, $ids] = $this->newBinaryUuidPagedBuilder();
        $builder->select(['id', 'id as cursor']);

        if ($column === 't.id') {
            $builder->from('table as t');
        }

        if ($castAlias) {
            $builder->withCasts(['cursor' => AsBinary::uuid()]);
        }

        $actual = [];

        if ($method === 'lazyById') {
            $actual = $builder->lazyById(2, $column, 'cursor')->take(4)->pluck('id')->all();
        } else {
            $builder->chunkById(2, function (Collection $models) use (&$actual): ?Iteration {
                array_push($actual, ...$models->pluck('id')->all());

                return count($actual) >= 4 ? Iteration::Stop : null;
            }, $column, 'cursor');
        }

        $this->assertSame($ids, $actual);
        $this->assertEquals([[], [new BinaryParameter(hex2bin(str_replace('-', '', $ids[1])))]], $this->pagedBindings($connection));
    }

    public function testPluckReturnsTheMutatedAttributesOfAModel(): void
    {
        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with('name', null)->returns(new BaseCollection(['bar', 'baz']));
        $model = Double::for(new PluckStub)->passthru();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->expects('hasAnyGetMutator')->with('name')->returns(true);
        $model->expects('newFromBuilder')->with(['name' => 'bar'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'bar']));
        $model->expects('newFromBuilder')->with(['name' => 'baz'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'baz']));
        $builder->setModel($model);

        $this->assertEquals(['foo_bar', 'foo_baz'], $builder->pluck('name')->all());
    }

    public function testPluckReturnsTheCastedAttributesOfAModel(): void
    {
        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with('name', null)->returns(new BaseCollection(['bar', 'baz']));
        $model = Double::for(new PluckStub)->passthru();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->expects('hasAnyGetMutator')->with('name')->returns(false);
        $model->expects('hasCast')->with('name')->returns(true);
        $model->expects('newFromBuilder')->with(['name' => 'bar'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'bar']));
        $model->expects('newFromBuilder')->with(['name' => 'baz'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'baz']));
        $builder->setModel($model);

        $this->assertEquals(['foo_bar', 'foo_baz'], $builder->pluck('name')->all());
    }

    public function testPluckReturnsTheDateAttributesOfAModel(): void
    {
        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with('created_at', null)->returns(new BaseCollection(['2010-01-01 00:00:00', '2011-01-01 00:00:00']));
        $model = Double::for(new PluckDatesStub)->passthru();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->expects('hasAnyGetMutator')->with('created_at')->returns(false);
        $model->expects('hasCast')->with('created_at')->returns(false);
        $model->expects('getDates')->returns(['created_at']);
        $model->expects('newFromBuilder')->with(['created_at' => '2010-01-01 00:00:00'])->returns(Double::for(new PluckDatesStub)->passthru()->setRawAttributes(['created_at' => '2010-01-01 00:00:00']));
        $model->expects('newFromBuilder')->with(['created_at' => '2011-01-01 00:00:00'])->returns(Double::for(new PluckDatesStub)->passthru()->setRawAttributes(['created_at' => '2011-01-01 00:00:00']));
        $builder->setModel($model);

        $this->assertEquals(['date_2010-01-01 00:00:00', 'date_2011-01-01 00:00:00'], $builder->pluck('created_at')->all());
    }

    public function testQualifiedPluckReturnsTheMutatedAttributesOfAModel(): void
    {
        $model = Double::for(new PluckStub)->passthru();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->expects('qualifyColumn')->times(2)->with('name')->returns('foo_table.name');
        $model->expects('hasAnyGetMutator')->with('name')->returns(true);
        $model->expects('newFromBuilder')->with(['name' => 'bar'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'bar']));
        $model->expects('newFromBuilder')->with(['name' => 'baz'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'baz']));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with($model->qualifyColumn('name'), null)->returns(new BaseCollection(['bar', 'baz']));
        $builder->setModel($model);

        $this->assertEquals(['foo_bar', 'foo_baz'], $builder->pluck($model->qualifyColumn('name'))->all());
    }

    public function testQualifiedPluckReturnsTheCastedAttributesOfAModel(): void
    {
        $model = Double::for(new PluckStub)->passthru();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->expects('qualifyColumn')->times(2)->with('name')->returns('foo_table.name');
        $model->expects('hasAnyGetMutator')->with('name')->returns(false);
        $model->expects('hasCast')->with('name')->returns(true);
        $model->expects('newFromBuilder')->with(['name' => 'bar'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'bar']));
        $model->expects('newFromBuilder')->with(['name' => 'baz'])->returns(Double::for(new PluckStub)->passthru()->setRawAttributes(['name' => 'baz']));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with($model->qualifyColumn('name'), null)->returns(new BaseCollection(['bar', 'baz']));
        $builder->setModel($model);

        $this->assertEquals(['foo_bar', 'foo_baz'], $builder->pluck($model->qualifyColumn('name'))->all());
    }

    public function testQualifiedPluckReturnsTheDateAttributesOfAModel(): void
    {
        $model = Double::for(new PluckDatesStub)->passthru();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->expects('qualifyColumn')->times(2)->with('created_at')->returns('foo_table.created_at');
        $model->expects('hasAnyGetMutator')->with('created_at')->returns(false);
        $model->expects('hasCast')->with('created_at')->returns(false);
        $model->expects('getDates')->returns(['created_at']);
        $model->expects('newFromBuilder')->with(['created_at' => '2010-01-01 00:00:00'])->returns(Double::for(new PluckDatesStub)->passthru()->setRawAttributes(['created_at' => '2010-01-01 00:00:00']));
        $model->expects('newFromBuilder')->with(['created_at' => '2011-01-01 00:00:00'])->returns(Double::for(new PluckDatesStub)->passthru()->setRawAttributes(['created_at' => '2011-01-01 00:00:00']));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with($model->qualifyColumn('created_at'), null)->returns(new BaseCollection(['2010-01-01 00:00:00', '2011-01-01 00:00:00']));
        $builder->setModel($model);

        $this->assertEquals(['date_2010-01-01 00:00:00', 'date_2011-01-01 00:00:00'], $builder->pluck($model->qualifyColumn('created_at'))->all());
    }

    public function testPluckWithoutModelGetterJustReturnsTheAttributesFoundInDatabase(): void
    {
        $builder = $this->getBuilder();
        $builder->getQuery()->expects('pluck')->with('name', null)->returns(new BaseCollection(['bar', 'baz']));
        $builder->setModel($this->getMockModel());
        $builder->getModel()->expects('hasAnyGetMutator')->with('name')->returns(false);
        $builder->getModel()->expects('hasCast')->with('name')->returns(false);
        $builder->getModel()->expects('getDates')->returns(['created_at']);

        $this->assertEquals(['bar', 'baz'], $builder->pluck('name')->all());
    }

    public function testLocalMacrosAreCalledOnBuilder(): void
    {
        unset($_SERVER['__test.builder']);
        $builder = new Builder(new BaseBuilder(
            new PdoConnection(new PDO('sqlite::memory:')),
            Double::for(Grammar::class)->strict(),
            new Processor
        ));
        $builder->macro('fooBar', function ($builder) {
            $_SERVER['__test.builder'] = $builder;

            return $builder;
        });
        $result = $builder->fooBar();

        $this->assertTrue($builder->hasMacro('fooBar'));
        $this->assertEquals($builder, $result);
        $this->assertEquals($builder, $_SERVER['__test.builder']);
        unset($_SERVER['__test.builder']);

        $builder->macro(name: 'className', macro: 'get_class');
        $this->assertSame(Builder::class, $builder->getMacro('className')($builder));
    }

    public function testGlobalMacrosAreCalledOnBuilder(): void
    {
        Builder::macro('foo', function ($bar) {
            return $bar;
        });

        Builder::macro('bam', function () {
            return $this->getQuery();
        });

        $builder = $this->getBuilder();

        $this->assertTrue(Builder::hasGlobalMacro('foo'));
        $this->assertSame('bar', $builder->foo('bar'));
        $this->assertEquals($builder->bam(), $builder->getQuery());

        Builder::macro(name: 'uppercase', macro: 'strtoupper');
        $this->assertSame('TAYLOR', Builder::getGlobalMacro('uppercase')('Taylor'));

        Builder::macro('length', strlen(...));
        $this->assertSame(6, Builder::length('Taylor'));
        $this->assertSame(6, $builder->length('Taylor'));
    }

    public function testMixinPreservesExistingGlobalMacroWhenReplacementIsDisabled(): void
    {
        Builder::macro('label', static fn () => 'original');

        Builder::mixin(new class {
            /**
             * Get the label macro.
             */
            public function label(): Closure
            {
                return static fn () => 'replacement';
            }
        }, replace: false);

        $this->assertSame('original', $this->getBuilder()->label());
    }

    public function testLocalMacroRejectsNonCallableObjectsAtRegistration(): void
    {
        $this->expectException(TypeError::class);

        $this->getBuilder()->macro('invalid', new stdClass);
    }

    public function testMixinRejectsNonCallableGlobalMacrosAtRegistration(): void
    {
        $this->expectException(TypeError::class);

        Builder::mixin(new class {
            /**
             * Return an invalid macro.
             */
            public function invalid(): object
            {
                return new stdClass;
            }
        });
    }

    public function testMissingStaticMacrosThrowsProperException(): void
    {
        $this->expectExceptionObject(new BadMethodCallException('Call to undefined method Hypervel\Database\Eloquent\Builder::missingMacro()'));

        Builder::missingMacro();
    }

    public function testGetModelsProperlyHydratesModels(): void
    {
        $builder = $this->newBuilder($this->newConnection());

        $models = $builder->getModels(['name', 'age']);

        $this->assertContainsOnlyInstancesOf(Stub::class, $models);
        $this->assertSame(['taylor', 'dayle'], array_map(fn (Stub $model): string => $model->name, $models));
        $this->assertSame(28, $models[1]->age);
    }

    public function testEagerLoadRelationsCanBeFlushed(): void
    {
        $builder = new Builder($this->getMockQueryBuilder());

        $builder->setEagerLoads(['foo']);

        $this->assertSame(['foo'], $builder->getEagerLoads());

        $builder->withoutEagerLoads();

        $this->assertEmpty($builder->getEagerLoads());
    }

    public function testWithoutEagerLoadExcludesRequestedRelationsAndPreservesConstraints(): void
    {
        $model = (new Stub)->setTable('foo_table')->setRelations([
            'author' => null, 'comments' => new Collection, 'editor' => null, '2024' => null,
        ]);
        $builder = (new Builder($this->getMockQueryBuilder()))->setModel($model);
        $comments = static fn (Relation $relation) => $relation->where('published', true);
        $builder->setEagerLoads(['author' => static fn () => null, 'comments' => $comments]);

        $loads = $builder->withoutEagerLoad(['author'])->getEagerLoads();

        $this->assertSame(['comments', 'editor'], array_keys($loads));
        $this->assertSame($comments, $loads['comments']);
    }

    public function testRelationshipEagerLoadProcess(): void
    {
        $builder = Double::for(new Builder($this->getMockQueryBuilder()))->passthru();
        $builder->setEagerLoads([
            'orders' => function ($query) {
                $_SERVER['__eloquent.constrain'] = $query;
            },
            'orders.lines' => fn () => $this->fail('Nested relationships must load on their own query.'),
        ]);
        $relation = Double::for(Relation::class)->strict();
        $relation->expects('addEagerConstraints')->with(['models']);
        $relation->expects('initRelation')->with(['models'], 'orders')->returns(['models']);
        $eagerResults = new Collection(['results']);
        $relation->expects('getEager')->returns($eagerResults);
        $relation->expects('match')->with(['models'], Argument::same($eagerResults), 'orders')->returns(['models.matched']);
        $builder->expects('getRelation')->with('orders')->returns($relation);
        $results = $builder->eagerLoadRelations(['models']);

        $this->assertEquals(['models.matched'], $results);
        $this->assertEquals($relation, $_SERVER['__eloquent.constrain']);
        unset($_SERVER['__eloquent.constrain']);
    }

    public function testRelationshipEagerLoadProcessForImplicitlyEmpty(): void
    {
        $model = new ModelSelfRelatedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $constrained = null;

        $models = [
            new ModelSelfRelatedStub,
            new ModelSelfRelatedStub,
        ];

        $model->newQuery()->with(['parentFoo' => function ($query) use (&$constrained) {
            $constrained = $query;
        }])->eagerLoadRelations($models);

        $this->assertNotNull($constrained);
        $this->assertTrue($models[0]->relationLoaded('parentFoo'));
        $this->assertNull($models[0]->parentFoo);
        $this->assertNull($models[1]->parentFoo);
    }

    public function testGetRelationProperlySetsNestedRelationships(): void
    {
        $model = new ModelSelfRelatedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $builder = $model->newQuery();
        $builder->setEagerLoads(['childFoos' => null, 'childFoos.parentFoo' => null, 'childFoos.parentFoo.childFoo' => null]);

        $relation = $builder->getRelation('childFoos');

        $this->assertSame(['parentFoo', 'parentFoo.childFoo'], array_keys($relation->getQuery()->getEagerLoads()));
    }

    public function testGetRelationProperlySetsNestedRelationshipsWithSimilarNames(): void
    {
        $model = new ModelSelfRelatedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $builder = $model->newQuery();
        $builder->setEagerLoads(['childFoo' => null, 'childFoos' => null, 'childFoos.parentFoo' => null, 'childFoos.parentFoo.childFoo' => null]);

        $relation = $builder->getRelation('childFoo');
        $groupsRelation = $builder->getRelation('childFoos');

        $this->assertSame([], array_keys($relation->getQuery()->getEagerLoads()));
        $this->assertSame(['parentFoo', 'parentFoo.childFoo'], array_keys($groupsRelation->getQuery()->getEagerLoads()));
    }

    public function testGetRelationThrowsException(): void
    {
        $this->expectException(RelationNotFoundException::class);

        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $model->newQuery()->getRelation('invalid');
    }

    #[TestWith(['with'])]
    #[TestWith(['withWhereHas'])]
    #[TestWith(['withWhereRelation'])]
    public function testEagerLoadConstraintsDoNotRetainTheBuilder(string $method): void
    {
        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            $builder = ModelParentStub::query();

            match ($method) {
                'with' => $builder->with('foo'),
                'withWhereHas' => $builder->withWhereHas('foo', static fn (Builder $query): Builder => $query->where('active', true)),
                'withWhereRelation' => $builder->withWhereRelation('foo', 'active', true),
            };

            $reference = WeakReference::create($builder);
            unset($builder);

            $this->assertNull($reference->get());
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }

            gc_collect_cycles();
        }
    }

    public function testEagerLoadCombinesNestedSelectionsWithAnExplicitConstraint(): void
    {
        $model = new ModelSelfRelatedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery();
        $query->with([
            'parentFoo:id' => ['parentFoo'],
            'parentFoo' => static function (Builder $query): void {
                $query->where('active', true);
            },
        ]);

        $related = $model->newQuery();
        $this->assertSame($related, $query->getEagerLoads()['parentFoo']($related));
        $this->assertSame(['id'], $related->getQuery()->columns);
        $this->assertSame('active', $related->getQuery()->wheres[0]['column']);
    }

    public function testNestedEagerLoadsPreserveParentConstraintsAndBuilderHooks(): void
    {
        $custom = new class($this->getMockQueryBuilder()) extends Builder {
            public array $names = [];

            /**
             * Record the names passed to the builder hook.
             */
            #[Override]
            protected function addNestedWiths(string $name, array $results): array
            {
                $this->names[] = $name;

                return parent::addNestedWiths($name, $results);
            }
        };

        foreach ([$this->getBuilder(), $custom] as $builder) {
            $loads = $builder->with(['orders' => static fn () => 'kept', 'orders.lines.item'])->getEagerLoads();
            $this->assertSame(['orders', 'orders.lines', 'orders.lines.item'], array_keys($loads));
            $this->assertSame('kept', $loads['orders']($builder));
        }

        $this->assertSame(['orders', 'orders.lines.item'], $custom->names);
    }

    public function testEagerLoadParsingSetsProperRelationships(): void
    {
        $builder = $this->getBuilder();
        $builder->with(['orders', 'orders.lines']);
        $eagers = $builder->getEagerLoads();

        $this->assertEquals(['orders', 'orders.lines'], array_keys($eagers));
        $this->assertInstanceOf(Closure::class, $eagers['orders']);
        $this->assertInstanceOf(Closure::class, $eagers['orders.lines']);

        $builder = $this->getBuilder();
        $builder->with('orders', 'orders.lines');
        $eagers = $builder->getEagerLoads();

        $this->assertEquals(['orders', 'orders.lines'], array_keys($eagers));
        $this->assertInstanceOf(Closure::class, $eagers['orders']);
        $this->assertInstanceOf(Closure::class, $eagers['orders.lines']);

        $builder = $this->getBuilder();
        $builder->with('orders', null);
        $eagers = $builder->getEagerLoads();

        $this->assertEquals(['orders'], array_keys($eagers));
        $this->assertInstanceOf(Closure::class, $eagers['orders']);

        $builder = $this->getBuilder();
        $builder->with(['orders.lines']);
        $eagers = $builder->getEagerLoads();

        $this->assertEquals(['orders', 'orders.lines'], array_keys($eagers));
        $this->assertInstanceOf(Closure::class, $eagers['orders']);
        $this->assertInstanceOf(Closure::class, $eagers['orders.lines']);

        $builder = $this->getBuilder();
        $builder->with(['orders' => function () {
            return 'foo';
        }]);
        $eagers = $builder->getEagerLoads();

        $this->assertSame('foo', $eagers['orders']($this->getBuilder()));

        $builder = $this->getBuilder();
        $builder->with(['orders.lines' => function () {
            return 'foo';
        }]);
        $eagers = $builder->getEagerLoads();

        $this->assertInstanceOf(Closure::class, $eagers['orders']);
        $this->assertNull($eagers['orders']());
        $this->assertSame('foo', $eagers['orders.lines']($this->getBuilder()));

        $builder = $this->getBuilder();
        $builder->with('orders.lines', function () {
            return 'foo';
        });
        $eagers = $builder->getEagerLoads();

        $this->assertInstanceOf(Closure::class, $eagers['orders']);
        $this->assertNull($eagers['orders']());
        $this->assertSame('foo', $eagers['orders.lines']($this->getBuilder()));
    }

    public function testQueryPassThru(): void
    {
        $called = false;
        BaseBuilder::macro('foobar', function () use (&$called) {
            $called = true;

            return 'foo';
        });
        $builder = $this->newBuilder($this->useInMemoryConnection());

        $this->assertSame($builder, $builder->foobar());
        $this->assertTrue($called);

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('insert')->with(['bar'])->returns(true);

        $this->assertTrue($builder->insert(['bar']));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('insertOrIgnore')->with(['bar'])->returns(1);

        $this->assertSame(1, $builder->insertOrIgnore(['bar']));

        $builder = $this->getBuilder();
        $inserted = new BaseCollection([(object) ['baz' => 'foo']]);
        $builder->getQuery()->expects('insertOrIgnoreReturning')->with(['bar'], ['baz'])->returns($inserted);

        $this->assertSame($inserted, $builder->insertOrIgnoreReturning(['bar'], ['baz']));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('insertOrIgnoreUsing')->with(['bar'], 'baz')->returns(1);

        $this->assertSame(1, $builder->insertOrIgnoreUsing(['bar'], 'baz'));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('insertGetId')->with(['bar'])->returns(123);

        $this->assertSame(123, $builder->insertGetId(['bar']));

        $builder = $this->getBuilder();
        $builder->getQuery()->expects('insertUsing')->with(['bar'], 'baz')->returns(1);

        $this->assertSame(1, $builder->insertUsing(['bar'], 'baz'));

        $builder = $this->getBuilder();
        $expression = new Expression('foo');
        $builder->getQuery()->expects('raw')->with('bar')->returns($expression);

        $this->assertSame($expression, $builder->raw('bar'));
    }

    public function testApplyScopeCallbackReceivesAndReturnsSameBuilder(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery();
        $differentQuery = $model->newQuery();
        $receivedQuery = null;

        $result = $query->applyScopeCallback(function (Builder $scopeQuery) use (&$receivedQuery, $differentQuery): Builder {
            $receivedQuery = $scopeQuery;

            return $differentQuery;
        });

        $this->assertSame($query, $receivedQuery);
        $this->assertNotSame($query, $differentQuery);
        $this->assertSame($query, $result);
    }

    public function testApplyScopeCallbackGroupsExistingAndCallbackOrConditions(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()
            ->where('tenant_id', 1)
            ->orWhere('is_active', true);

        $query->applyScopeCallback(function (Builder $scopeQuery): void {
            $scopeQuery->where('status', 'draft')->orWhere('is_public', true);
        });

        $this->assertSame(
            'select * from "table" where ("tenant_id" = ? or "is_active" = ?) and ("status" = ? or "is_public" = ?)',
            $query->toSql(),
        );
        $this->assertSame([1, true, 'draft', true], $query->getBindings());
    }

    public function testApplyScopeCallbackGroupsStructuredPredicateSlices(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->where('status', 'active');

        $query->applyScopeCallback(function (Builder $scopeQuery): void {
            $scopeQuery->where('tenant_id', 1);
        });

        $this->assertSame(
            'select * from "table" where ("status" = ?) and ("tenant_id" = ?)',
            $query->toSql(),
        );
        $this->assertSame(['active', 1], $query->getBindings());
    }

    public function testApplyScopesPreserveSingleNegatedUserPredicate(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()
            ->whereNot('status', 'inactive')
            ->withGlobalScope('tenant', function (Builder $scopeQuery): void {
                $scopeQuery->where('tenant_id', 1);
            });

        $this->assertSame(
            'select * from "table" where (not "status" = ?) and ("tenant_id" = ?)',
            $query->toSql(),
        );
        $this->assertSame(['inactive', 1], $query->getBindings());
    }

    public function testApplyScopesGroupOpaqueUserPredicates(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $scope = function (Builder $scopeQuery): void {
            $scopeQuery->where('tenant_id', 1);
        };

        $rawQuery = $model->newQuery()
            ->whereRaw('1 = 1 OR tenant_id = ?', [2])
            ->withGlobalScope('tenant', $scope);

        $this->assertSame(
            'select * from "table" where (1 = 1 OR tenant_id = ?) and ("tenant_id" = ?)',
            $rawQuery->toSql(),
        );
        $this->assertSame([2, 1], $rawQuery->getBindings());

        $expressionQuery = $model->newQuery()
            ->whereNull(new Expression('1 = 1 OR name'))
            ->withGlobalScope('tenant', $scope);

        $this->assertSame(
            'select * from "table" where (1 = 1 OR name is null) and ("tenant_id" = ?)',
            $expressionQuery->toSql(),
        );
        $this->assertSame([1], $expressionQuery->getBindings());
    }

    public function testApplyScopesGroupOpaqueScopePredicates(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()
            ->where('status', 'active')
            ->withGlobalScope('visibility', function (Builder $scopeQuery): void {
                $scopeQuery->whereRaw('tenant_id = 1 OR is_public = 1');
            });

        $this->assertSame(
            'select * from "table" where ("status" = ?) and (tenant_id = 1 OR is_public = 1)',
            $query->toSql(),
        );
        $this->assertSame(['active'], $query->getBindings());
    }

    public function testApplyScopeCallbackWithoutExistingWheresKeepsScopeConditionsGroupedForLaterConstraints(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery();

        $query->applyScopeCallback(function (Builder $scopeQuery): void {
            $scopeQuery->where('tenant_id', 1)
                ->orWhere('is_public', true);
        });

        $query->where('status', 'active');

        $this->assertSame(
            'select * from "table" where ("tenant_id" = ? or "is_public" = ?) and "status" = ?',
            $query->toSql(),
        );
        $this->assertSame([1, true, 'active'], $query->getBindings());
    }

    public function testApplyScopeCallbackWithoutWheresLeavesQueryUnchanged(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery();
        $sql = $query->toSql();
        $bindings = $query->getBindings();

        $query->applyScopeCallback(static function (): void {
        });

        $this->assertSame($sql, $query->toSql());
        $this->assertSame($bindings, $query->getBindings());
    }

    public function testRealNestedWhereWithScopes(): void
    {
        $model = new NestedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->where('foo', '=', 'bar')->where(function ($query) {
            $query->where('baz', '>', 9000);
        });
        $this->assertSame('select * from "table" where ("foo" = ? and ("baz" > ?)) and ("table"."deleted_at" is null)', $query->toSql());
        $this->assertEquals(['bar', 9000], $query->getBindings());
    }

    public function testRealNestedWhereWithScopesMacro(): void
    {
        $model = new NestedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->where('foo', '=', 'bar')->where(function ($query) {
            $query->where('baz', '>', 9000)->onlyTrashed();
        })->withTrashed();
        $this->assertSame('select * from "table" where "foo" = ? and ("baz" > ? and "table"."deleted_at" is not null)', $query->toSql());
        $this->assertEquals(['bar', 9000], $query->getBindings());
    }

    public function testRealNestedWhereWithMultipleScopesAndOneDeadScope(): void
    {
        $model = new NestedStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->empty()->where('foo', '=', 'bar')->empty()->where(function ($query) {
            $query->empty()->where('baz', '>', 9000);
        });
        $this->assertSame('select * from "table" where ("foo" = ? and ("baz" > ?)) and ("table"."deleted_at" is null)', $query->toSql());
        $this->assertEquals(['bar', 9000], $query->getBindings());
    }

    public function testSimpleWhereNot(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->whereNot('name', 'foo')->whereNot('name', '<>', 'bar');
        $this->assertSame('select * from "table" where not "name" = ? and not "name" <> ?', $query->toSql());
        $this->assertEquals(['foo', 'bar'], $query->getBindings());
    }

    public function testWhereNotWithClosure(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->whereNot(function ($query) {
            $query->where('baz', '>', 9000);
        });

        $this->assertSame('select * from "table" where not ("baz" > ?)', $query->toSql());
        $this->assertEquals([9000], $query->getBindings());
    }

    public function testSimpleOrWhereNot(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->orWhereNot('name', 'foo')->orWhereNot('name', '<>', 'bar');
        $this->assertSame('select * from "table" where not "name" = ? or not "name" <> ?', $query->toSql());
        $this->assertEquals(['foo', 'bar'], $query->getBindings());
    }

    public function testWhereNotWithArrayConditions(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereNot(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "table" where not (("foo" = ? and "bar" = ?))', $query->toSql());
        $this->assertEquals([1, 2], $query->getBindings());

        $query = $model->newQuery()->whereNot([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "table" where not (("foo" = ? and "bar" < ?))', $query->toSql());
        $this->assertEquals([1, 2], $query->getBindings());

        $query = $model->newQuery()->where('baz', 3)->orWhereNot(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "table" where "baz" = ? or not (("foo" = ? or "bar" = ?))', $query->toSql());
        $this->assertEquals([3, 1, 2], $query->getBindings());
    }

    public function testOrWhereNotWithClosure(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->where('foo', 'bar')->orWhereNot(function ($query) {
            $query->where('baz', '>', 9000);
        });

        $this->assertSame('select * from "table" where "foo" = ? or not ("baz" > ?)', $query->toSql());
        $this->assertEquals(['bar', 9000], $query->getBindings());
    }

    public function testQueryableWhereForwardersAcceptBuilderAndRelationSubqueries(): void
    {
        $model = new ModelParentStub;
        $model->foo_id = 7;
        $connection = $this->mockConnectionForModel($model, 'SQLite');
        $subquery = $connection->query()
            ->select('score')
            ->from('scores')
            ->where('active', true);

        $builder = $model->newQuery()
            ->where($model->foo(), '>', 5)
            ->orWhere($subquery, '<', 4)
            ->whereNot($subquery, '=', 3)
            ->orWhereNot($subquery, '=', 2);

        $this->assertSame(
            'select * from "model_parent_stubs" where (select * from "model_close_related_stubs" where "model_close_related_stubs"."id" = ?) > ? or (select "score" from "scores" where "active" = ?) < ? and not (select "score" from "scores" where "active" = ?) = ? or not (select "score" from "scores" where "active" = ?) = ?',
            $builder->toSql()
        );
        $this->assertSame([7, 5, true, 4, true, 3, true, 2], $builder->getBindings());
    }

    public function testFirstWhereAcceptsRelationSubquery(): void
    {
        $model = new ModelParentStub;
        $model->foo_id = 7;
        $connection = $this->mockConnectionForModel($model, 'SQLite');
        $connection->allows('getWritableName')->returns('database');
        $connection->expects('select')->with(
            'select * from "model_parent_stubs" where (select * from "model_close_related_stubs" where "model_close_related_stubs"."id" = ?) > ? limit 1',
            [7, 5],
            true,
            [],
        )->returns([['id' => 11]]);

        $result = $model->newQuery()->firstWhere($model->foo(), '>', 5);

        $this->assertInstanceOf(ModelParentStub::class, $result);
        $this->assertSame(11, $result->id);
    }

    public function testRealQueryDynamicScopesWithNamedArguments(): void
    {
        $model = new DynamicScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->dynamic(bar: 'baz');
        $this->assertSame('select * from "table" where ("foo" = ?)', $query->toSql());
        $this->assertEquals(['baz'], $query->getBindings());
    }

    public function testRealQueryHigherOrderOrWhereScopes(): void
    {
        $model = new HigherOrderWhereScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->one()->orWhere->two();
        $this->assertSame('select * from "table" where ("one" = ?) or (("two" = ?))', $query->toSql());
    }

    public function testRealQueryChainedHigherOrderOrWhereScopes(): void
    {
        $model = new HigherOrderWhereScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->one()->orWhere->two()->orWhere->three();
        $this->assertSame('select * from "table" where ("one" = ?) or (("two" = ?)) or (("three" = ?))', $query->toSql());
    }

    public function testRealQueryHigherOrderWhereNotScopes(): void
    {
        $model = new HigherOrderWhereScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->one()->whereNot->two();
        $this->assertSame('select * from "table" where ("one" = ?) and not (("two" = ?))', $query->toSql());
    }

    public function testRealQueryChainedHigherOrderWhereNotScopes(): void
    {
        $model = new HigherOrderWhereScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->one()->whereNot->two()->whereNot->three();
        $this->assertSame('select * from "table" where ("one" = ?) and not (("two" = ?)) and not (("three" = ?))', $query->toSql());
    }

    public function testRealQueryHigherOrderOrWhereNotScopes(): void
    {
        $model = new HigherOrderWhereScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->one()->orWhereNot->two();
        $this->assertSame('select * from "table" where ("one" = ?) or not (("two" = ?))', $query->toSql());
    }

    public function testRealQueryChainedHigherOrderOrWhereNotScopes(): void
    {
        $model = new HigherOrderWhereScopeStub;
        $this->mockConnectionForModel($model, 'SQLite');
        $query = $model->newQuery()->one()->orWhereNot->two()->orWhereNot->three();
        $this->assertSame('select * from "table" where ("one" = ?) or not (("two" = ?)) or not (("three" = ?))', $query->toSql());
    }

    public function testWhereBelongsTo(): void
    {
        $related = new WhereBelongsToStub([
            'id' => 1,
            'parent_id' => 2,
        ]);

        $parent = new WhereBelongsToStub([
            'id' => 2,
            'parent_id' => 1,
        ]);

        $builder = $this->getBuilder();
        $builder->allows('from')->with('where_belongs_to_stubs');
        $builder->setModel($related);
        $builder->getQuery()->expects('whereIn')->with('where_belongs_to_stubs.parent_id', [2], 'and');

        $result = $builder->whereBelongsTo($parent);
        $this->assertEquals($result, $builder);

        $builder = $this->getBuilder();
        $builder->allows('from')->with('where_belongs_to_stubs');
        $builder->setModel($related);
        $builder->getQuery()->expects('whereIn')->with('where_belongs_to_stubs.parent_id', [2], 'and');

        $result = $builder->whereBelongsTo($parent, 'parent');
        $this->assertEquals($result, $builder);

        $parents = new Collection([new WhereBelongsToStub([
            'id' => 2,
            'parent_id' => 1,
        ]), new WhereBelongsToStub([
            'id' => 3,
            'parent_id' => 1,
        ])]);

        $builder = $this->getBuilder();
        $builder->allows('from')->with('where_belongs_to_stubs');
        $builder->setModel($related);
        $builder->getQuery()->expects('whereIn')->with('where_belongs_to_stubs.parent_id', [2, 3], 'and');

        $result = $builder->whereBelongsTo($parents);
        $this->assertEquals($result, $builder);

        $builder = $this->getBuilder();
        $builder->allows('from')->with('where_belongs_to_stubs');
        $builder->setModel($related);
        $builder->getQuery()->expects('whereIn')->with('where_belongs_to_stubs.parent_id', [2, 3], 'and');

        $result = $builder->whereBelongsTo($parents, 'parent');
        $this->assertEquals($result, $builder);
    }

    public function testWhereAttachedTo(): void
    {
        $related = new ModelFarRelatedStub;
        $related->id = 49;
        $related->name = 'test';

        $builder = ModelParentStub::whereAttachedTo($related, 'roles');

        $this->assertSame('select * from "model_parent_stubs" where exists (select * from "model_far_related_stubs" inner join "user_role" on "model_far_related_stubs"."id" = "user_role"."related_id" where ("model_parent_stubs"."id" = "user_role"."self_id") and ("model_far_related_stubs"."id" in (49)))', $builder->toSql());
    }

    public function testWhereAttachedToCollection(): void
    {
        $model1 = new ModelParentStub;
        $model1->id = 3;
        $model1->name = 'test3';

        $model2 = new ModelParentStub;
        $model2->id = 4;
        $model2->name = 'test4';

        $builder = ModelFarRelatedStub::whereAttachedTo(new Collection([$model1, $model2]), 'roles');

        $this->assertSame('select * from "model_far_related_stubs" where exists (select * from "model_parent_stubs" inner join "user_role" on "model_parent_stubs"."id" = "user_role"."self_id" where ("model_far_related_stubs"."id" = "user_role"."related_id") and ("model_parent_stubs"."id" in (3, 4)))', $builder->toSql());
    }

    public function testDeleteOverride(): void
    {
        $builder = $this->getBuilder();
        $builder->onDelete(function ($builder) {
            return ['foo' => $builder];
        });
        $this->assertEquals(['foo' => $builder], $builder->delete());
    }

    public function testWithCount(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withCount('foo');

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_count" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithCountAndSelect(): void
    {
        $model = new ModelParentStub;

        $builder = $model->select('id')->withCount('foo');

        $this->assertSame('select "id", (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_count" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithCountSecondRelationWithClosure(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withCount(['address', 'foo' => function ($query) {
            $query->where('active', false);
        }]);

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "address_count", (select count(*) from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("active" = ?)) as "foo_count" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithCountAndMergedWheres(): void
    {
        $model = new ModelParentStub;

        $builder = $model->select('id')->withCount(['activeFoo' => function ($q) {
            $q->where('bam', '>', 'qux');
        }]);

        $this->assertSame('select "id", (select count(*) from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("bam" > ?) and "active" = ?) as "active_foo_count" from "model_parent_stubs"', $builder->toSql());
        $this->assertEquals(['qux', true], $builder->getBindings());
    }

    public function testWithCountAndGlobalScope(): void
    {
        $model = new ModelParentStub;
        ModelCloseRelatedStub::addGlobalScope('withCount', function ($query) {
            return $query->addSelect('id');
        });

        $builder = $model->select('id')->withCount(['foo']);

        // Remove the global scope so it doesn't interfere with any other tests
        ModelCloseRelatedStub::addGlobalScope('withCount', function ($query) {
        });

        $this->assertSame('select "id", (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_count" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithMin(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withMin('foo', 'price');

        $this->assertSame('select "model_parent_stubs".*, (select min("model_close_related_stubs"."price") from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_min_price" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithMinExpression(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withMin('foo', new Expression('price - discount'));

        $this->assertSame('select "model_parent_stubs".*, (select min(price - discount) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_min_price_discount" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithMinOnBelongsToMany(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withMin('roles', 'id');

        $this->assertSame('select "model_parent_stubs".*, (select min("model_far_related_stubs"."id") from "model_far_related_stubs" inner join "user_role" on "model_far_related_stubs"."id" = "user_role"."related_id" where "model_parent_stubs"."id" = "user_role"."self_id") as "roles_min_id" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithMinOnSelfRelated(): void
    {
        $model = new ModelSelfRelatedStub;

        $sql = $model->withMin('childFoos', 'created_at')->toSql();

        // alias has a dynamic hash, so replace with a static string for comparison
        $alias = 'self_alias_hash';
        $aliasRegex = '/\b(hypervel_reserved_\d+)(\b|$)/i';

        $sql = preg_replace($aliasRegex, $alias, $sql);

        $this->assertSame('select "self_related_stubs".*, (select min("self_alias_hash"."created_at") from "self_related_stubs" as "self_alias_hash" where "self_related_stubs"."id" = "self_alias_hash"."parent_id") as "child_foos_min_created_at" from "self_related_stubs"', $sql);
    }

    public function testWithMax(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withMax('foo', 'price');

        $this->assertSame('select "model_parent_stubs".*, (select max("model_close_related_stubs"."price") from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_max_price" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithMaxExpression(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withMax('foo', new Expression('price - discount'));

        $this->assertSame('select "model_parent_stubs".*, (select max(price - discount) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_max_price_discount" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithAvg(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withAvg('foo', 'price');

        $this->assertSame('select "model_parent_stubs".*, (select avg("model_close_related_stubs"."price") from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_avg_price" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWitAvgExpression(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withAvg('foo', new Expression('price - discount'));

        $this->assertSame('select "model_parent_stubs".*, (select avg(price - discount) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_avg_price_discount" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithCountAndConstraintsAndHaving(): void
    {
        $model = new ModelParentStub;

        $builder = $model->where('bar', 'baz');
        $builder->withCount(['foo' => function ($q) {
            $q->where('bam', '>', 'qux');
        }])->having('foo_count', '>=', 1);

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("bam" > ?)) as "foo_count" from "model_parent_stubs" where "bar" = ? having "foo_count" >= ?', $builder->toSql());
        $this->assertEquals(['qux', 'baz', 1], $builder->getBindings());
    }

    public function testWithCountAndRename(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withCount('foo as foo_bar');

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_bar" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithCountWithConstrainedDottedAlias(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withCount(['foo as a.b' => function ($query): void {
            $query->where('active', true);
        }]);

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("active" = ?)) as "a.b" from "model_parent_stubs"', $builder->toSql());
        $this->assertSame([true], $builder->getBindings());
    }

    public function testWithCountMultipleAndPartialRename(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withCount(['foo as foo_bar', 'foo']);

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_bar", (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_count" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithAggregateAlias(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withAggregate('foo', new Expression('TIMESTAMPDIFF(SECOND, `created_at`, `updated_at`)'), 'sum');

        $this->assertSame(
            'select "model_parent_stubs".*, (select sum(TIMESTAMPDIFF(SECOND, `created_at`, `updated_at`)) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_sum_timestampdiffsecond_created_at_updated_at" from "model_parent_stubs"',
            $builder->toSql()
        );
    }

    public function testWithAggregateNumericExpression(): void
    {
        $model = new ModelParentStub;

        $this->assertSame(
            'select "model_parent_stubs".*, (select count(1) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_count1" from "model_parent_stubs"',
            $model->withAggregate('foo', new Expression(1), 'count')->toSql()
        );
        $this->assertSame(
            'select "model_parent_stubs".*, (select sum(1.5) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_sum15" from "model_parent_stubs"',
            $model->withSum('foo', new Expression(1.5))->toSql()
        );
    }

    public function testWithAggregateAndSelfRelationConstrain(): void
    {
        Stub::resolveRelationUsing('children', function ($model) {
            return $model->hasMany(Stub::class, 'parent_id', 'id')->where('enum_value', new stdClass);
        });

        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $relationHash = $model->children()->getRelationCountHash(false);

        $builder = $model->withCount('children');

        $this->assertSame(vsprintf('select "table".*, (select count(*) from "table" as "%s" where "table"."id" = "%s"."parent_id" and "enum_value" = ?) as "children_count" from "table"', [$relationHash, $relationHash]), $builder->toSql());
    }

    public function testWithExists(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withExists('foo');

        $this->assertSame('select "model_parent_stubs".*, exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_exists" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithExistsRejectsConstraintTimeoutBeforeEmbeddingTheConstraint(): void
    {
        $this->assertRelationshipConstraintTimeoutRejected(function (Builder $builder): void {
            $builder->withExists(['foo' => function ($query): void {
                $query->where('active', true)->timeout(2);
            }]);
        });
    }

    public function testWithCountRejectsConstraintTimeoutBeforeEmbeddingTheConstraint(): void
    {
        $this->assertRelationshipConstraintTimeoutRejected(function (Builder $builder): void {
            $builder->withCount(['foo' => function ($query): void {
                $query->where('active', true)->timeout(2);
            }]);
        });
    }

    public function testWithExistsAndSelect(): void
    {
        $model = new ModelParentStub;

        $builder = $model->select('id')->withExists('foo');

        $this->assertSame('select "id", exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_exists" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithExistsAndMergedWheres(): void
    {
        $model = new ModelParentStub;

        $builder = $model->select('id')->withExists(['activeFoo' => function ($q) {
            $q->where('bam', '>', 'qux');
        }]);

        $this->assertSame('select "id", exists(select * from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("bam" > ?) and "active" = ?) as "active_foo_exists" from "model_parent_stubs"', $builder->toSql());
        $this->assertEquals(['qux', true], $builder->getBindings());
    }

    public function testWithExistsAndGlobalScope(): void
    {
        $model = new ModelParentStub;
        ModelCloseRelatedStub::addGlobalScope('withExists', function ($query) {
            return $query->addSelect('id');
        });

        $builder = $model->select('id')->withExists(['foo']);

        // Remove the global scope so it doesn't interfere with any other tests
        ModelCloseRelatedStub::addGlobalScope('withExists', function ($query) {
        });

        $this->assertSame('select "id", exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_exists" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithExistsOnBelongsToMany(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withExists('roles');

        $this->assertSame('select "model_parent_stubs".*, exists(select * from "model_far_related_stubs" inner join "user_role" on "model_far_related_stubs"."id" = "user_role"."related_id" where "model_parent_stubs"."id" = "user_role"."self_id") as "roles_exists" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithExistsOnSelfRelated(): void
    {
        $model = new ModelSelfRelatedStub;

        $sql = $model->withExists('childFoos')->toSql();

        // alias has a dynamic hash, so replace with a static string for comparison
        $alias = 'self_alias_hash';
        $aliasRegex = '/\b(hypervel_reserved_\d+)(\b|$)/i';

        $sql = preg_replace($aliasRegex, $alias, $sql);

        $this->assertSame('select "self_related_stubs".*, exists(select * from "self_related_stubs" as "self_alias_hash" where "self_related_stubs"."id" = "self_alias_hash"."parent_id") as "child_foos_exists" from "self_related_stubs"', $sql);
    }

    public function testWithExistsAndRename(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withExists('foo as foo_bar');

        $this->assertSame('select "model_parent_stubs".*, exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_bar" from "model_parent_stubs"', $builder->toSql());
    }

    public function testWithExistsWithLiteralAliases(): void
    {
        foreach (['a.b', 'data->x'] as $alias) {
            $model = new ModelParentStub;

            $builder = $model->withExists('foo as ' . $alias);

            $this->assertSame('select "model_parent_stubs".*, exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "' . $alias . '" from "model_parent_stubs"', $builder->toSql());
            $this->assertSame([], $builder->getBindings());
        }
    }

    public function testWithExistsMultipleAndPartialRename(): void
    {
        $model = new ModelParentStub;

        $builder = $model->withExists(['foo as foo_bar', 'foo']);

        $this->assertSame('select "model_parent_stubs".*, exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_bar", exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_exists" from "model_parent_stubs"', $builder->toSql());
    }

    public function testHasWithConstraintsAndHavingInSubquery(): void
    {
        $model = new ModelParentStub;

        $builder = $model->where('bar', 'baz');
        $builder->whereHas('foo', function ($q) {
            $q->having('bam', '>', 'qux');
        })->where('quux', 'quuux');

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? and exists (select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id" having "bam" > ?) and "quux" = ?', $builder->toSql());
        $this->assertEquals(['baz', 'qux', 'quuux'], $builder->getBindings());
    }

    public function testHasWithConstraintsWithOrWhereAndHavingInSubquery(): void
    {
        $model = new ModelParentStub;

        $builder = $model->where('name', 'larry');
        $builder->whereHas('address', function ($q) {
            $q->where('zipcode', '90210');
            $q->orWhere('zipcode', '90220');
            $q->having('street', '=', 'fooside dr');
        })->where('age', 29);

        $this->assertSame('select * from "model_parent_stubs" where "name" = ? and exists (select * from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("zipcode" = ? or "zipcode" = ?) having "street" = ?) and "age" = ?', $builder->toSql());
        $this->assertEquals(['larry', '90210', '90220', 'fooside dr', 29], $builder->getBindings());
    }

    public function testHasWithConstraintsWithOrWhereAndSubqueryInRelationFromClause(): void
    {
        ModelParentStub::resolveRelationUsing('addressAsExpression', function ($model) {
            return $model->address()->fromSub(ModelCloseRelatedStub::query(), 'model_close_related_stubs');
        });

        $model = new ModelParentStub;

        $builder = $model->where('name', 'larry');
        $builder->whereHas('addressAsExpression', function ($q) {
            $q->where('zipcode', '90210');
            $q->orWhere('zipcode', '90220');
            $q->having('street', '=', 'fooside dr');
        })->where('age', 29);

        $this->assertSame('select * from "model_parent_stubs" where "name" = ? and exists (select * from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("zipcode" = ? or "zipcode" = ?) having "street" = ?) and "age" = ?', $builder->toSql());
        $this->assertEquals(['larry', '90210', '90220', 'fooside dr', 29], $builder->getBindings());
    }

    public function testHasWithConstraintsAndJoinAndHavingInSubquery(): void
    {
        $model = new ModelParentStub;
        $builder = $model->where('bar', 'baz');
        $builder->whereHas('foo', function ($q) {
            $q->join('quuuux', function ($j) {
                $j->where('quuuuux', '=', 'quuuuuux');
            });
            $q->having('bam', '>', 'qux');
        })->where('quux', 'quuux');

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? and exists (select * from "model_close_related_stubs" inner join "quuuux" on "quuuuux" = ? where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id" having "bam" > ?) and "quux" = ?', $builder->toSql());
        $this->assertEquals(['baz', 'quuuuuux', 'qux', 'quuux'], $builder->getBindings());
    }

    public function testHasWithConstraintsAndHavingInSubqueryWithCount(): void
    {
        $model = new ModelParentStub;

        $builder = $model->where('bar', 'baz');
        $builder->whereHas('foo', function ($q) {
            $q->having('bam', '>', 'qux');
        }, '>=', 2)->where('quux', 'quuux');

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? and (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id" having "bam" > ?) >= 2 and "quux" = ?', $builder->toSql());
        $this->assertEquals(['baz', 'qux', 'quuux'], $builder->getBindings());
    }

    public function testRelationshipCountCapturesBindingsAddedBeforeCompilation(): void
    {
        $builder = (new ModelParentStub)->where('tenant_id', 1)
            ->whereHas('foo', function (Builder $query) {
                $query->beforeQuery(fn (BaseBuilder $query) => $query->where('status', 'paid'));
            }, '>=', 2)
            ->where('active', true);

        $this->assertSame([1, 'paid', true], $builder->getBindings());
    }

    public function testRelationshipExistsRejectsConstraintTimeoutBeforeEmbeddingTheConstraint(): void
    {
        $this->assertRelationshipConstraintTimeoutRejected(function (Builder $builder): void {
            $builder->whereHas('foo', function ($query): void {
                $query->where('active', true)->timeout(2);
            });
        });
    }

    public function testRelationshipCountRejectsConstraintTimeoutBeforeEmbeddingTheConstraint(): void
    {
        $this->assertRelationshipConstraintTimeoutRejected(function (Builder $builder): void {
            $builder->whereHas('foo', function ($query): void {
                $query->where('active', true)->timeout(2);
            }, '>=', 2);
        });
    }

    public function testWithCountAndConstraintsWithBindingInSelectSub(): void
    {
        $model = new ModelParentStub;

        $builder = $model->newQuery();
        $builder->withCount(['foo' => function ($q) use ($model) {
            $q->selectSub($model->newQuery()->where('bam', '=', 3)->selectRaw('count(0)'), 'bam_3_count');
        }]);

        $this->assertSame('select "model_parent_stubs".*, (select count(*) from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_count" from "model_parent_stubs"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testWithExistsAndConstraintsWithBindingInSelectSub(): void
    {
        $model = new ModelParentStub;

        $builder = $model->newQuery();
        $builder->withExists(['foo' => function ($q) use ($model) {
            $q->selectSub($model->newQuery()->where('bam', '=', 3)->selectRaw('count(0)'), 'bam_3_count');
        }]);

        $this->assertSame('select "model_parent_stubs".*, exists(select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") as "foo_exists" from "model_parent_stubs"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testHasNestedWithConstraints(): void
    {
        $model = new ModelParentStub;

        $builder = $model->whereHas('foo', function ($q) {
            $q->whereHas('bar', function ($q) {
                $q->where('baz', 'bam');
            });
        })->toSql();

        $result = $model->whereHas('foo.bar', function ($q) {
            $q->where('baz', 'bam');
        })->toSql();

        $this->assertEquals($builder, $result);
    }

    public function testHasNested(): void
    {
        $model = new ModelParentStub;

        $builder = $model->whereHas('foo', function ($q) {
            $q->has('bar');
        });

        $result = $model->has('foo.bar')->toSql();

        $this->assertEquals($builder->toSql(), $result);
    }

    #[DataProvider('nestedRelationshipCountProvider')]
    public function testHasNestedWithMorphTo(ExpressionContract|int $count): void
    {
        $model = new ModelParentStub;
        $connection = $this->mockConnectionForModel($model, '');

        $morphToKey = $model->morph()->getMorphType();

        $connection->expects('select')->returns([
            [$morphToKey => ModelFarRelatedStub::class],
            [$morphToKey => ModelOtherFarRelatedStub::class],
        ]);

        $builder = $model->orWhereHasMorph('morph', [ModelFarRelatedStub::class], function ($q) use ($count) {
            $q->has('baz', '>=', $count);
        })->orWhereHasMorph('morph', [ModelOtherFarRelatedStub::class], function ($q) use ($count) {
            $q->has('baz', '>=', $count);
        });

        $results = $model->has('morph.baz', '>=', $count)->toSql();

        // Normalize the extra parentheses around the wildcard's grouped morph types.

        $builderSql = $builder->toSql();
        $builderSql = str_replace(')))) or ((', '))) or (', $builderSql);

        $this->assertSame($builderSql, $results);
    }

    #[DataProvider('nestedRelationshipCountProvider')]
    public function testHasNestedWithMorphToAndMultipleSubRelations(ExpressionContract|int $count): void
    {
        $model = new ModelParentStub;
        $connection = $this->mockConnectionForModel($model, '');

        $morphToKey = $model->morph()->getMorphType();

        $connection->expects('select')->returns([
            [$morphToKey => ModelFarRelatedStub::class],
            [$morphToKey => ModelOtherFarRelatedStub::class],
        ]);

        $builder = $model->orWhereHasMorph('morph', [ModelFarRelatedStub::class], function ($q) use ($count) {
            $q->has('baz.bam', '>=', $count);
        })->orWhereHasMorph('morph', [ModelOtherFarRelatedStub::class], function ($q) use ($count) {
            $q->has('baz.bam', '>=', $count);
        });

        $results = $model->has('morph.baz.bam', '>=', $count)->toSql();

        // Normalize the extra parentheses around the wildcard's grouped morph types.

        $builderSql = $builder->toSql();
        $builderSql = str_replace(')))) or ((', '))) or (', $builderSql);

        $this->assertSame($builderSql, $results);
    }

    /**
     * Provide counts that must survive each polymorphic branch.
     */
    public static function nestedRelationshipCountProvider(): array
    {
        return [
            'default count' => [1],
            'integer count' => [2],
            'expression count' => [new Expression('2')],
        ];
    }

    public function testHasNestedWithMorphToAfterFirstRelation(): void
    {
        ModelCloseRelatedStub::resolveRelationUsing('morph', static fn (ModelCloseRelatedStub $model) => $model->morphTo('morph'));

        $model = new ModelParentStub;
        $connection = $this->mockConnectionForModel($model, '');
        $connection->expects('select')->returns([
            ['morph_type' => ModelFarRelatedStub::class],
            ['morph_type' => ModelOtherFarRelatedStub::class],
        ]);

        $expected = $model->whereHas('foo', static function (Builder $query): void {
            $query->whereHasMorph('morph', [ModelFarRelatedStub::class, ModelOtherFarRelatedStub::class], static function (Builder $query): void {
                $query->has('baz');
            });
        });
        $actual = $model->whereHas('foo.morph.baz');

        $this->assertSame($expected->toSql(), $actual->toSql());
        $this->assertSame([ModelFarRelatedStub::class, ModelOtherFarRelatedStub::class], $actual->getBindings());
    }

    public function testHasWithCustomCountExpression(): void
    {
        $count = Double::for(ExpressionContract::class)->strict();
        $count->allows('getValue')->returns('model_parent_stubs.required_count');

        $query = (new ModelParentStub)->whereHas('foo', static function (Builder $query): void {
            $query->where('active', true);
        }, '>=', $count);

        $this->assertSame('select * from "model_parent_stubs" where (select count(*) from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("active" = ?)) >= model_parent_stubs.required_count', $query->toSql());
        $this->assertSame([true], $query->getBindings());
    }

    public function testOrHasNested(): void
    {
        $model = new ModelParentStub;

        $builder = $model->whereHas('foo', function ($q) {
            $q->has('bar');
        })->orWhereHas('foo', function ($q) {
            $q->has('baz');
        });

        $result = $model->has('foo.bar')->orHas('foo.baz')->toSql();

        $this->assertEquals($builder->toSql(), $result);
    }

    public function testSelfHasNested(): void
    {
        $model = new ModelSelfRelatedStub;

        $nestedSql = $model->whereHas('parentFoo', function ($q) {
            $q->has('childFoo');
        })->toSql();

        $dotSql = $model->has('parentFoo.childFoo')->toSql();

        // alias has a dynamic hash, so replace with a static string for comparison
        $alias = 'self_alias_hash';
        $aliasRegex = '/\b(hypervel_reserved_\d+)(\b|$)/i';

        $nestedSql = preg_replace($aliasRegex, $alias, $nestedSql);
        $dotSql = preg_replace($aliasRegex, $alias, $dotSql);

        $this->assertEquals($nestedSql, $dotSql);
    }

    public function testSelfHasNestedUsesAlias(): void
    {
        $model = new ModelSelfRelatedStub;

        $sql = $model->has('parentFoo.childFoo')->toSql();

        // alias has a dynamic hash, so replace with a static string for comparison
        $alias = 'self_alias_hash';
        $aliasRegex = '/\b(hypervel_reserved_\d+)(\b|$)/i';

        $sql = preg_replace($aliasRegex, $alias, $sql);

        $this->assertStringContainsString('"self_alias_hash"."id" = "self_related_stubs"."parent_id"', $sql);
    }

    public function testDoesntHave(): void
    {
        $model = new ModelParentStub;

        $builder = $model->doesntHave('foo');

        $this->assertSame('select * from "model_parent_stubs" where not exists (select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id")', $builder->toSql());
    }

    public function testDoesntHaveNested(): void
    {
        $model = new ModelParentStub;

        $builder = $model->doesntHave('foo.bar');

        $this->assertSame('select * from "model_parent_stubs" where not exists (select * from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and (exists (select * from "model_far_related_stubs" where "model_close_related_stubs"."id" = "model_far_related_stubs"."model_close_related_stub_id")))', $builder->toSql());
    }

    public function testOrDoesntHave(): void
    {
        $model = new ModelParentStub;

        $builder = $model->where('bar', 'baz')->orDoesntHave('foo');

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or not exists (select * from "model_close_related_stubs" where "model_parent_stubs"."foo_id" = "model_close_related_stubs"."id")', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());
    }

    public function testWhereDoesntHave(): void
    {
        $model = new ModelParentStub;

        $builder = $model->whereDoesntHave('foo', function ($query) {
            $query->where('bar', 'baz');
        });

        $this->assertSame('select * from "model_parent_stubs" where not exists (select * from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("bar" = ?))', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());
    }

    public function testOrWhereDoesntHave(): void
    {
        $model = new ModelParentStub;

        $builder = $model->where('bar', 'baz')->orWhereDoesntHave('foo', function ($query) {
            $query->where('qux', 'quux');
        });

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or not exists (select * from "model_close_related_stubs" where ("model_parent_stubs"."foo_id" = "model_close_related_stubs"."id") and ("qux" = ?))', $builder->toSql());
        $this->assertEquals(['baz', 'quux'], $builder->getBindings());
    }

    public function testWhereMorphedTo(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->whereMorphedTo('morph', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereMorphedToWithCustomOwnerKey(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;
        $relatedModel->uuid = 'related-uuid';

        $builder = $model->whereMorphedTo('morphWithOwnerKey', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$relatedModel->getMorphClass(), 'related-uuid'], $builder->getBindings());
    }

    public function testWhereMorphedToCollectionWithCustomOwnerKey(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;
        $firstRelatedModel->uuid = 'first-uuid';

        $secondRelatedModel = new ModelCloseRelatedStub;
        $secondRelatedModel->id = 2;
        $secondRelatedModel->uuid = 'second-uuid';

        $builder = $model->whereMorphedTo('morphWithOwnerKey', new Collection([$firstRelatedModel, $secondRelatedModel]));

        $this->assertSame('select * from "model_parent_stubs" where (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?, ?)))', $builder->toSql());
        $this->assertEquals([$firstRelatedModel->getMorphClass(), 'first-uuid', 'second-uuid'], $builder->getBindings());
    }

    public function testWhereMorphedToCollection(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelCloseRelatedStub;
        $secondRelatedModel->id = 2;

        $builder = $model->whereMorphedTo('morph', new Collection([$firstRelatedModel, $secondRelatedModel]));

        $this->assertSame('select * from "model_parent_stubs" where (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?, ?)))', $builder->toSql());
        $this->assertEquals([$firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $secondRelatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereMorphedToCollectionWithNumericMorphAlias(): void
    {
        Relation::morphMap(['1' => ModelCloseRelatedStub::class]);

        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 5;

        $builder = $model->whereMorphedTo('morph', new Collection([$relatedModel]));

        $this->assertSame(['1', 5], $builder->getBindings());
    }

    public function testWhereMorphedToCollectionWithDifferentModels(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelFarRelatedStub;
        $secondRelatedModel->id = 2;

        $thirdRelatedModel = new ModelCloseRelatedStub;
        $thirdRelatedModel->id = 3;

        $builder = $model->whereMorphedTo('morph', [$firstRelatedModel, $secondRelatedModel, $thirdRelatedModel]);

        $this->assertSame('select * from "model_parent_stubs" where (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?, ?)) or ("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $thirdRelatedModel->getKey(), $secondRelatedModel->getMorphClass(), $secondRelatedModel->id], $builder->getBindings());
    }

    public function testWhereMorphedToNull(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->whereMorphedTo('morph', null);
        $this->assertSame('select * from "model_parent_stubs" where "model_parent_stubs"."morph_type" is null', $builder->toSql());
    }

    public function testWhereNotMorphedToNull(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->whereNotMorphedTo('morph', null);

        $this->assertSame('select * from "model_parent_stubs" where "model_parent_stubs"."morph_type" is not null', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testWhereNotMorphedTo(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->whereNotMorphedTo('morph', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereNotMorphedToWithCustomOwnerKey(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;
        $relatedModel->uuid = 'related-uuid';

        $builder = $model->whereNotMorphedTo('morphWithOwnerKey', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$relatedModel->getMorphClass(), 'related-uuid'], $builder->getBindings());
    }

    public function testWhereNotMorphedToCollection(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelCloseRelatedStub;
        $secondRelatedModel->id = 2;

        $builder = $model->whereNotMorphedTo('morph', new Collection([$firstRelatedModel, $secondRelatedModel]));

        $this->assertSame('select * from "model_parent_stubs" where not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?, ?)))', $builder->toSql());
        $this->assertEquals([$firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $secondRelatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereNotMorphedToCollectionWithDifferentModels(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelFarRelatedStub;
        $secondRelatedModel->id = 2;

        $thirdRelatedModel = new ModelCloseRelatedStub;
        $thirdRelatedModel->id = 3;

        $builder = $model->whereNotMorphedTo('morph', [$firstRelatedModel, $secondRelatedModel, $thirdRelatedModel]);

        $this->assertSame('select * from "model_parent_stubs" where not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?, ?)) or ("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $thirdRelatedModel->getKey(), $secondRelatedModel->getMorphClass(), $secondRelatedModel->id], $builder->getBindings());
    }

    public function testOrWhereMorphedTo(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->where('bar', 'baz')->orWhereMorphedTo('morph', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals(['baz', $relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testOrWhereMorphedToCollection(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelCloseRelatedStub;
        $secondRelatedModel->id = 2;

        $builder = $model->where('bar', 'baz')->orWhereMorphedTo('morph', new Collection([$firstRelatedModel, $secondRelatedModel]));

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?, ?)))', $builder->toSql());
        $this->assertEquals(['baz', $firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $secondRelatedModel->getKey()], $builder->getBindings());
    }

    public function testOrWhereMorphedToCollectionWithDifferentModels(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelFarRelatedStub;
        $secondRelatedModel->id = 2;

        $thirdRelatedModel = new ModelCloseRelatedStub;
        $thirdRelatedModel->id = 3;

        $builder = $model->where('bar', 'baz')->orWhereMorphedTo('morph', [$firstRelatedModel, $secondRelatedModel, $thirdRelatedModel]);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or (("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?, ?)) or ("model_parent_stubs"."morph_type" = ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals(['baz', $firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $thirdRelatedModel->getKey(), $secondRelatedModel->getMorphClass(), $secondRelatedModel->id], $builder->getBindings());
    }

    public function testOrWhereMorphedToNull(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->where('bar', 'baz')->orWhereMorphedTo('morph', null);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or "model_parent_stubs"."morph_type" is null', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());
    }

    public function testOrWhereNotMorphedTo(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->where('bar', 'baz')->orWhereNotMorphedTo('morph', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals(['baz', $relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testOrWhereNotMorphedToCollection(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelCloseRelatedStub;
        $secondRelatedModel->id = 2;

        $builder = $model->where('bar', 'baz')->orWhereNotMorphedTo('morph', new Collection([$firstRelatedModel, $secondRelatedModel]));

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?, ?)))', $builder->toSql());
        $this->assertEquals(['baz', $firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $secondRelatedModel->getKey()], $builder->getBindings());
    }

    public function testOrWhereNotMorphedToCollectionWithDifferentModels(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $firstRelatedModel = new ModelCloseRelatedStub;
        $firstRelatedModel->id = 1;

        $secondRelatedModel = new ModelFarRelatedStub;
        $secondRelatedModel->id = 2;

        $thirdRelatedModel = new ModelCloseRelatedStub;
        $thirdRelatedModel->id = 3;

        $builder = $model->where('bar', 'baz')->orWhereNotMorphedTo('morph', [$firstRelatedModel, $secondRelatedModel, $thirdRelatedModel]);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?, ?)) or ("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals(['baz', $firstRelatedModel->getMorphClass(), $firstRelatedModel->getKey(), $thirdRelatedModel->getKey(), $secondRelatedModel->getMorphClass(), $secondRelatedModel->id], $builder->getBindings());
    }

    public function testWhereMorphedToClass(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->whereMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from "model_parent_stubs" where "model_parent_stubs"."morph_type" = ?', $builder->toSql());
        $this->assertEquals([ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testWhereNotMorphedToClass(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->whereNotMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from "model_parent_stubs" where not ("model_parent_stubs"."morph_type" is not distinct from ?)', $builder->toSql());
        $this->assertEquals([ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testOrWhereMorphedToClass(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->where('bar', 'baz')->orWhereMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or "model_parent_stubs"."morph_type" = ?', $builder->toSql());
        $this->assertEquals(['baz', ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testOrWhereNotMorphedToClass(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        $builder = $model->where('bar', 'baz')->orWhereNotMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from "model_parent_stubs" where "bar" = ? or not ("model_parent_stubs"."morph_type" is not distinct from ?)', $builder->toSql());
        $this->assertEquals(['baz', ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testWhereNotMorphedToWithSQLite(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, 'SQLite');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->whereNotMorphedTo('morph', $relatedModel);

        $this->assertStringNotContainsString('<=>', $builder->toSql());
        $this->assertSame('select * from "model_parent_stubs" where not (("model_parent_stubs"."morph_type" is ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertEquals([$relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereNotMorphedToClassWithSQLite(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, 'SQLite');

        $builder = $model->whereNotMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertStringNotContainsString('<=>', $builder->toSql());
        $this->assertSame('select * from "model_parent_stubs" where not ("model_parent_stubs"."morph_type" is ?)', $builder->toSql());
        $this->assertEquals([ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testWhereNotMorphedToWithMySQL(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, 'MySql');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->whereNotMorphedTo('morph', $relatedModel);

        $this->assertSame('select * from `model_parent_stubs` where not ((`model_parent_stubs`.`morph_type` <=> ? and `model_parent_stubs`.`morph_id` in (?)))', $builder->toSql());
        $this->assertSame([$relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereNotMorphedToClassWithMySQL(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, 'MySql');

        $builder = $model->whereNotMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from `model_parent_stubs` where not (`model_parent_stubs`.`morph_type` <=> ?)', $builder->toSql());
        $this->assertSame([ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testWhereNotMorphedToWithPostgres(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, 'Postgres');

        $relatedModel = new ModelCloseRelatedStub;
        $relatedModel->id = 1;

        $builder = $model->whereNotMorphedTo('morph', $relatedModel);

        $this->assertSame('select * from "model_parent_stubs" where not (("model_parent_stubs"."morph_type" is not distinct from ? and "model_parent_stubs"."morph_id" in (?)))', $builder->toSql());
        $this->assertSame([$relatedModel->getMorphClass(), $relatedModel->getKey()], $builder->getBindings());
    }

    public function testWhereNotMorphedToClassWithPostgres(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, 'Postgres');

        $builder = $model->whereNotMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from "model_parent_stubs" where not ("model_parent_stubs"."morph_type" is not distinct from ?)', $builder->toSql());
        $this->assertSame([ModelCloseRelatedStub::class], $builder->getBindings());
    }

    public function testWhereMorphedToAlias(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        Relation::enforceMorphMap([
            'alias' => ModelCloseRelatedStub::class,
        ]);

        $builder = $model->whereMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame('select * from "model_parent_stubs" where "model_parent_stubs"."morph_type" = ?', $builder->toSql());
        $this->assertSame(['alias'], $builder->getBindings());
    }

    public function testWhereMorphedToAcceptsStoredAliasesWhenMorphMapIsRequired(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        Relation::enforceMorphMap([
            ModelCloseRelatedStub::class => ModelFarRelatedStub::class,
        ]);

        $classAliasBuilder = $model->whereMorphedTo('morph', ModelCloseRelatedStub::class);
        $plainAliasBuilder = $model->whereMorphedTo('morph', 'legacy-alias');

        $this->assertSame([ModelCloseRelatedStub::class], $classAliasBuilder->getBindings());
        $this->assertSame(['legacy-alias'], $plainAliasBuilder->getBindings());
    }

    public function testWhereMorphedToClassRequiresMorphMap(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        Relation::requireMorphMap();

        $this->expectException(ClassMorphViolationException::class);

        $model->whereMorphedTo('morph', ModelCloseRelatedStub::class);
    }

    public function testWhereMorphedToAbstractClassRequiresMorphMap(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        Relation::requireMorphMap();

        $this->expectException(ClassMorphViolationException::class);

        $model->whereMorphedTo('morph', AbstractModelRelatedStub::class);
    }

    public function testWhereNotMorphedToClassRequiresMorphMap(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        Relation::requireMorphMap();

        $this->expectException(ClassMorphViolationException::class);

        $model->whereNotMorphedTo('morph', ModelCloseRelatedStub::class);
    }

    public function testWhereMorphedToClassUsesIntegerAliasForBothPolarities(): void
    {
        $model = new ModelParentStub;
        $this->mockConnectionForModel($model, '');

        Relation::morphMap([
            0 => ModelCloseRelatedStub::class,
            2 => ModelFarRelatedStub::class,
        ]);

        $builder = $model->whereMorphedTo('morph', ModelCloseRelatedStub::class);
        $negativeBuilder = $model->whereNotMorphedTo('morph', ModelCloseRelatedStub::class);

        $this->assertSame(['0'], $builder->getBindings());
        $this->assertSame(['0'], $negativeBuilder->getBindings());
    }

    public function testWhereKeyMethodWithInt(): void
    {
        $model = $this->getMockModel();
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $int = 1;

        $model->expects('getKeyType')->returns('int');
        $builder->getQuery()->expects('where')->with($keyName, '=', $int, 'and');

        $builder->whereKey($int);
    }

    public function testWhereKeyMethodWithStringZero(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $int = 0;

        $builder->getQuery()->expects('where')->with($keyName, '=', (string) $int, 'and');

        $builder->whereKey($int);
    }

    public function testWhereKeyMethodWithStringNull(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('where')->with($keyName, '=', Argument::satisfies(function (mixed $argument): bool {
            return $argument === null;
        }), 'and');

        $builder->whereKey(null);
    }

    public function testWhereKeyMethodWithArrayAndCollection(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $this->assertSame('select * from "table" where "table"."id" in (1, 2, 3)', $model->newQuery()->whereKey([1, 2, 3])->toSql());
        $this->assertSame('select * from "table" where "table"."id" in (1, 2, 3)', $model->newQuery()->whereKey(new Collection([1, 2, 3]))->toSql());
    }

    public function testWhereKeyMethodWithClosure(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(function (BaseBuilder $query): void {
            $query->select('id')->from('users')->where('active', true);
        });

        $this->assertSame('select * from "table" where "table"."id" in (select "id" from "users" where "active" = ?)', $query->toSql());
        $this->assertEquals([true], $query->getBindings());
    }

    public function testWhereKeyMethodWithSubquery(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $subquery = $model->newQuery()->select('id')->where('active', true);
        $query = $model->newQuery()->whereKey($subquery);

        $this->assertSame('select * from "table" where "table"."id" in (select "id" from "table" where "active" = ?)', $query->toSql());
        $this->assertEquals([true], $query->getBindings());
    }

    public function testWhereKeyMethodWithModel(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('where')->with($keyName, '=', Argument::satisfies(function (mixed $argument): bool {
            return $argument === '1';
        }), 'and');

        $builder->whereKey(new class extends Model {
            protected array $attributes = ['id' => 1];
        });
    }

    public function testStringKeyFiltersAcceptEnumIdentifiers(): void
    {
        $builder = (new Builder($this->useInMemoryConnection()->query()))->setModel(new StubStringPrimaryKey);

        $builder->whereKey(BuilderTestBackedEnum::Bar)->whereKeyNot(BuilderTestUnitEnum::Baz);

        $this->assertSame(['bar', 'Baz'], $builder->getBindings());
    }

    public function testWhereKeyMethodWithBinaryParameter(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $binary = new BinaryParameter("\0binary-key");

        $builder->getQuery()->expects('where')->with($model->getQualifiedKeyName(), '=', Argument::same($binary), 'and');

        $builder->whereKey($binary);
    }

    public function testWhereKeyMethodKeepsStringableCoercion(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $identifier = new class implements Stringable {
            public function __toString(): string
            {
                return 'stringable-key';
            }
        };

        $builder->getQuery()->expects('where')->with($model->getQualifiedKeyName(), '=', 'stringable-key', 'and');

        $builder->whereKey($identifier);
    }

    public function testWhereKeyNotMethodWithStringZero(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $int = 0;

        $builder->getQuery()->expects('where')->with($keyName, '!=', (string) $int, 'and');

        $builder->whereKeyNot($int);
    }

    public function testWhereKeyNotMethodWithStringNull(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('where')->with($keyName, '!=', Argument::satisfies(function (mixed $argument): bool {
            return $argument === null;
        }), 'and');

        $builder->whereKeyNot(null);
    }

    public function testWhereKeyNotMethodWithInt(): void
    {
        $model = $this->getMockModel();
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $int = 1;

        $model->expects('getKeyType')->returns('int');
        $builder->getQuery()->expects('where')->with($keyName, '!=', $int, 'and');

        $builder->whereKeyNot($int);
    }

    public function testWhereKeyNotMethodWithArrayAndCollection(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $this->assertSame('select * from "table" where "table"."id" not in (1, 2, 3)', $model->newQuery()->whereKeyNot([1, 2, 3])->toSql());
        $this->assertSame('select * from "table" where "table"."id" not in (1, 2, 3)', $model->newQuery()->whereKeyNot(new Collection([1, 2, 3]))->toSql());
    }

    public function testWhereKeyNotMethodWithSubquery(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $subquery = $model->newQuery()->select('id')->where('active', true);
        $query = $model->newQuery()->whereKeyNot($subquery);

        $this->assertSame('select * from "table" where "table"."id" not in (select "id" from "table" where "active" = ?)', $query->toSql());
        $this->assertEquals([true], $query->getBindings());
    }

    public function testWhereKeyNotMethodWithModel(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('where')->with($keyName, '!=', Argument::satisfies(function (mixed $argument): bool {
            return $argument === '1';
        }), 'and');

        $builder->whereKeyNot(new class extends Model {
            protected array $attributes = ['id' => 1];
        });
    }

    public function testWhereKeyNotMethodWithBinaryParameter(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $binary = new BinaryParameter("\0binary-key");

        $builder->getQuery()->expects('where')->with($model->getQualifiedKeyName(), '!=', Argument::same($binary), 'and');

        $builder->whereKeyNot($binary);
    }

    public function testWhereKeyNotMethodKeepsStringableCoercion(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $identifier = new class implements Stringable {
            public function __toString(): string
            {
                return 'stringable-key';
            }
        };

        $builder->getQuery()->expects('where')->with($model->getQualifiedKeyName(), '!=', 'stringable-key', 'and');

        $builder->whereKeyNot($identifier);
    }

    public function testOrWhereKeyMethodWithInt(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKey(2);

        $this->assertSame('select * from "table" where "table"."id" = ? or "table"."id" = ?', $query->toSql());
        $this->assertEquals([1, 2], $query->getBindings());
    }

    public function testOrWhereKeyMethodWithArray(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKey([2, 3]);

        $this->assertSame('select * from "table" where "table"."id" = ? or "table"."id" in (2, 3)', $query->toSql());
        $this->assertEquals([1], $query->getBindings());
    }

    public function testOrWhereKeyMethodWithCollection(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKey(new Collection([2, 3]));

        $this->assertSame('select * from "table" where "table"."id" = ? or "table"."id" in (2, 3)', $query->toSql());
        $this->assertEquals([1], $query->getBindings());
    }

    public function testOrWhereKeyNotMethodWithInt(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKeyNot(2);

        $this->assertSame('select * from "table" where "table"."id" = ? or "table"."id" != ?', $query->toSql());
        $this->assertEquals([1, 2], $query->getBindings());
    }

    public function testOrWhereKeyNotMethodWithArray(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKeyNot([2, 3]);

        $this->assertSame('select * from "table" where "table"."id" = ? or "table"."id" not in (2, 3)', $query->toSql());
        $this->assertEquals([1], $query->getBindings());
    }

    public function testOrWhereKeyNotMethodWithCollection(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKeyNot(new Collection([2, 3]));

        $this->assertSame('select * from "table" where "table"."id" = ? or "table"."id" not in (2, 3)', $query->toSql());
        $this->assertEquals([1], $query->getBindings());
    }

    public function testOrWhereKeyMethodsHonorWhereKeyOverrides(): void
    {
        $model = new WhereKeyOverrideStub;
        $this->mockConnectionForModel($model, 'SQLite');

        $query = $model->newQuery()->whereKey(1)->orWhereKey(2)->orWhereKeyNot(3);

        $this->assertSame('select * from "table" where ("tenant_id" = ? and "local_id" = ?) or ("tenant_id" = ? and "local_id" = ?) or not ("tenant_id" = ? and "local_id" = ?)', $query->toSql());
        $this->assertEquals([1, 1, 2, 2, 3, 3], $query->getBindings());
    }

    public function testExceptMethodWithModel(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('where')->with($keyName, '!=', Argument::satisfies(function (mixed $argument): bool {
            return $argument === '1';
        }), 'and');

        $builder->except(new class extends Model {
            protected array $attributes = ['id' => 1];
        });
    }

    public function testExceptMethodWithCollectionOfModel(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('whereIn')->with($keyName, Argument::satisfies(function (mixed $argument): bool {
            return $argument === ['1', '2'];
        }), 'and', true);

        $models = new Collection([
            new class extends Model {
                protected array $attributes = ['id' => 1];
            },
            new class extends Model {
                protected array $attributes = ['id' => 2];
            },
        ]);

        $builder->except($models);
    }

    public function testExceptMethodWithArrayOfModel(): void
    {
        $model = new StubStringPrimaryKey;
        $builder = $this->getBuilder()->setModel($model);
        $keyName = $model->getQualifiedKeyName();

        $builder->getQuery()->expects('whereIn')->with($keyName, Argument::satisfies(function (mixed $argument): bool {
            return $argument === ['1', '2'];
        }), 'and', true);

        $models = [
            new class extends Model {
                protected array $attributes = ['id' => 1];
            },
            new class extends Model {
                protected array $attributes = ['id' => 2];
            },
        ];

        $builder->except($models);
    }

    public function testWhereIn(): void
    {
        $model = new NestedStub;
        $this->mockConnectionForModel($model, '');
        $query = $model->newQuery()->withoutGlobalScopes()->whereIn('foo', $model->newQuery()->select('id'));
        $expected = 'select * from "table" where "foo" in (select "id" from "table" where ("table"."deleted_at" is null))';
        $this->assertEquals($expected, $query->toSql());
    }

    public function testLatestWithoutColumnWithCreatedAt(): void
    {
        $model = $this->getMockModel();
        $model->expects('getCreatedAtColumn')->returns('foo');
        $builder = $this->getBuilder()->setModel($model);

        $builder->getQuery()->expects('latest')->with('foo');

        $builder->latest();
    }

    public function testLatestWithoutColumnWithoutCreatedAt(): void
    {
        $model = $this->getMockModel();
        $model->expects('getCreatedAtColumn')->returns(null);
        $builder = $this->getBuilder()->setModel($model);

        $builder->getQuery()->expects('latest')->with('created_at');

        $builder->latest();
    }

    public function testLatestWithColumn(): void
    {
        $model = $this->getMockModel();
        $builder = $this->getBuilder()->setModel($model);

        $builder->getQuery()->expects('latest')->with('foo');

        $builder->latest('foo');
    }

    public function testLatestAndOldestAcceptQueryableSubqueries(): void
    {
        $model = new ModelParentStub;
        $model->foo_id = 7;
        $this->mockConnectionForModel($model, 'SQLite');

        $latest = $model->newQuery()->latest($model->foo());

        $this->assertSame(
            'select * from "model_parent_stubs" order by (select * from "model_close_related_stubs" where "model_close_related_stubs"."id" = ?) desc',
            $latest->toSql()
        );
        $this->assertSame([7], $latest->getBindings());

        $subquery = $model->foo()->getRelated()->newQuery()
            ->select('score')
            ->where('active', true);
        $oldest = $model->newQuery()->oldest($subquery);

        $this->assertSame(
            'select * from "model_parent_stubs" order by (select "score" from "model_close_related_stubs" where "active" = ?) asc',
            $oldest->toSql()
        );
        $this->assertSame([true], $oldest->getBindings());
    }

    public function testOldestWithoutColumnWithCreatedAt(): void
    {
        $model = $this->getMockModel();
        $model->expects('getCreatedAtColumn')->returns('foo');
        $builder = $this->getBuilder()->setModel($model);

        $builder->getQuery()->expects('oldest')->with('foo');

        $builder->oldest();
    }

    public function testOldestWithoutColumnWithoutCreatedAt(): void
    {
        $model = $this->getMockModel();
        $model->expects('getCreatedAtColumn')->returns(null);
        $builder = $this->getBuilder()->setModel($model);

        $builder->getQuery()->expects('oldest')->with('created_at');

        $builder->oldest();
    }

    public function testOldestWithColumn(): void
    {
        $model = $this->getMockModel();
        $builder = $this->getBuilder()->setModel($model);

        $builder->getQuery()->expects('oldest')->with('foo');

        $builder->oldest('foo');
    }

    public function testUpdate(): void
    {
        CarbonImmutable::setTestNow($now = '2017-10-10 10:10:10');

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" set "foo" = ?, "table"."updated_at" = ?', ['bar', $now])->returns(1);

        $result = $builder->update(['foo' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateWithTimestampValue(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getTablePrefix')->times(2)->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" set "foo" = ?, "table"."updated_at" = ?', ['bar', null])->returns(1);

        $result = $builder->update(['foo' => 'bar', 'updated_at' => null]);
        $this->assertEquals(1, $result);
    }

    public function testUpdateWithQualifiedTimestampValue(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" set "table"."foo" = ?, "table"."updated_at" = ?', ['bar', null])->returns(1);

        $result = $builder->update(['table.foo' => 'bar', 'table.updated_at' => null]);
        $this->assertEquals(1, $result);
    }

    public function testUpdateDoesNotReadTheTimestampFromAnArrayValueNamedAfterTheTable(): void
    {
        CarbonImmutable::setTestNow($now = '2017-10-10 10:10:10');

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" set "table" = ?, "table"."updated_at" = ?', ['nested', $now])->returns(1);

        $this->assertSame(1, $builder->update(['table' => ['updated_at' => 'nested']]));
    }

    public function testUpdateWithoutTimestamp(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new StubWithoutTimestamp;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" set "foo" = ?', ['bar'])->returns(1);

        $result = $builder->update(['foo' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateWithAlias(): void
    {
        CarbonImmutable::setTestNow($now = '2017-10-10 10:10:10');

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" as "alias" set "foo" = ?, "alias"."updated_at" = ?', ['bar', $now])->returns(1);

        $result = $builder->from('table as alias')->update(['foo' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateWithAliasWithQualifiedTimestampValue(): void
    {
        CarbonImmutable::setTestNow($now = '2017-10-10 10:10:10');

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder->setModel($model);
        $builder->getConnection()->expects('update')
            ->with('update "table" as "alias" set "foo" = ?, "alias"."updated_at" = ?', ['bar', null])->returns(1);

        $result = $builder->from('table as alias')->update(['foo' => 'bar', 'alias.updated_at' => null]);
        $this->assertEquals(1, $result);
    }

    public function testUpdateWithAnExplicitRawSourceAliasAndPrefix(): void
    {
        CarbonImmutable::setTestNow('2017-10-10 10:10:10');

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('prefix_');
        $query = new BaseBuilder($connection, new MySqlGrammar($connection), Double::for(Processor::class)->strict());
        $builder = (new Builder($query))->setModel(new class extends Stub {
            protected ?string $dateFormat = 'Y-m-d H:i:s';
        });
        $connection->expects('update')->with(
            'update `prefix_table` as `prefix_target` inner join `prefix_profiles` on `prefix_profiles`.`user_id` = `prefix_target`.`id` set `prefix_target`.`name` = ?, `prefix_target`.`updated_at` = ?',
            ['new', '2017-10-10 10:10:10'],
        )->returns(1);

        $builder->from(new Expression('`prefix_table`'), 'target')
            ->join('profiles', 'profiles.user_id', '=', 'target.id');

        $this->assertSame(1, $builder->update(['target.name' => 'new']));
        $this->assertSame('target', $builder->getFromAlias());
    }

    public function testUpdateOrInsertReturnsTheQueryResult(): void
    {
        $builder = $this->getBuilder();
        $builder->getQuery()->expects('updateOrInsert')
            ->with(['email' => 'user@example.com'], ['name' => 'Taylor'])->returns(false);

        $this->assertFalse($builder->updateOrInsert(['email' => 'user@example.com'], ['name' => 'Taylor']));
    }

    public function testUpdateOrInsertAppliesGlobalScopes(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $connection->statement('create table items (id integer primary key, email text, name text, active integer)');
        $connection->table('items')->insert(['email' => 'user@example.com', 'name' => 'old', 'active' => 0]);
        $builder = (new Builder($connection->query()))->setModel((new Stub)->setTable('items'));
        $builder->withGlobalScope('active', fn (Builder $query): Builder => $query->where('active', 1));

        $this->assertTrue($builder->updateOrInsert(['email' => 'user@example.com'], ['name' => 'new', 'active' => 1]));
        $this->assertSame(['old', 'new'], $connection->table('items')->orderBy('id')->pluck('name')->all());
    }

    #[DataProvider('updateFromTimestamps')]
    public function testUpdateFromAppliesScopesAndModelTimestamps(bool $timestamps, array $values, string $sql, array $bindings): void
    {
        CarbonImmutable::setTestNow('2017-10-10 10:10:10');
        $model = new Stub;
        $model->timestamps = $timestamps;
        $connection = $this->mockConnectionForModel($model, 'Postgres');
        $connection->expects('update')->with($sql, $bindings)->returns(2);

        $builder = $model->newQuery()
            ->withGlobalScope('active', fn (Builder $query): Builder => $query->where('table.active', 1))
            ->join('profiles', 'profiles.user_id', '=', 'table.id');

        $this->assertSame(2, $builder->updateFrom($values));
    }

    /**
     * Provide timestamp configurations for PostgreSQL model updates.
     */
    public static function updateFromTimestamps(): array
    {
        return [
            'automatic timestamp' => [
                true,
                ['name' => 'new'],
                'update "table" set "name" = ?, "updated_at" = ? from "profiles" where ("table"."active" = ?) and "profiles"."user_id" = "table"."id"',
                ['new', '2017-10-10 10:10:10', 1],
            ],
            'explicit timestamp' => [
                true,
                ['name' => 'new', 'updated_at' => null],
                'update "table" set "name" = ?, "updated_at" = ? from "profiles" where ("table"."active" = ?) and "profiles"."user_id" = "table"."id"',
                ['new', null, 1],
            ],
            'timestamps disabled' => [
                false,
                ['name' => 'new'],
                'update "table" set "name" = ? from "profiles" where ("table"."active" = ?) and "profiles"."user_id" = "table"."id"',
                ['new', 1],
            ],
        ];
    }

    #[DataProvider('rawSourceUpdateValues')]
    public function testUpdateFromWithAnOpaqueRawSourcePreservesSuppliedValues(array $values, string $columns, array $bindings): void
    {
        $model = new Stub;
        $connection = $this->mockConnectionForModel($model, 'Postgres');
        $connection->expects('update')->with(
            'update "table" as "target" set ' . $columns . ' from "profiles" where "profiles"."user_id" = "target"."id"',
            $bindings,
        )->returns(1);

        $builder = $model->newQuery()->fromRaw('"table" as "target"')
            ->join('profiles', 'profiles.user_id', '=', 'target.id');

        $this->assertSame(1, $builder->updateFrom($values));
    }

    /**
     * Provide writes with caller-owned timestamps for opaque raw sources.
     */
    public static function rawSourceUpdateValues(): array
    {
        return [
            'no automatic timestamp' => [['name' => 'new'], '"name" = ?', ['new']],
            'explicit qualified timestamp' => [['name' => 'new', 'target.updated_at' => null], '"name" = ?, "updated_at" = ?', ['new', null]],
        ];
    }

    public function testGetColumnsReturnsTheQueryColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->getQuery()->expects('getColumns')->returns(['name']);

        $this->assertSame(['name'], $builder->getColumns());
    }

    public function testGetProcessorReturnsTheQueryProcessor(): void
    {
        $builder = $this->getBuilder();
        $processor = new Processor;
        $builder->getQuery()->expects('getProcessor')->returns($processor);

        $this->assertSame($processor, $builder->getProcessor());
    }

    public function testUpsert(): void
    {
        CarbonImmutable::setTestNow($now = '2017-10-10 10:10:10');

        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table')->returns($query);
        $query->from = 'foo_table';

        $builder = new Builder($query);
        $model = new StubStringPrimaryKey;
        $builder->setModel($model);

        $query->expects('upsert')
            ->with([
                ['updated_at' => $now, 'created_at' => $now, 'email' => 'foo', 'name' => 'bar'],
                ['updated_at' => $now, 'created_at' => $now, 'name' => 'bar2', 'email' => 'foo2'],
                ['updated_at' => null, 'created_at' => '2016-01-01 00:00:00', 'email' => 'foo3', 'name' => 'bar3'],
            ], ['email'], ['email', 'name', 'updated_at'])->returns(3);

        $result = $builder->upsert([
            ['email' => 'foo', 'name' => 'bar'],
            ['name' => 'bar2', 'email' => 'foo2'],
            ['email' => 'foo3', 'name' => 'bar3', 'created_at' => '2016-01-01 00:00:00', 'updated_at' => null],
        ], ['email']);

        $this->assertEquals(3, $result);
    }

    #[DataProvider('upsertUpdateColumnsProvider')]
    public function testUpsertAddsUpdatedAtUnlessTheUpdateAlreadySetsIt(array $update, array $expected): void
    {
        CarbonImmutable::setTestNow($now = '2017-10-10 10:10:10');

        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table')->returns($query);
        $query->from = 'foo_table';

        $builder = new Builder($query);
        $builder->setModel(new StubStringPrimaryKey);

        $query->expects('upsert')
            ->with([['updated_at' => $now, 'created_at' => $now, 'email' => 'foo']], ['email'], $expected)
            ->returns(1);

        $this->assertSame(1, $builder->upsert([['email' => 'foo']], ['email'], $update));
    }

    /**
     * Provide upsert update columns and the columns the query should update.
     */
    public static function upsertUpdateColumnsProvider(): array
    {
        return [
            'boolean value' => [['active' => true], ['active' => true, 'updated_at']],
            'column name as a value' => [['last_changed_column' => 'updated_at'], ['last_changed_column' => 'updated_at', 'updated_at']],
            'loosely matching keyed values' => [['active' => true, 'name' => 'updated_at'], ['active' => true, 'name' => 'updated_at', 'updated_at']],
            'explicit timestamp value' => [['updated_at' => '2020-01-01 00:00:00'], ['updated_at' => '2020-01-01 00:00:00']],
            'mixed list and explicit timestamp value' => [['name', 'updated_at' => '2020-01-01 00:00:00'], ['name', 'updated_at' => '2020-01-01 00:00:00']],
            'listed timestamp column' => [['email', 'updated_at'], ['email', 'updated_at']],
        ];
    }

    public function testTouch(): void
    {
        CarbonImmutable::setTestNow('2017-10-10 10:10:10.123456');

        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table')->returns($query);
        $query->from = 'foo_table';

        $builder = new Builder($query);
        $builder->setModel(new class extends StubStringPrimaryKey {
            protected ?string $dateFormat = 'Y-m-d H:i:s.u';
        });

        $query->expects('update')->with(['updated_at' => '2017-10-10 10:10:10.123456'])->returns(2);

        $this->assertSame(0, StubStringPrimaryKey::withoutTimestamps($builder->touch(...)));
        $this->assertSame(2, $builder->touch());
    }

    public function testTouchWithCustomColumn(): void
    {
        CarbonImmutable::setTestNow('2017-10-10 10:10:10');

        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table')->returns($query);
        $query->from = 'foo_table';

        $builder = new Builder($query);
        $model = new StubStringPrimaryKey;
        $builder->setModel($model);

        $model->timestamps = false;
        $query->expects('update')->with(['published_at' => CarbonImmutable::now()])->returns(2);

        $result = $builder->touch('published_at');

        $this->assertEquals(2, $result);
    }

    public function testTouchWithMultipleColumns(): void
    {
        CarbonImmutable::setTestNow('2017-10-10 10:10:10');

        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table')->returns($query);
        $query->from = 'foo_table';

        $builder = new Builder($query);
        $model = new StubStringPrimaryKey;
        $builder->setModel($model);

        $query->expects('update')
            ->with(['published_at' => CarbonImmutable::now(), 'verified_at' => CarbonImmutable::now()])
            ->returns(2);

        $result = $builder->touch(['published_at', 'verified_at']);

        $this->assertSame(2, $result);
    }

    public function testTouchWithoutUpdatedAtColumn(): void
    {
        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('table')->returns($query);
        $query->from = 'table';

        $builder = new Builder($query);
        $model = new StubWithoutTimestamp;
        $builder->setModel($model);

        $query->expects('update')->never();

        $this->expectException(LogicException::class);
        $builder->touch();
    }

    public function testClone(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getTablePrefix')->times(2)->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = new Builder($query);
        $builder->select('*')->from('users');
        $clone = $builder->clone()->where('email', 'foo');

        $this->assertNotSame($builder, $clone);
        $this->assertSame('select * from "users"', $builder->toSql());
        $this->assertSame('select * from "users" where "email" = ?', $clone->toSql());
    }

    public function testCloneWithoutPreservesTheModelAndCloneCallbackChanges(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder = $model->newQuery()->where('active', 1)->orderBy('name');
        $clones = [];
        $builder->onClone(function (Builder $clone) use (&$clones): void {
            $clones[] = $clone;
            $clone->where('verified', 1)->orderBy('id');
        });

        $clone = $builder->cloneWithout(['orders']);

        $this->assertNotSame($builder, $clone);
        $this->assertSame($model, $clone->getModel());
        $this->assertSame([$clone], $clones);
        $this->assertSame('select * from "table" where "active" = ? and "verified" = ?', $clone->toSql());
        $this->assertSame('select * from "table" where "active" = ? order by "name" asc', $builder->toSql());
    }

    public function testCloneWithoutBindingsKeepsTheOriginalQueryIntact(): void
    {
        $model = new Stub;
        $this->mockConnectionForModel($model, '');
        $builder = $model->newQuery()->where('active', 1)->orderBy('name');

        $withoutWheres = $builder->cloneWithout(['wheres']);
        $clone = $withoutWheres->cloneWithoutBindings(['where']);

        $this->assertNotSame($withoutWheres, $clone);
        $this->assertSame($model, $clone->getModel());
        $this->assertSame('select * from "table" order by "name" asc', $clone->toSql());
        $this->assertSame([], $clone->getBindings());
        $this->assertSame([1], $withoutWheres->getBindings());
        $this->assertSame([1], $builder->getBindings());
        $this->assertSame('select * from "table" where "active" = ? order by "name" asc', $builder->toSql());
    }

    public function testNewQueryRestoresTheModelDefaults(): void
    {
        $model = new FreshQueryModel;
        $this->mockConnectionForModel($model, '');
        FreshQueryModel::addGlobalScope('active', fn (Builder $query): Builder => $query->where('active', 1));
        $builder = $model->newQuery()->withoutGlobalScopes()->withoutEagerLoads()->where('name', 'Taylor');
        $builder->macro('customQuery', fn (Builder $query): Builder => $query);

        $fresh = $builder->newQuery();

        $this->assertNotSame($builder, $fresh);
        $this->assertSame($model, $fresh->getModel());
        $this->assertInstanceOf(FreshQueryBuilder::class, $fresh);
        $this->assertSame(['related'], array_keys($fresh->getEagerLoads()));
        $this->assertFalse($fresh->hasMacro('customQuery'));
        $this->assertSame('select * from "table" where ("active" = ?)', $fresh->toSql());
        $this->assertSame('select * from "table" where "name" = ?', $builder->toSql());
    }

    public function testCloneModelMakesAFreshCopyOfTheModel(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getTablePrefix')->times(2)->returns('');
        $query = new BaseBuilder($connection, new Grammar($connection), new Processor);
        $builder = (new Builder($query))->setModel(new Stub);
        $builder->select('*')->from('users');

        $onCloneCallbackCalledCount = 0;

        $onCloneQuery = null;

        $builder->onClone(function (Builder $query) use (&$onCloneCallbackCalledCount, &$onCloneQuery): void {
            ++$onCloneCallbackCalledCount;

            $onCloneQuery = $query;
        });

        $clone = $builder->clone()->where('email', 'foo');

        $this->assertNotSame($builder, $clone);
        $this->assertSame('select * from "users"', $builder->toSql());
        $this->assertSame('select * from "users" where "email" = ?', $clone->toSql());

        $this->assertSame(1, $onCloneCallbackCalledCount);
        $this->assertSame($onCloneQuery, $clone);
    }

    public function testToRawSql(): void
    {
        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('toRawSql')
            ->returns('select * from "users" where "email" = \'foo\'');

        $builder = new Builder($query);

        $this->assertSame('select * from "users" where "email" = \'foo\'', $builder->toRawSql());
    }

    public function testPassthruMethodsCallsAreNotCaseSensitive(): void
    {
        $query = Double::for(BaseBuilder::class)->strict();

        $mockResponse = 'select 1';
        $query
            ->expects('toRawSql')
            ->returns($mockResponse)
            ->times(3);

        $builder = new Builder($query);

        $this->assertSame('select 1', $builder->TORAWSQL());
        $this->assertSame('select 1', $builder->toRawSql());
        $this->assertSame('select 1', $builder->toRawSQL());
    }

    public function testPassthruArrayElementsMustAllBeLowercase(): void
    {
        $builder = new class(Double::for(BaseBuilder::class)->strict()) extends Builder {
            // expose protected member for test
            public function getPassthru(): array
            {
                return $this->passthru;
            }
        };

        $passthru = $builder->getPassthru();

        foreach ($passthru as $method) {
            $lowercaseMethod = strtolower($method);

            $this->assertSame(
                $lowercaseMethod,
                $method,
                'Eloquent\Builder relies on lowercase method names in $passthru array to correctly mimic PHP case-insensitivity on method dispatch.'
                    . 'If you are adding a new method to the $passthru array, make sure the name is lowercased.'
            );
        }
    }

    public function testPipeCallback(): void
    {
        $query = new Builder(new BaseBuilder(
            $connection = new PdoConnection(new PDO('sqlite::memory:')),
            new Grammar($connection),
            new Processor,
        ));

        $result = $query->pipe(fn (Builder $query) => 5);
        $this->assertSame(5, $result);

        $result = $query->pipe(fn (Builder $query) => null);
        $this->assertSame($query, $result);

        $result = $query->pipe(function (Builder $query) {
        });
        $this->assertSame($query, $result);

        $this->assertCount(0, $query->getQuery()->wheres);
        $result = $query->pipe(fn (Builder $query) => $query->where('foo', 'bar'));
        $this->assertSame($query, $result);
        $this->assertCount(1, $query->getQuery()->wheres);
    }

    public function testIncrementEachCallsToBaseWithUpdatedAt(): void
    {
        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table');
        $query->expects('getFromAlias')->returns('foo_table');
        $query->expects('incrementEach')->with(Argument::all(function (array $columns, array $extra): bool {
            return $columns === ['votes' => 5]
                && array_key_exists('foo_table.updated_at', $extra);
        }))->returns(1);

        $builder = new Builder($query);
        $model = $this->getMockModel();
        $model->expects('usesTimestamps')->returns(true);
        $model->expects('getUpdatedAtColumn')->returns('updated_at');
        $model->expects('freshTimestampString')->returns('2026-03-26 00:00:00');
        $model->expects('hasSetMutator')->returns(false);
        $model->expects('hasAttributeSetMutator')->returns(false);
        $model->expects('hasCast')->returns(false);
        $builder->setModel($model);

        $result = $builder->incrementEach(['votes' => 5]);

        $this->assertSame(1, $result);
    }

    public function testDecrementEachCallsToBaseWithUpdatedAt(): void
    {
        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table');
        $query->expects('getFromAlias')->returns('foo_table');
        $query->expects('decrementEach')->with(Argument::all(function (array $columns, array $extra): bool {
            return $columns === ['votes' => 3]
                && array_key_exists('foo_table.updated_at', $extra);
        }))->returns(1);

        $builder = new Builder($query);
        $model = $this->getMockModel();
        $model->expects('usesTimestamps')->returns(true);
        $model->expects('getUpdatedAtColumn')->returns('updated_at');
        $model->expects('freshTimestampString')->returns('2026-03-26 00:00:00');
        $model->expects('hasSetMutator')->returns(false);
        $model->expects('hasAttributeSetMutator')->returns(false);
        $model->expects('hasCast')->returns(false);
        $builder->setModel($model);

        $result = $builder->decrementEach(['votes' => 3]);

        $this->assertSame(1, $result);
    }

    public function testIncrementEachWithoutTimestamps(): void
    {
        $query = Double::for(BaseBuilder::class)->strict();
        $query->expects('from')->with('foo_table');
        $query->expects('incrementEach')->with(['votes' => 1], [])->returns(1);

        $builder = new Builder($query);
        $model = $this->getMockModel();
        $model->expects('usesTimestamps')->returns(false);
        $builder->setModel($model);

        $result = $builder->incrementEach(['votes' => 1]);

        $this->assertSame(1, $result);
    }

    /**
     * Assert that a relationship constraint timeout is rejected before it is embedded.
     */
    protected function assertRelationshipConstraintTimeoutRejected(Closure $accept): void
    {
        $builder = (new ModelParentStub)->newQuery()->where('tenant_id', 7);
        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        try {
            $accept($builder);
            $this->fail('Expected the relationship constraint timeout to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'A relationship constraint cannot define its own query timeout. Apply the timeout to the outer query instead.',
                $exception->getMessage()
            );
        }

        $this->assertSame($sql, $builder->toSql());
        $this->assertSame($bindings, $builder->getBindings());
    }

    /**
     * Bind a controlled connection for the model.
     */
    protected function mockConnectionForModel(Model $model, string $database): Connection
    {
        $grammarClass = 'Hypervel\Database\Query\Grammars\\' . $database . 'Grammar';
        $processorClass = 'Hypervel\Database\Query\Processors\\' . $database . 'Processor';
        $processor = new $processorClass;
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getPostProcessor')->returns($processor);
        $grammar = new $grammarClass($connection);
        $connection->allows('getQueryGrammar')->returns($grammar);
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('query')->resolves(function () use ($connection, $grammar, $processor) {
            return new BaseBuilder($connection, $grammar, $processor);
        });
        $connection->allows('getDatabaseName')->returns('database');
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $class = $model::class;
        $class::setConnectionResolver($resolver);

        return $connection;
    }

    /**
     * Create a builder with a controlled base query.
     */
    protected function getBuilder(): Builder
    {
        return new Builder($this->getMockQueryBuilder());
    }

    /**
     * Create a model double with the query metadata.
     */
    protected function getMockModel(): Model
    {
        $model = Double::for(Model::class)->strict();
        $model->allows('getKeyName')->returns('foo');
        $model->allows('getTable')->returns('foo_table');
        $model->allows('getQualifiedKeyName')->returns('foo_table.foo');
        $model->allows('qualifyColumn')->with('foo_table.foo')->returns('foo_table.foo');

        return $model;
    }

    /**
     * Create an in-memory table holding the given ids and a builder that queries it.
     *
     * @return array{SQLiteConnection, Builder}
     */
    protected function newPagedBuilder(array $ids, string $column = 'id'): array
    {
        $connection = $this->useInMemoryConnection();
        $pdo = $connection->getPdo();
        $pdo->exec('create table "table" ("' . $column . '" integer primary key)');

        foreach ($ids as $id) {
            $pdo->exec('insert into "table" values (' . $id . ')');
        }

        $connection->enableQueryLog();

        return [$connection, $this->newBuilder($connection)];
    }

    /**
     * Create a builder for paged models with binary UUID keys.
     *
     * @return array{SQLiteConnection, Builder, list<string>}
     */
    protected function newBinaryUuidPagedBuilder(): array
    {
        $ids = [
            '00000000-0000-0000-0000-000000000001',
            '00000000-0000-0000-0000-000000000002',
            '00000000-0000-0000-0000-000000000003',
        ];

        $connection = $this->useInMemoryConnection();
        $connection->statement('create table "table" ("id" blob primary key)');

        foreach ($ids as $id) {
            $connection->table('table')->insert(['id' => new BinaryParameter(hex2bin(str_replace('-', '', $id)))]);
        }

        $connection->enableQueryLog();

        $builder = (new Builder($connection->query()))->setModel(new BinaryUuidStub);

        return [$connection, $builder, $ids];
    }

    /**
     * Get the bindings of each logged query.
     */
    protected function pagedBindings(SQLiteConnection $connection): array
    {
        return array_column($connection->getQueryLog(), 'bindings');
    }

    /**
     * Create an in-memory connection with two seeded rows.
     */
    protected function newConnection(): SQLiteConnection
    {
        $connection = $this->useInMemoryConnection();
        $pdo = $connection->getPdo();
        $pdo->exec('create table "table" ("id" integer primary key, "name" text, "age" integer)');
        $pdo->exec("insert into \"table\" values (1, 'taylor', 26)");
        $pdo->exec("insert into \"table\" values (2, 'dayle', 28)");

        $connection->enableQueryLog();

        return $connection;
    }

    /**
     * Create a builder for the stub model on the given connection.
     */
    protected function newBuilder(SQLiteConnection $connection): Builder
    {
        return (new Builder($connection->query()))->setModel(new Stub);
    }

    /**
     * Create a base query double.
     */
    protected function getMockQueryBuilder(): BaseBuilder
    {
        $query = Double::for(BaseBuilder::class)->strict();
        $query->allows('from')->with('foo_table');
        $query->allows('getFromAlias')->returns(null);

        return $query;
    }
}

class Stub extends Model
{
    protected ?string $table = 'table';
}

class CursorAliasStub extends Stub
{
    /**
     * Return the raw key as an explicit paging cursor.
     */
    public function getCursorAttribute(): mixed
    {
        return $this->getRawOriginal('id');
    }
}

class BinaryUuidStub extends Model
{
    protected ?string $table = 'table';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return ['id' => AsBinary::uuid()];
    }
}

class FreshQueryBuilder extends Builder
{
}

#[UseEloquentBuilder(FreshQueryBuilder::class)]
class FreshQueryModel extends Stub
{
    protected array $with = ['related'];
}

class HigherOrderWhereScopeStub extends Model
{
    protected ?string $table = 'table';

    public function scopeOne($query)
    {
        $query->where('one', 'foo');
    }

    public function scopeTwo($query)
    {
        $query->where('two', 'bar');
    }

    public function scopeThree($query)
    {
        $query->where('three', 'baz');
    }
}

class DynamicScopeStub extends Model
{
    protected ?string $table = 'table';

    public function scopeDynamic($query, $foo = 'foo', $bar = 'bar')
    {
        $query->where($foo, $bar);
    }
}

class NestedStub extends Model
{
    use SoftDeletes;

    protected ?string $table = 'table';

    public function scopeEmpty($query)
    {
        return $query;
    }
}

class PluckStub extends Model
{
    /**
     * Get the decorated attribute value.
     */
    public function getAttribute(string $key): mixed
    {
        return 'foo_' . $this->attributes[$key];
    }
}

class PluckDatesStub extends Model
{
    /**
     * Get the decorated date attribute value.
     */
    public function getAttribute(string $key): mixed
    {
        return 'date_' . $this->attributes[$key];
    }
}

class ModelParentStub extends Model
{
    public function foo()
    {
        return $this->belongsTo(ModelCloseRelatedStub::class);
    }

    public function address()
    {
        return $this->belongsTo(ModelCloseRelatedStub::class, 'foo_id');
    }

    public function activeFoo()
    {
        return $this->belongsTo(ModelCloseRelatedStub::class, 'foo_id')->where('active', true);
    }

    public function roles()
    {
        return $this->belongsToMany(
            ModelFarRelatedStub::class,
            'user_role',
            'self_id',
            'related_id'
        );
    }

    public function morph()
    {
        return $this->morphTo();
    }

    /**
     * Get the morph model related through a custom owner key.
     */
    public function morphWithOwnerKey(): MorphTo
    {
        return $this->morphTo('morph', null, null, 'uuid');
    }
}

class ModelCloseRelatedStub extends Model
{
    public function bar()
    {
        return $this->hasMany(ModelFarRelatedStub::class);
    }

    public function baz()
    {
        return $this->hasMany(ModelFarRelatedStub::class);
    }

    public function bam()
    {
        return $this->hasMany(ModelOtherFarRelatedStub::class);
    }
}

abstract class AbstractModelRelatedStub extends Model
{
}

class ModelFarRelatedStub extends Model
{
    public function roles()
    {
        return $this->belongsToMany(
            ModelParentStub::class,
            'user_role',
            'related_id',
            'self_id',
        );
    }

    public function baz()
    {
        return $this->belongsTo(ModelCloseRelatedStub::class);
    }
}

class ModelOtherFarRelatedStub extends Model
{
    public function roles()
    {
        return $this->belongsToMany(
            ModelParentStub::class,
            'user_role',
            'related_id',
            'self_id',
        );
    }

    public function baz()
    {
        return $this->belongsTo(ModelCloseRelatedStub::class);
    }
}

class ModelSelfRelatedStub extends Model
{
    protected ?string $table = 'self_related_stubs';

    public function parentFoo()
    {
        return $this->belongsTo(self::class, 'parent_id', 'id', 'parent');
    }

    public function childFoo()
    {
        return $this->hasOne(self::class, 'parent_id', 'id');
    }

    public function childFoos()
    {
        return $this->hasMany(self::class, 'parent_id', 'id');
    }

    public function parentBars()
    {
        return $this->belongsToMany(self::class, 'self_pivot', 'child_id', 'parent_id', 'parent_bars');
    }

    public function childBars()
    {
        return $this->belongsToMany(self::class, 'self_pivot', 'parent_id', 'child_id', 'child_bars');
    }

    public function bazes()
    {
        return $this->hasMany(ModelFarRelatedStub::class, 'foreign_key', 'id');
    }
}

class StubWithoutTimestamp extends Model
{
    public const ?string UPDATED_AT = null;

    protected ?string $table = 'table';
}

class StubStringPrimaryKey extends Model
{
    public bool $incrementing = false;

    protected ?string $table = 'foo_table';

    protected string $keyType = 'string';
}

class WhereKeyOverrideStub extends Model
{
    protected ?string $table = 'table';

    /**
     * Create a new Eloquent query builder for the model.
     */
    public function newEloquentBuilder(BaseBuilder $query): Builder
    {
        return new WhereKeyOverrideBuilder($query);
    }
}

class WhereKeyOverrideBuilder extends Builder
{
    /**
     * Add a where clause on both key columns.
     */
    public function whereKey(mixed $id, string $boolean = 'and', bool $not = false): static
    {
        return $this->where(
            fn (Builder $query): Builder => $query->where('tenant_id', '=', $id)->where('local_id', '=', $id),
            boolean: $not ? $boolean . ' not' : $boolean,
        );
    }
}

enum BuilderTestBackedEnum: string
{
    case Bar = 'bar';
}

enum BuilderTestUnitEnum
{
    case Baz;
}

class WhereBelongsToStub extends Model
{
    protected array $fillable = [
        'id',
        'parent_id',
    ];

    public function whereBelongsToStub()
    {
        return $this->belongsTo(self::class, 'parent_id', 'id', 'parent');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id', 'id', 'parent');
    }
}
