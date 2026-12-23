<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentHasManyTest;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Tests\TestCase;
use PDO;

use function array_map;

class DatabaseEloquentHasManyTest extends TestCase
{
    public function testRelationIsProperlyInitialized(): void
    {
        $relation = $this->getRelationWithRealQuery();
        $model = new ModelStub;
        $models = $relation->initRelation([$model], 'foo');

        $this->assertEquals([$model], $models);
        $this->assertInstanceOf(Collection::class, $model->getRelation('foo'));
        $this->assertCount(0, $model->getRelation('foo'));
    }

    public function testEagerConstraintsAreProperlyAdded(): void
    {
        $relation = $this->getRelationWithRealQuery();
        $model1 = new ModelStub;
        $model1->id = 1;
        $model2 = new ModelStub;
        $model2->id = 2;
        $relation->addEagerConstraints([$model1, $model2]);

        $this->assertSame('select * from "model_stubs" where "table"."foreign_key" = ? and "table"."foreign_key" is not null and "table"."foreign_key" in (1, 2)', $relation->toSql());
        $this->assertSame([1], $relation->getBindings());
    }

    public function testEagerConstraintsAreProperlyAddedWithStringKey(): void
    {
        $parent = new ModelStub;
        $parent->setKeyType('string');
        $relation = $this->getRelationWithRealQuery($parent);
        $model1 = new ModelStub;
        $model1->id = 1;
        $model2 = new ModelStub;
        $model2->id = 2;
        $relation->addEagerConstraints([$model1, $model2]);

        $this->assertSame('select * from "model_stubs" where "table"."foreign_key" = ? and "table"."foreign_key" is not null and "table"."foreign_key" in (?, ?)', $relation->toSql());
        $this->assertSame(['1', 1, 2], $relation->getBindings());
    }

    public function testEagerConstraintsUseEachKeyOnceInSortedOrder(): void
    {
        $relation = $this->getRelationWithRealQuery(localKey: 'code');

        $relation->addEagerConstraints($this->modelsWithCodes([3, 1, 3, 2, 1]));

        // Each key stays under the position of the first model that holds it.
        $this->assertSame([1 => '1', 3 => '2', 0 => '3'], last($relation->getBaseQuery()->wheres)['values']);
    }

    public function testEagerConstraintsCompareKeysStrictly(): void
    {
        $relation = $this->getRelationWithRealQuery(localKey: 'code');

        $relation->addEagerConstraints($this->modelsWithCodes([1, '1', '1', null, null, 0.0, 0.0]));

        $this->assertSame([3 => null, 5 => '0', 0 => '1', 1 => '1'], last($relation->getBaseQuery()->wheres)['values']);
    }

    public function testModelsAreProperlyMatchedToParents(): void
    {
        $relation = $this->getRelationWithRealQuery();

        $result1 = new ModelStub;
        $result1->foreign_key = 1;
        $result2 = new ModelStub;
        $result2->foreign_key = 2;
        $result3 = new ModelStub;
        $result3->foreign_key = 2;

        $model1 = new ModelStub;
        $model1->id = 1;
        $model2 = new ModelStub;
        $model2->id = 2;
        $model3 = new ModelStub;
        $model3->id = 3;

        $models = $relation->match([$model1, $model2, $model3], new Collection([$result1, $result2, $result3]), 'foo');

        $this->assertEquals(1, $models[0]->foo[0]->foreign_key);
        $this->assertCount(1, $models[0]->foo);
        $this->assertEquals(2, $models[1]->foo[0]->foreign_key);
        $this->assertEquals(2, $models[1]->foo[1]->foreign_key);
        $this->assertCount(2, $models[1]->foo);
        $this->assertNull($models[2]->foo);
    }

    /**
     * Get a has many relationship backed by a real query builder.
     */
    protected function getRelationWithRealQuery(?Model $parent = null, string $localKey = 'id'): HasMany
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $query = new QueryBuilder($connection, new Grammar($connection), new Processor);
        $builder = (new Builder($query))->setModel(new ModelStub);

        $parent ??= new ModelStub;
        $parent->id = 1;

        return new HasMany($builder, $parent, 'table.foreign_key', $localKey);
    }

    /**
     * Create one model per code.
     *
     * @param list<mixed> $codes
     * @return list<ModelStub>
     */
    protected function modelsWithCodes(array $codes): array
    {
        return array_map(static function (mixed $code): ModelStub {
            $model = new ModelStub;
            $model->code = $code;

            return $model;
        }, $codes);
    }
}

class ModelStub extends Model
{
    public string|int $foreign_key = 'foreign.value';
}
