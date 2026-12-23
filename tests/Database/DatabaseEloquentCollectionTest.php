<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentCollectionTest;

use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Str;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function get_class;

class DatabaseEloquentCollectionTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Setup the database schema.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
    }

    protected function createSchema()
    {
        $this->schema()->create('users', function ($table) {
            $table->increments('id');
            $table->string('email')->unique();
        });

        $this->schema()->create('articles', function ($table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('title');
        });

        $this->schema()->create('comments', function ($table) {
            $table->increments('id');
            $table->integer('article_id');
            $table->string('content');
        });
    }

    protected function tearDown(): void
    {
        $this->schema()->drop('users');
        $this->schema()->drop('articles');
        $this->schema()->drop('comments');

        parent::tearDown();
    }

    public function testAddingItemsToCollection(): void
    {
        $c = new Collection(['foo']);
        $c->add('bar')->add('baz');
        $this->assertEquals(['foo', 'bar', 'baz'], $c->all());
    }

    public function testGettingMaxItemsFromCollection(): void
    {
        $c = new Collection([(object) ['foo' => 10], (object) ['foo' => 20]]);
        $this->assertEquals(20, $c->max('foo'));
    }

    public function testGettingMinItemsFromCollection(): void
    {
        $c = new Collection([(object) ['foo' => 10], (object) ['foo' => 20]]);
        $this->assertEquals(10, $c->min('foo'));
    }

    public function testContainsWithMultipleArguments(): void
    {
        $c = new Collection([['id' => 1], ['id' => 2]]);

        $this->assertTrue($c->contains('id', 1));
        $this->assertTrue($c->contains('id', '>=', 2));
        $this->assertFalse($c->contains('id', '>', 2));

        $this->assertFalse($c->doesntContain('id', 1));
        $this->assertFalse($c->doesntContain('id', '>=', 2));
        $this->assertTrue($c->doesntContain('id', '>', 2));
    }

    public function testContainsIndicatesIfModelInArray(): void
    {
        $mockModel = (new CollectionModel)->forceFill(['id' => 1]);
        $mockModel2 = (new CollectionModel)->forceFill(['id' => 2]);
        $mockModel3 = (new CollectionModel)->forceFill(['id' => 3]);
        $c = new Collection([$mockModel, $mockModel2]);

        $this->assertTrue($c->contains($mockModel));
        $this->assertTrue($c->contains($mockModel2));
        $this->assertFalse($c->contains($mockModel3));

        $this->assertFalse($c->doesntContain($mockModel));
        $this->assertFalse($c->doesntContain($mockModel2));
        $this->assertTrue($c->doesntContain($mockModel3));
    }

    public function testContainsIndicatesIfDifferentModelInArray(): void
    {
        $mockModelFoo = (new CollectionModel)->forceFill(['id' => 1]);
        $mockModelBar = (new User)->forceFill(['id' => 1]);
        $c = new Collection([$mockModelFoo]);

        $this->assertTrue($c->contains($mockModelFoo));
        $this->assertFalse($c->contains($mockModelBar));

        $this->assertFalse($c->doesntContain($mockModelFoo));
        $this->assertTrue($c->doesntContain($mockModelBar));
    }

    public function testContainsIndicatesIfKeyedModelInArray(): void
    {
        $mockModel = (new CollectionModel)->forceFill(['id' => '1']);
        $c = new Collection([$mockModel]);
        $mockModel2 = (new CollectionModel)->forceFill(['id' => '2']);
        $c->add($mockModel2);

        $this->assertTrue($c->contains(1));
        $this->assertTrue($c->contains(2));
        $this->assertFalse($c->contains(3));

        $this->assertFalse($c->doesntContain(1));
        $this->assertFalse($c->doesntContain(2));
        $this->assertTrue($c->doesntContain(3));
    }

    public function testContainsDistinguishesExactAndDistinctKeylessModels(): void
    {
        $model = new CollectionModel;
        $collection = new Collection([$model]);

        $this->assertTrue($collection->contains($model));
        $this->assertFalse($collection->doesntContain($model));
        $this->assertFalse($collection->contains(new CollectionModel));
        $this->assertTrue($collection->doesntContain(new CollectionModel));
    }

    public function testContainsRejectsNullModelKeysWithoutNarrowingScalarKeyCompatibility(): void
    {
        $keyless = new CollectionModel;
        $keylessCollection = new Collection([$keyless]);

        $this->assertFalse($keylessCollection->contains(0));
        $this->assertFalse($keylessCollection->contains('0'));
        $this->assertFalse($keylessCollection->contains(''));

        $integerKey = (new CollectionModel)->forceFill(['id' => 5]);
        $leadingZeroKey = (new CollectionModel)->forceFill(['id' => '05']);

        $this->assertTrue((new Collection([$integerKey]))->contains('05'));
        $this->assertTrue((new Collection([$integerKey]))->contains('5.0'));
        $this->assertTrue((new Collection([$integerKey]))->contains('5e0'));
        $this->assertTrue((new Collection([$leadingZeroKey]))->contains(5));

        $this->assertFalse((new Collection([$integerKey]))->contains('5 .0'));
        $this->assertFalse((new Collection([(new CollectionModel)->forceFill(['id' => 9007199254740992])]))->contains('9007199254740993.0'));
    }

    public function testContainsKeyAndValueIndicatesIfModelInArray(): void
    {
        $mockModel1 = (new CollectionModel)->forceFill(['name' => 'Taylor']);
        $mockModel2 = (new CollectionModel)->forceFill(['name' => 'Abigail']);
        $c = new Collection([$mockModel1, $mockModel2]);

        $this->assertTrue($c->contains('name', 'Taylor'));
        $this->assertTrue($c->contains('name', 'Abigail'));
        $this->assertFalse($c->contains('name', 'Dayle'));

        $this->assertFalse($c->doesntContain('name', 'Taylor'));
        $this->assertFalse($c->doesntContain('name', 'Abigail'));
        $this->assertTrue($c->doesntContain('name', 'Dayle'));
    }

    public function testContainsClosureIndicatesIfModelInArray(): void
    {
        $mockModel1 = (new CollectionModel)->forceFill(['id' => 1]);
        $mockModel2 = (new CollectionModel)->forceFill(['id' => 2]);
        $c = new Collection([$mockModel1, $mockModel2]);

        $this->assertTrue($c->contains(function ($model) {
            return $model->getKey() < 2;
        }));
        $this->assertFalse($c->contains(function ($model) {
            return $model->getKey() > 2;
        }));

        $this->assertFalse($c->doesntContain(function ($model) {
            return $model->getKey() < 2;
        }));
        $this->assertTrue($c->doesntContain(function ($model) {
            return $model->getKey() > 2;
        }));
    }

    public function testFindMethodFindsModelById(): void
    {
        $mockModel = (new CollectionModel)->forceFill(['id' => 1]);
        $c = new Collection([$mockModel]);

        $this->assertSame($mockModel, $c->find(1));
        $this->assertSame('taylor', $c->find(2, 'taylor'));
    }

    public function testFindMethodFindsManyModelsById(): void
    {
        $model1 = (new CollectionModel)->forceFill(['id' => 1]);
        $model2 = (new CollectionModel)->forceFill(['id' => 2]);
        $model3 = (new CollectionModel)->forceFill(['id' => 3]);

        $c = new Collection;
        $this->assertInstanceOf(Collection::class, $c->find([]));
        $this->assertCount(0, $c->find([1]));

        $c->push($model1);
        $this->assertCount(1, $c->find([1]));
        $this->assertEquals(1, $c->find([1])->first()->id);
        $this->assertCount(0, $c->find([2]));

        $c->push($model2)->push($model3);
        $this->assertCount(1, $c->find([2]));
        $this->assertEquals(2, $c->find([2])->first()->id);
        $this->assertCount(2, $c->find([2, 3, 4]));
        $this->assertCount(2, $c->find(collect([2, 3, 4])));
        $this->assertEquals([2, 3], $c->find(collect([2, 3, 4]))->pluck('id')->all());
        $this->assertEquals([2, 3], $c->find([2, 3, 4])->pluck('id')->all());
    }

    public function testLookupsCompareEnumKeysByValue(): void
    {
        $model = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => CollectionKey::Open->value]);
        $models = new Collection([$model]);

        $this->assertTrue($models->contains(CollectionKey::Open));
        $this->assertSame($model, $models->findOrFail(CollectionKey::Open));
        $this->assertSame([$model], $models->findOrFail([CollectionKey::Open, 'open'])->all());

        $model->mergeCasts(['id' => CollectionKey::class]);
        $this->assertTrue($models->contains('open'));
        $this->assertSame($model, $models->find(CollectionKey::Open));
        $this->assertSame([$model], $models->findOrFail($models)->all());
    }

    public function testLookupsCompareStringableKeysByValue(): void
    {
        $model = (new NonIncrementingModel)->mergeCasts(['id' => AsStringable::class])->forceFill(['id' => '2']);
        $models = new Collection([$model]);

        $this->assertTrue($models->contains($model->newFromBuilder(['id' => '2'])));
        $this->assertFalse($models->contains(1));
        $this->assertSame($model, $models->find(2));
        $this->assertNull((new Collection([(new CollectionModel)->forceFill(['id' => 1])]))->find(Str::of('2')));
    }

    public function testLookupsDistinguishNumericTextKeys(): void
    {
        $first = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => '0012']);
        $second = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => '12']);
        $models = new Collection([$first, $second]);

        $this->assertSame($second, $models->find('12'));
        $this->assertSame($second, $models->find(12));
        $this->assertNull($models->find('012'));
        $this->assertSame([$second], $models->find([12])->values()->all());
        $this->assertSame([$second], $models->findOrFail(['12'])->values()->all());
        $this->assertFalse((new Collection([$first]))->contains('12'));
    }

    public function testLookupsReadKeysByTheTypeOfEachModel(): void
    {
        $order = (new CollectionModel)->forceFill(['id' => 1]);
        $first = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => '0012']);
        $second = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => '12']);

        foreach ([[$order, $first, $second], [$first, $second, $order]] as $items) {
            $models = new Collection($items);

            $this->assertSame($first, $models->find('0012'));
            $this->assertSame($order, $models->find('01'));
            $this->assertSame([$first], $models->find(['0012'])->values()->all());
            $this->assertSame([$first], $models->only(['0012'])->all());
            $this->assertNotContains($first, $models->except(['0012'])->all());
            $this->assertCount(2, $models->except(['0012']));
        }

        $this->expectExceptionObject((new ModelNotFoundException)->setModel(CollectionModel::class, [99]));

        // Both models have the key "0012", which must not hide that 99 is missing.
        (new Collection([(new CollectionModel)->forceFill(['id' => 12]), $first]))->findOrFail(['0012', 99]);
    }

    public function testLookupsKeepTheFractionsOfFloatKeys(): void
    {
        $model = (new NonIncrementingModel)->setKeyType('string')->mergeCasts(['id' => 'float'])->forceFill(['id' => 1.25]);
        $models = new Collection([$model]);

        $this->assertSame([], $models->find([1])->all());
        $this->assertSame([$model], $models->find(['1.25'])->all());
        $this->assertSame($model, $models->find(1.25));
    }

    public function testExceptDoesNotReadAKeyAsAPathIntoAModel(): void
    {
        $model = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => 'shop', 'name' => 'North']);

        $this->assertSame([$model], (new Collection([$model]))->except(['shop.name'])->all());
        $this->assertSame('North', $model->name);
    }

    public function testIntegerKeysWrittenDifferentlyIdentifyTheSameModel(): void
    {
        $assigned = new Collection([(new NonIncrementingModel)->forceFill(['id' => '01'])]);
        $stored = new Collection([(new NonIncrementingModel)->forceFill(['id' => 1])]);

        $this->assertCount(0, $assigned->diff($stored));
        $this->assertCount(1, $assigned->intersect($stored));
        $this->assertCount(1, $assigned->merge($stored));
        $this->assertCount(1, $assigned->concat($stored)->unique());
        $this->assertCount(1, $assigned->only([1]));
        $this->assertCount(1, $stored->only(['01']));
        $this->assertCount(0, $assigned->except([1]));
    }

    public function testFindDoesNotMatchNullModelKeys(): void
    {
        $keyless = new CollectionModel;
        $emptyString = (new CollectionModel)->setKeyType('string')->forceFill(['id' => '']);
        $zero = (new CollectionModel)->forceFill(['id' => 0]);

        $collection = new Collection([$keyless, $emptyString, $zero]);

        $this->assertSame('default', $collection->find(null, fn () => 'default'));
        $this->assertSame('default', $collection->find(new CollectionModel, fn () => 'default'));
        $this->assertSame($emptyString, $collection->find('', fn () => $this->fail()));
        $this->assertSame($zero, $collection->find(0, fn () => $this->fail()));
        $this->assertSame([], $collection->find([null])->all());
        $this->assertSame([$emptyString], $collection->find([''])->values()->all());
        $this->assertSame([$zero], $collection->find([0])->values()->all());

        $this->assertSame([], (new Collection([$keyless]))->find([''])->all());
        $this->assertFalse($collection->contains(null));

        $empty = (new NonIncrementingModel)->setKeyType('string')->forceFill(['id' => '']);

        $this->expectException(ModelNotFoundException::class);

        (new Collection([$empty]))->findOrFail(['', null]);
    }

    public function testFindOrFailFindsModelById(): void
    {
        $mockModel = (new CollectionModel)->forceFill(['id' => 1]);
        $c = new Collection([$mockModel]);

        $this->assertSame($mockModel, $c->findOrFail(1));
    }

    public function testFindOrFailHonorsCustomCollectionLookups(): void
    {
        $model = new CollectionModel;
        $collection = Double::for(new Collection([$model]))->passthru();
        $collection->expects('find')->with('alias')->returns($model);

        $this->assertSame($model, $collection->findOrFail('alias'));
    }

    public function testFindOrFailFindsManyModelsById(): void
    {
        $model1 = (new CollectionModel)->forceFill(['id' => 1]);
        $model2 = (new CollectionModel)->forceFill(['id' => 2]);

        $c = new Collection;
        $this->assertInstanceOf(Collection::class, $c->findOrFail([]));
        $this->assertCount(0, $c->findOrFail([]));

        $c->push($model1);
        $this->assertCount(1, $c->findOrFail([1]));
        $this->assertEquals(1, $c->findOrFail([1])->first()->id);

        $c->push($model2);
        $this->assertCount(2, $c->findOrFail([1, 2]));
        $this->assertSame([$model1, $model2], $c->findOrFail([1, 1, 2])->all());

        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentCollectionTest\CollectionModel] 3'));

        $c->findOrFail([1, 2, 3]);
    }

    public function testFindOrFailComparesDistinctKeys(): void
    {
        $model = (new CollectionModel)->forceFill(['id' => 1]);
        $models = new Collection([$model, $model]);

        $this->assertSame([$model, $model], $models->findOrFail([1, '01'])->all());

        $this->expectExceptionObject((new ModelNotFoundException)->setModel(CollectionModel::class, [2]));

        $models->findOrFail([1, 2]);
    }

    public function testFindOrFailFindsManyModelsByArrayableIds(): void
    {
        $model1 = (new CollectionModel)->forceFill(['id' => 1]);
        $model2 = (new CollectionModel)->forceFill(['id' => 2]);

        $collection = new Collection;
        $this->assertInstanceOf(Collection::class, $collection->findOrFail(new BaseCollection));
        $this->assertCount(0, $collection->findOrFail(new BaseCollection));

        $collection->push($model1);
        $this->assertCount(1, $collection->findOrFail(new BaseCollection([1])));
        $this->assertEquals(1, $collection->findOrFail(new BaseCollection([1]))->first()->id);

        $collection->push($model2);
        $this->assertCount(2, $collection->findOrFail(new BaseCollection([1, 2])));
        $this->assertSame([$model1, $model2], $collection->findOrFail(new BaseCollection([1, 1, 2]))->all());

        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentCollectionTest\CollectionModel] 3'));

        $collection->findOrFail(new BaseCollection([1, 3]));
    }

    public function testFindOrFailFindsModelByModelInstance(): void
    {
        $model = (new CollectionModel)->forceFill(['id' => 1, 'other_id' => 2]);
        $collection = new Collection([$model]);

        $this->assertSame($model, $collection->findOrFail($model));

        $this->expectExceptionObject((new ModelNotFoundException)->setModel(CollectionModel::class, 2));

        $collection->findOrFail((new CollectionModel)->forceFill(['id' => 2]));
    }

    public function testFindOrFailRejectsMissingArrayableIdsFromEmptyCollection(): void
    {
        $this->expectException(ModelNotFoundException::class);

        (new Collection)->findOrFail(collect([1]));
    }

    public function testFindOrFailThrowsExceptionWithMessageWhenOtherModelsArePresent(): void
    {
        $model = (new CollectionModel)->forceFill(['id' => 1]);

        $c = new Collection([$model]);

        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentCollectionTest\CollectionModel] 2'));

        $c->findOrFail(2);
    }

    public function testFindOrFailThrowsExceptionWithoutMessageWhenOtherModelsAreNotPresent(): void
    {
        $c = new Collection;

        $this->expectExceptionObject(new ModelNotFoundException(''));

        $c->findOrFail(1);
    }

    public function testLoadMethodEagerLoadsGivenRelationships(): void
    {
        $model = Double::for(Model::class)->strict();
        $builder = Double::for(Builder::class)->strict();
        $model->expects('newQueryWithoutRelationships')->returns($builder);
        $builder->expects('with')->with(['bar', 'baz'])->returns($builder);
        $builder->expects('eagerLoadRelations')->with([$model])->returns(['results']);
        $c = new Collection([$model]);
        $c->load('bar', 'baz');

        $this->assertEquals(['results'], $c->all());
    }

    public function testLoadMissingWithoutRelationsDoesNotBuildAQuery(): void
    {
        $model = Double::for(Model::class)->strict();
        $model->expects('newQueryWithoutRelationships')->never();
        $collection = new Collection([$model]);

        $this->assertSame($collection, $collection->loadMissing([]));
    }

    public function testCollectionDictionaryReturnsModelKeys(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c = new Collection([$one, $two, $three]);

        $this->assertEquals([1, 2, 3], $c->modelKeys());
    }

    public function testCollectionMergesWithGivenCollection(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c1 = new Collection([$one, $two]);
        $c2 = new Collection([$two, $three]);

        $this->assertEquals(new Collection([$one, $two, $three]), $c1->merge($c2));
    }

    public function testCollectionDictionarySkipsNullModelKeys(): void
    {
        $emptyString = (new CollectionModel)->setKeyType('string')->forceFill(['id' => '']);

        $this->assertSame(
            ['' => $emptyString],
            (new Collection([$emptyString, new CollectionModel]))->getDictionary()
        );
    }

    public function testCollectionMergeSkipsNullModelKeys(): void
    {
        $emptyString = (new CollectionModel)->setKeyType('string')->forceFill(['id' => '']);

        $this->assertSame(
            [$emptyString],
            (new Collection([$emptyString]))->merge([new CollectionModel])->all()
        );
    }

    #[DataProvider('keylessDictionaryOperations')]
    public function testCollectionDictionaryOperationsRejectModelsWithoutPrimaryKeys(string $method, bool $emptyReceiver): void
    {
        $model = (new CollectionModel)->setKeyName(null);
        $collection = new Collection($emptyReceiver ? [] : [$model]);
        $arguments = match ($method) {
            'unique' => [],
            'only', 'except' => [[1]],
            default => [[$model]],
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No primary key defined on model.');

        $collection->{$method}(...$arguments);
    }

    /**
     * Provide collection operations that build a primary-key dictionary.
     */
    public static function keylessDictionaryOperations(): array
    {
        return [
            'merge' => ['merge', false],
            'merge into empty collection' => ['merge', true],
            'unique' => ['unique', false],
            'only' => ['only', false],
            'except' => ['except', false],
            'diff' => ['diff', false],
            'intersect' => ['intersect', false],
        ];
    }

    public function testKeylessCollectionsCanBeConcatenatedAndDeduplicatedByAnExplicitColumn(): void
    {
        $one = (new CollectionModel)->setKeyName(null)->forceFill(['name' => 'Taylor']);
        $two = (new CollectionModel)->setKeyName(null)->forceFill(['name' => 'Abigail']);
        $collection = (new Collection([$one]))->concat([$two, $one]);

        $this->assertSame([$one, $two, $one], $collection->all());
        $this->assertSame([$one, $two], $collection->unique('name')->values()->all());
    }

    public function testMap(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;

        $c = new Collection([$one, $two]);

        $cAfterMap = $c->map(function ($item) {
            return $item;
        });

        $this->assertEquals($c->all(), $cAfterMap->all());
        $this->assertInstanceOf(Collection::class, $cAfterMap);
    }

    public function testMappingToNonModelsReturnsABaseCollection(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;

        $c = (new Collection([$one, $two]))->map(function ($item) {
            return 'not-a-model';
        });

        $this->assertEquals(BaseCollection::class, get_class($c));
    }

    public function testMapWithKeys(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;

        $c = new Collection([$one, $two]);

        $key = 0;
        $cAfterMap = $c->mapWithKeys(function ($item) use (&$key) {
            return [$key++ => $item];
        });

        $this->assertEquals($c->all(), $cAfterMap->all());
        $this->assertInstanceOf(Collection::class, $cAfterMap);
    }

    public function testMapWithKeysToNonModelsReturnsABaseCollection(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;

        $key = 0;
        $c = (new Collection([$one, $two]))->mapWithKeys(function ($item) use (&$key) {
            return [$key++ => 'not-a-model'];
        });

        $this->assertEquals(BaseCollection::class, get_class($c));
    }

    public function testCollectionDiffsWithGivenCollection(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c1 = new Collection([$one, $two]);
        $c2 = new Collection([$two, $three]);

        $this->assertEquals(new Collection([$one]), $c1->diff($c2));
    }

    public function testCollectionDiffRetainsNullKeyedModels(): void
    {
        $keyless = new CollectionModel;
        $emptyString = (new CollectionModel)->setKeyType('string')->forceFill(['id' => '']);

        $this->assertSame(
            [$keyless],
            (new Collection([$keyless]))->diff(new Collection([$emptyString]))->all()
        );
    }

    public function testCollectionReturnsDuplicateBasedOnlyOnKeys(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;
        $three = new CollectionModel;
        $four = new CollectionModel;
        $one->id = 1;
        $one->someAttribute = '1';
        $two->id = 1;
        $two->someAttribute = '2';
        $three->id = 1;
        $three->someAttribute = '3';
        $four->id = 2;
        $four->someAttribute = '4';

        $duplicates = Collection::make([$one, $two, $three, $four])->duplicates()->all();
        $this->assertSame([1 => $two, 2 => $three], $duplicates);

        $duplicates = Collection::make([$one, $two, $three, $four])->duplicatesStrict()->all();
        $this->assertSame([1 => $two, 2 => $three], $duplicates);
    }

    public function testCollectionDuplicatesWithKey(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;
        $three = new CollectionModel;

        $one->someAttribute = '1';
        $two->someAttribute = '2';
        $three->someAttribute = '1';

        $duplicates = Collection::make([$one, $two, $three])->duplicates('someAttribute');
        $this->assertSame([2 => '1'], $duplicates->all());
        $this->assertSame(BaseCollection::class, $duplicates::class);

        $duplicates = Collection::make([$one, $two, $three])->duplicatesStrict('someAttribute');
        $this->assertSame([2 => '1'], $duplicates->all());
        $this->assertSame(BaseCollection::class, $duplicates::class);

        $duplicates = Collection::make([$one, $two, $three])->duplicates(
            static fn (CollectionModel $model): int => (int) $model->someAttribute
        );
        $this->assertSame([2 => 1], $duplicates->all());
        $this->assertSame(BaseCollection::class, $duplicates::class);
    }

    public function testCollectionIntersectWithNull(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c1 = new Collection([$one, $two, $three]);

        $this->assertSame([], $c1->intersect(null)->all());
    }

    public function testCollectionIntersectsWithGivenCollection(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c1 = new Collection([$one, $two]);
        $c2 = new Collection([$two, $three]);

        $this->assertEquals(new Collection([$two]), $c1->intersect($c2));
    }

    public function testCollectionIntersectExcludesNullKeyedModels(): void
    {
        $emptyString = (new CollectionModel)->setKeyType('string')->forceFill(['id' => '']);

        $this->assertSame(
            [],
            (new Collection([new CollectionModel]))->intersect(new Collection([$emptyString]))->all()
        );
    }

    public function testCollectionReturnsUniqueItems(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $c = new Collection([$one, $two, $two]);

        $this->assertEquals(new Collection([$one, $two]), $c->unique());
    }

    public function testCollectionReturnsUniqueStrictBasedOnKeysOnly(): void
    {
        $one = new CollectionModel;
        $two = new CollectionModel;
        $three = new CollectionModel;
        $four = new CollectionModel;
        $one->id = 1;
        $one->someAttribute = '1';
        $two->id = 1;
        $two->someAttribute = '2';
        $three->id = 1;
        $three->someAttribute = '3';
        $four->id = 2;
        $four->someAttribute = '4';

        $uniques = Collection::make([$one, $two, $three, $four])->unique()->all();
        $this->assertSame([$three, $four], $uniques);

        $uniques = Collection::make([$one, $two, $three, $four])->unique(null, true)->all();
        $this->assertSame([$three, $four], $uniques);
    }

    public function testOnlyReturnsCollectionWithGivenModelKeys(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c = new Collection([$one, $two, $three]);

        $this->assertEquals($c, $c->only(null));
        $this->assertEquals(new Collection([$one]), $c->only(1));
        $this->assertEquals(new Collection([$two, $three]), $c->only([2, 3]));
    }

    public function testExceptReturnsCollectionWithoutGivenModelKeys(): void
    {
        $one = (new CollectionModel)->forceFill(['id' => 1]);

        $two = (new CollectionModel)->forceFill(['id' => 2]);

        $three = (new CollectionModel)->forceFill(['id' => 3]);

        $c = new Collection([$one, $two, $three]);

        $this->assertEquals($c, $c->except(null));
        $this->assertEquals(new Collection([$one, $three]), $c->except(2));
        $this->assertEquals(new Collection([$one]), $c->except([2, 3]));
    }

    public function testOnlyAndExceptIgnoreNullKeys(): void
    {
        $emptyString = (new CollectionModel)->setKeyType('string')->forceFill(['id' => '']);
        $collection = new Collection([$emptyString]);

        $this->assertSame([], $collection->only([null])->all());
        $this->assertSame([$emptyString], $collection->except([null])->all());
    }

    public function testNewInstanceIsUsedByEloquentCollectionMethods(): void
    {
        $one = new CollectionModel;
        $one->id = 1;
        $two = new CollectionModel;
        $two->id = 2;
        $three = new CollectionModel;
        $three->id = 3;

        $collection = new TestEloquentCollectionWithExtraState([$one, $two], 'model-tag');

        $merged = $collection->merge([$two, $three]);
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $merged);
        $this->assertSame('model-tag', $merged->tag);
        $this->assertSame([$one, $two, $three], $merged->values()->all());

        $diff = $collection->diff(new Collection([$two, $three]));
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $diff);
        $this->assertSame('model-tag', $diff->tag);
        $this->assertSame([$one], $diff->values()->all());

        $intersect = $collection->intersect(new Collection([$two, $three]));
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $intersect);
        $this->assertSame('model-tag', $intersect->tag);
        $this->assertSame([$two], $intersect->values()->all());

        $unique = (new TestEloquentCollectionWithExtraState([$one, $one, $two], 'unique-tag'))->unique();
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $unique);
        $this->assertSame('unique-tag', $unique->tag);
        $this->assertSame([$one, $two], $unique->values()->all());

        $only = $collection->only([2]);
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $only);
        $this->assertSame('model-tag', $only->tag);
        $this->assertSame([$two], $only->values()->all());

        $except = $collection->except([2]);
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $except);
        $this->assertSame('model-tag', $except->tag);
        $this->assertSame([$one], $except->values()->all());

        $found = $collection->find([1, 2]);
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $found);
        $this->assertSame('model-tag', $found->tag);
        $this->assertSame([$one, $two], $found->values()->all());

        $empty = new TestEloquentCollectionWithExtraState([], 'empty-tag');

        $emptyFound = $empty->find([1]);
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $emptyFound);
        $this->assertSame('empty-tag', $emptyFound->tag);
        $this->assertEmpty($emptyFound->all());

        $fresh = $empty->fresh();
        $this->assertInstanceOf(TestEloquentCollectionWithExtraState::class, $fresh);
        $this->assertSame('empty-tag', $fresh->tag);
        $this->assertEmpty($fresh->all());
    }

    public function testEloquentCollectionBaseDowngradesDoNotUseNewInstance(): void
    {
        $model = new CollectionModel;
        $model->id = 1;

        $collection = new TestEloquentCollectionWithExtraState([$model], 'model-tag');

        $keys = $collection->keys();
        $this->assertInstanceOf(BaseCollection::class, $keys);
        $this->assertNotInstanceOf(TestEloquentCollectionWithExtraState::class, $keys);
        $this->assertSame([0], $keys->all());

        $plucked = $collection->pluck('id');
        $this->assertInstanceOf(BaseCollection::class, $plucked);
        $this->assertNotInstanceOf(TestEloquentCollectionWithExtraState::class, $plucked);
        $this->assertSame([1], $plucked->all());
    }

    public function testMakeHiddenAddsHiddenOnEntireCollection(): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->makeHidden(['visible']);

        $this->assertEquals(['hidden', 'visible'], $c[0]->getHidden());
    }

    public function testMakeVisibleRemovesHiddenFromEntireCollection(): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->makeVisible(['hidden']);

        $this->assertSame([], $c[0]->getHidden());
    }

    #[DataProvider('mergeAttributesProvider')]
    public function testMergeHiddenAddsHiddenOnEntireCollection(array|string $attributes): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->mergeHidden($attributes);

        $this->assertEquals(['hidden', 'merged'], $c[0]->getHidden());
    }

    #[DataProvider('mergeAttributesProvider')]
    public function testMergeVisibleRemovesHiddenFromEntireCollection(array|string $attributes): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->mergeVisible($attributes);

        $this->assertEquals(['visible', 'merged'], $c[0]->getVisible());
    }

    /**
     * Provide attributes to merge across the collection.
     */
    public static function mergeAttributesProvider(): array
    {
        return [
            'array' => [['merged']],
            'string' => ['merged'],
        ];
    }

    public function testSetVisibleReplacesVisibleOnEntireCollection(): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->setVisible(['hidden']);

        $this->assertEquals(['hidden'], $c[0]->getVisible());
    }

    public function testSetHiddenReplacesHiddenOnEntireCollection(): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->setHidden(['visible']);

        $this->assertEquals(['visible'], $c[0]->getHidden());
    }

    public function testAppendsAddsTestOnEntireCollection(): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->makeVisible('test');
        $c = $c->append('test');

        $this->assertEquals(['test' => 'test'], $c[0]->toArray());
    }

    public function testSetAppendsSetsAppendedPropertiesOnEntireCollection(): void
    {
        $c = new Collection([new AppendingUser]);
        $c->setAppends(['other_appended_field']);

        $this->assertEquals(
            [['other_appended_field' => 'bye']],
            $c->toArray()
        );
    }

    public function testWithoutAppendsRemovesAppendsOnEntireCollection(): void
    {
        $this->seedData();
        $c = AppendingUser::query()->get();
        $this->assertSame('hello', $c->toArray()[0]['appended_field']);

        $c = $c->withoutAppends();
        $this->assertArrayNotHasKey('appended_field', $c->toArray()[0]);
    }

    public function testNonModelRelatedMethods(): void
    {
        $a = new Collection([['foo' => 'bar'], ['foo' => 'baz']]);
        $b = new Collection(['a', 'b', 'c']);
        $this->assertEquals(BaseCollection::class, get_class($a->pluck('foo')));
        $this->assertEquals(BaseCollection::class, get_class($a->keys()));
        $this->assertEquals(BaseCollection::class, get_class($a->collapse()));
        $this->assertEquals(BaseCollection::class, get_class($a->flatten()));
        $this->assertEquals(BaseCollection::class, get_class($a->zip(['a', 'b'], ['c', 'd'])));
        $this->assertEquals(BaseCollection::class, get_class($a->countBy('foo')));
        $this->assertEquals(BaseCollection::class, get_class($b->flip()));
        $this->assertEquals(BaseCollection::class, get_class($a->partition('foo', '=', 'bar')));
        $this->assertEquals(BaseCollection::class, get_class($a->partition('foo', 'bar')));

        $models = new Collection([
            (new CollectionModel)->forceFill(['team' => 'a', 'name' => 'bar']),
            (new CollectionModel)->forceFill(['team' => 'a', 'name' => 'baz']),
        ]);

        $groups = $models->mapToGroups(fn (CollectionModel $model) => ['values' => $model->name]);
        $this->assertSame(BaseCollection::class, get_class($groups));
        $this->assertSame(['bar', 'baz'], $groups->get('values')->all());

        $values = $models->chunk(1)->mapSpread(fn (CollectionModel $model) => $model->name);
        $this->assertSame(BaseCollection::class, get_class($values));
        $this->assertSame(['bar', 'baz'], $values->all());

        $windows = $models->sliding(2);
        $this->assertSame(BaseCollection::class, get_class($windows));
        $this->assertSame(Collection::class, get_class($windows->first()));
        $this->assertSame(['bar', 'baz'], $windows->first()->pluck('name')->all());

        $groups = $models->groupBy(['team', 'name']);
        $this->assertSame(BaseCollection::class, get_class($groups));
        $this->assertSame(Collection::class, get_class($groups->get('a')->get('bar')));
        $this->assertSame(['bar'], $groups->get('a')->get('bar')->pluck('name')->all());
    }

    public function testMakeVisibleRemovesHiddenAndIncludesVisible(): void
    {
        $c = new Collection([new CollectionModel]);
        $c = $c->makeVisible('hidden');

        $this->assertSame([], $c[0]->getHidden());
        $this->assertEquals(['visible', 'hidden'], $c[0]->getVisible());
    }

    public function testMultiply(): void
    {
        $a = new CollectionModel;
        $b = new CollectionModel;

        $c = new Collection([$a, $b]);

        $this->assertSame([], $c->multiply(-1)->all());
        $this->assertSame([], $c->multiply(0)->all());

        $this->assertEquals([$a, $b], $c->multiply(1)->all());

        $this->assertEquals([$a, $b, $a, $b, $a, $b], $c->multiply(3)->all());
    }

    public function testQueueableCollectionImplementation(): void
    {
        $c = new Collection([new CollectionModel, new CollectionModel]);
        $this->assertEquals(CollectionModel::class, $c->getQueueableClass());
    }

    public function testQueueableCollectionImplementationThrowsExceptionOnMultipleModelTypes(): void
    {
        $this->expectExceptionObject(new LogicException('Queueing collections with multiple model types is not supported.'));

        $c = new Collection([new CollectionModel, (object) ['id' => 'something']]);
        $c->getQueueableClass();
    }

    public function testQueueableRelationshipsReturnsOnlyRelationsCommonToAllModels(): void
    {
        // This is needed to prevent loading non-existing relationships on polymorphic model collections (#26126)
        $c = new Collection([
            new class {
                public function getQueueableRelations()
                {
                    return ['user'];
                }
            },
            new class {
                public function getQueueableRelations()
                {
                    return ['user', 'comments'];
                }
            },
        ]);

        $this->assertEquals(['user'], $c->getQueueableRelations());
    }

    public function testQueueableRelationshipsIgnoreCollectionKeys(): void
    {
        $c = new Collection([
            'foo' => new class {
                /**
                 * Get the relationships for the queueable entity.
                 */
                public function getQueueableRelations(): array
                {
                    return [];
                }
            },
            'bar' => new class {
                /**
                 * Get the relationships for the queueable entity.
                 */
                public function getQueueableRelations(): array
                {
                    return [];
                }
            },
        ]);

        $this->assertSame([], $c->getQueueableRelations());
    }

    public function testEmptyCollectionStayEmptyOnFresh(): void
    {
        $c = new Collection;
        $this->assertEquals($c, $c->fresh());
    }

    public function testCanConvertCollectionOfModelsToEloquentQueryBuilder(): void
    {
        $one = Double::for(Model::class)->strict();
        $one->expects('getKeyForDatabase')->returns(1);

        $two = Double::for(Model::class)->strict();
        $two->expects('getKeyForDatabase')->returns(2);

        $c = new Collection([$one, $two]);

        $mocBuilder = Double::for(Builder::class)->strict();
        $one->expects('newModelQuery')->returns($mocBuilder);
        $mocBuilder->expects('whereKey')->with([1, 2])->returns($mocBuilder);
        $this->assertInstanceOf(Builder::class, $c->toQuery());
    }

    public function testConvertingEmptyCollectionToQueryThrowsException(): void
    {
        $this->expectException(LogicException::class);

        $c = new Collection;
        $c->toQuery();
    }

    public function testConvertingCollectionWithoutModelKeysToQueryThrowsException(): void
    {
        $model = Double::for(new CollectionModel)->passthru();
        $model->expects('newModelQuery')->never();

        $this->expectException(MissingAttributeException::class);

        (new Collection([$model]))->toQuery();
    }

    public function testConvertingMixedCollectionToQueryChecksTypesBeforeModelKeys(): void
    {
        $this->expectException(LogicException::class);

        (new Collection([new CollectionModel, new User]))->toQuery();
    }

    public function testLoadExistsShouldCastBool(): void
    {
        $this->seedData();
        $user = User::with('articles')->first();
        $user->articles->loadExists('comments');
        $commentsExists = $user->articles->pluck('comments_exists')->toArray();

        $this->assertContainsOnlyBool($commentsExists);
    }

    public function testWithNonScalarKey(): void
    {
        $fooKey = new TestKey('foo');
        $foo = (new NonIncrementingModel)->forceFill(['id' => $fooKey]);

        $barKey = new TestKey('bar');
        $bar = (new NonIncrementingModel)->forceFill(['id' => $barKey]);

        $collection = new Collection([$foo, $bar]);

        $this->assertCount(1, $collection->only([$fooKey]));
        $this->assertSame($foo, $collection->only($fooKey)->first());

        $this->assertCount(1, $collection->except([$fooKey]));
        $this->assertSame($bar, $collection->except($fooKey)->first());
    }

    public function testPluck(): void
    {
        $model1 = (new CollectionModel)->forceFill(['id' => 1, 'name' => 'John', 'country' => 'US']);
        $model2 = (new CollectionModel)->forceFill(['id' => 2, 'name' => 'Jane', 'country' => 'NL']);
        $model3 = (new CollectionModel)->forceFill(['id' => 3, 'name' => 'Taylor', 'country' => 'US']);

        $c = new Collection;

        $c->push($model1)->push($model2)->push($model3);

        $this->assertInstanceOf(BaseCollection::class, $c->pluck('id'));
        $this->assertEquals([1, 2, 3], $c->pluck('id')->all());

        $this->assertInstanceOf(BaseCollection::class, $c->pluck('id', 'id'));
        $this->assertEquals([1 => 1, 2 => 2, 3 => 3], $c->pluck('id', 'id')->all());
        $this->assertInstanceOf(BaseCollection::class, $c->pluck('test'));

        $this->assertEquals(['John (US)', 'Jane (NL)', 'Taylor (US)'], $c->pluck(fn (CollectionModel $model) => "{$model->name} ({$model->country})")->all());
    }

    /**
     * Helpers...
     */
    protected function seedData()
    {
        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);

        Article::query()->insert([
            ['user_id' => 1, 'title' => 'Another title'],
            ['user_id' => 1, 'title' => 'Another title'],
            ['user_id' => 1, 'title' => 'Another title'],
        ]);

        Comment::query()->insert([
            ['article_id' => 1, 'content' => 'Another comment'],
            ['article_id' => 2, 'content' => 'Another comment'],
        ]);
    }

    /**
     * Get a database connection instance.
     *
     * @return ConnectionInterface
     */
    protected function connection()
    {
        return Eloquent::getConnectionResolver()->connection();
    }

    /**
     * Get a schema builder instance.
     *
     * @return SchemaBuilder
     */
    protected function schema()
    {
        return $this->connection()->getSchemaBuilder();
    }
}

class CollectionModel extends Model
{
    protected array $visible = ['visible'];

    protected array $hidden = ['hidden'];

    public function getTestAttribute(): string
    {
        return 'test';
    }
}

class TestEloquentCollectionWithExtraState extends Collection
{
    public function __construct(mixed $items = [], public string $tag = '')
    {
        parent::__construct($items);
    }

    protected function newInstance(mixed $items = []): static
    {
        return new static($items, $this->tag);
    }
}

enum CollectionKey: string
{
    case Open = 'open';
}

class NonIncrementingModel extends Model
{
    public bool $incrementing = false;
}

class User extends Model
{
    protected ?string $table = 'users';

    protected array $guarded = [];

    public bool $timestamps = false;

    public function articles()
    {
        return $this->hasMany(Article::class, 'user_id');
    }
}

class Article extends Model
{
    protected ?string $table = 'articles';

    protected array $guarded = [];

    public bool $timestamps = false;

    public function comments()
    {
        return $this->hasMany(Comment::class, 'article_id');
    }
}

class Comment extends Model
{
    protected ?string $table = 'comments';

    protected array $guarded = [];

    public bool $timestamps = false;
}

class TestKey
{
    public function __construct(private readonly string $key)
    {
    }

    public function __toString(): string
    {
        return $this->key;
    }
}

class AppendingUser extends Model
{
    protected ?string $table = 'users';

    protected array $guarded = [];

    public bool $timestamps = false;

    protected array $appends = ['appended_field'];

    public function getAppendedFieldAttribute(): string
    {
        return 'hello';
    }

    public function getOtherAppendedFieldAttribute(): string
    {
        return 'bye';
    }

    public function articles()
    {
        return $this->hasMany(Article::class, 'user_id');
    }
}
