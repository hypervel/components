<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentModelTest;

use ArgumentCountError;
use ArrayObject as NativeArrayObject;
use Carbon\CarbonInterface;
use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Foo\Bar\EloquentModelNamespacedStub;
use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Database\Eloquent\CastsInboundAttributes;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\ConnectionResolverInterface as Resolver;
use Hypervel\Database\Eloquent\Attributes\Boot;
use Hypervel\Database\Eloquent\Attributes\CollectedBy;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Attributes\ObservedBy;
use Hypervel\Database\Eloquent\Attributes\RouteKey;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\ArrayObject;
use Hypervel\Database\Eloquent\Casts\AsArrayObject;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Casts\AsCollection;
use Hypervel\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEncryptedCollection;
use Hypervel\Database\Eloquent\Casts\AsEnumArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEnumCollection;
use Hypervel\Database\Eloquent\Casts\AsFluent;
use Hypervel\Database\Eloquent\Casts\AsHtmlString;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Casts\AsUri;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Casts\Json;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUlids;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\InvalidCastException;
use Hypervel\Database\Eloquent\JsonEncodingException;
use Hypervel\Database\Eloquent\MassAssignmentException;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Query\Builder as BaseBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\PostgresGrammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Encryption\Encrypter as ConcreteEncrypter;
use Hypervel\Engine\Channel;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ClassInvoker;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Facades\Crypt;
use Hypervel\Support\Fluent;
use Hypervel\Support\HtmlString;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\StrCache;
use Hypervel\Support\Stringable;
use Hypervel\Support\Uri;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\Database\Fixtures\Enums\StringStatus;
use Hypervel\Tests\Database\Fixtures\TestCast;
use Hypervel\Tests\Database\Fixtures\TestValueObject;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionException;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Stringable as NativeStringable;
use Symfony\Component\Uid\Uuid;
use UnitEnum;
use WeakMap;

use function array_diff;
use function array_diff_assoc;
use function array_key_exists;
use function array_keys;
use function array_replace;
use function array_values;
use function count;
use function explode;
use function get_debug_type;
use function Hypervel\Coroutine\parallel;
use function in_array;
use function intdiv;
use function is_null;
use function is_string;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function json_last_error;
use function ltrim;
use function serialize;
use function sha1;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strstr;
use function strtolower;
use function strtoupper;
use function unserialize;
use function usleep;

class DatabaseEloquentModelTest extends TestCase
{
    use InteractsWithInMemoryConnection;
    use InteractsWithTime;
    use VerifiesDoubles;

    public function testAttributeManipulation(): void
    {
        $model = new ModelStub;
        $model->name = 'foo';
        $this->assertSame('foo', $model->name);
        $this->assertTrue(isset($model->name));
        unset($model->name);
        $this->assertFalse(isset($model->name));

        // test mutation
        $model->list_items = ['name' => 'taylor'];
        $this->assertEquals(['name' => 'taylor'], $model->list_items);
        $attributes = $model->getAttributes();
        $this->assertSame(json_encode(['name' => 'taylor']), $attributes['list_items']);
    }

    public function testSetAttributeWithNumericKey(): void
    {
        $model = new DateModelStub;
        $model->setAttribute(0, 'value');

        $this->assertEquals([0 => 'value'], $model->getAttributes());
    }

    public function testDirtyAttributes(): void
    {
        $model = new ModelStub(['foo' => '1', 'bar' => 2, 'baz' => 3]);
        $model->syncOriginal();
        $model->foo = 1;
        $model->bar = 20;
        $model->baz = 30;

        $this->assertTrue($model->isDirty());
        $this->assertFalse($model->isDirty('foo'));
        $this->assertTrue($model->isDirty('bar'));
        $this->assertTrue($model->isDirty('foo', 'bar'));
        $this->assertTrue($model->isDirty(['foo', 'bar']));
    }

    public function testIntAndNullComparisonWhenDirty(): void
    {
        $model = new CastingStub;
        $model->intAttribute = null;
        $model->syncOriginal();
        $this->assertFalse($model->isDirty('intAttribute'));
        $model->forceFill(['intAttribute' => 0]);
        $this->assertTrue($model->isDirty('intAttribute'));
    }

    public function testFloatAndNullComparisonWhenDirty(): void
    {
        $model = new CastingStub;
        $model->floatAttribute = null;
        $model->syncOriginal();
        $this->assertFalse($model->isDirty('floatAttribute'));
        $model->forceFill(['floatAttribute' => 0.0]);
        $this->assertTrue($model->isDirty('floatAttribute'));
    }

    public function testDirtyOnCastOrDateAttributes(): void
    {
        $model = new CastingStub;
        $model->setDateFormat('Y-m-d H:i:s');
        $model->boolAttribute = 1;
        $model->foo = 1;
        $model->bar = '2017-03-18';
        $model->dateAttribute = '2017-03-18';
        $model->datetimeAttribute = '2017-03-23 22:17:00';
        $model->syncOriginal();

        $model->boolAttribute = true;
        $model->foo = true;
        $model->bar = '2017-03-18 00:00:00';
        $model->dateAttribute = '2017-03-18 00:00:00';
        $model->datetimeAttribute = null;

        $this->assertTrue($model->isDirty());
        $this->assertTrue($model->isDirty('foo'));
        $this->assertTrue($model->isDirty('bar'));
        $this->assertFalse($model->isDirty('boolAttribute'));
        $this->assertFalse($model->isDirty('dateAttribute'));
        $this->assertTrue($model->isDirty('datetimeAttribute'));
    }

    public function testDirtyOnCastedObjects(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'objectAttribute' => '["one", "two", "three"]',
            'collectionAttribute' => '["one", "two", "three"]',
        ]);
        $model->syncOriginal();

        $model->objectAttribute = ['one', 'two', 'three'];
        $model->collectionAttribute = ['one', 'two', 'three'];

        $this->assertFalse($model->isDirty());
        $this->assertFalse($model->isDirty('objectAttribute'));
        $this->assertFalse($model->isDirty('collectionAttribute'));
    }

    #[TestWith(['{"nested":[]}', '{"nested":{}}', true])]
    #[TestWith(['[]', '{}', true])]
    #[TestWith(['{"value":1}', '{"value":"1"}', true])]
    #[TestWith(['{"nested": {"value": 1}}', '{"nested":{"value":1}}', false])]
    public function testObjectCastDirtyCheckingPreservesJsonTypes(string $original, string $current, bool $dirty): void
    {
        $model = new CastingStub;
        $model->setRawAttributes(['objectAttribute' => $original], sync: true);
        $model->objectAttribute = json_decode($current, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($dirty, $model->isDirty('objectAttribute'));
    }

    public function testDirtyOnCastedArrayObject(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asarrayobjectAttribute' => '{"foo": "bar"}',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(ArrayObject::class, $model->asarrayobjectAttribute);
        $this->assertFalse($model->isDirty('asarrayobjectAttribute'));

        $model->asarrayobjectAttribute = ['foo' => 'bar'];
        $this->assertFalse($model->isDirty('asarrayobjectAttribute'));

        $model->asarrayobjectAttribute = ['foo' => 'baz'];
        $this->assertTrue($model->isDirty('asarrayobjectAttribute'));
    }

    public function testDirtyOnCastedCollection(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'ascollectionAttribute' => '{"foo": "bar"}',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(BaseCollection::class, $model->ascollectionAttribute);
        $this->assertFalse($model->isDirty('ascollectionAttribute'));

        $model->ascollectionAttribute = ['foo' => 'bar'];
        $this->assertFalse($model->isDirty('ascollectionAttribute'));

        $model->ascollectionAttribute = ['foo' => 'baz'];
        $this->assertTrue($model->isDirty('ascollectionAttribute'));
    }

    public function testDirtyOnCastedCustomCollection(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asCustomCollectionAttribute' => '{"bar": "foo"}',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(CustomCollection::class, $model->asCustomCollectionAttribute);
        $this->assertFalse($model->isDirty('asCustomCollectionAttribute'));

        $model->asCustomCollectionAttribute = ['bar' => 'foo'];
        $this->assertFalse($model->isDirty('asCustomCollectionAttribute'));

        $model->asCustomCollectionAttribute = ['baz' => 'foo'];
        $this->assertTrue($model->isDirty('asCustomCollectionAttribute'));
    }

    public function testDirtyOnCastedCustomCollectionAsArray(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asCustomCollectionAsArrayAttribute' => '{"bar": "foo"}',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(CustomCollection::class, $model->asCustomCollectionAsArrayAttribute);
        $this->assertFalse($model->isDirty('asCustomCollectionAsArrayAttribute'));

        $model->asCustomCollectionAsArrayAttribute = ['bar' => 'foo'];
        $this->assertFalse($model->isDirty('asCustomCollectionAsArrayAttribute'));

        $model->asCustomCollectionAsArrayAttribute = ['baz' => 'foo'];
        $this->assertTrue($model->isDirty('asCustomCollectionAsArrayAttribute'));
    }

    public function testDirtyOnCastedStringable(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asStringableAttribute' => 'foo bar',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(Stringable::class, $model->asStringableAttribute);
        $this->assertFalse($model->isDirty('asStringableAttribute'));

        $model->asStringableAttribute = new Stringable('foo bar');
        $this->assertFalse($model->isDirty('asStringableAttribute'));

        $model->asStringableAttribute = new Stringable('foo baz');
        $this->assertTrue($model->isDirty('asStringableAttribute'));
    }

    public function testDirtyOnCastedHtmlString(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asHtmlStringAttribute' => '<div>foo bar</div>',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(HtmlString::class, $model->asHtmlStringAttribute);
        $this->assertFalse($model->isDirty('asHtmlStringAttribute'));

        $model->asHtmlStringAttribute = new HtmlString('<div>foo bar</div>');
        $this->assertFalse($model->isDirty('asHtmlStringAttribute'));

        $model->asHtmlStringAttribute = new Stringable('<div>foo baz</div>');
        $this->assertTrue($model->isDirty('asHtmlStringAttribute'));
    }

    public function testDirtyOnCastedUri(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asUriAttribute' => 'https://www.example.com:1234?query=param&another=value',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(Uri::class, $model->asUriAttribute);
        $this->assertFalse($model->isDirty('asUriAttribute'));

        $model->asUriAttribute = new Uri('https://www.example.com:1234?query=param&another=value');
        $this->assertFalse($model->isDirty('asUriAttribute'));

        $model->asUriAttribute = new Uri('https://www.updated.com:1234?query=param&another=value');
        $this->assertTrue($model->isDirty('asUriAttribute'));
    }

    public function testDirtyOnCastedFluent(): void
    {
        $value = [
            'address' => [
                'street' => 'test_street',
                'city' => 'test_city',
            ],
        ];

        $model = new CastingStub;
        $model->setRawAttributes(['asFluentAttribute' => json_encode($value)]);
        $model->syncOriginal();

        $this->assertInstanceOf(Fluent::class, $model->asFluentAttribute);
        $this->assertFalse($model->isDirty('asFluentAttribute'));

        $model->asFluentAttribute = new Fluent($value);
        $this->assertFalse($model->isDirty('asFluentAttribute'));

        $value['address']['street'] = 'updated_street';
        $model->asFluentAttribute = new Fluent($value);
        $this->assertTrue($model->isDirty('asFluentAttribute'));
    }

    public function testDirtyOnEnumCollectionObject(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asEnumCollectionAttribute' => '["draft", "pending"]',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(BaseCollection::class, $model->asEnumCollectionAttribute);
        $this->assertFalse($model->isDirty('asEnumCollectionAttribute'));

        $model->asEnumCollectionAttribute = ['draft', 'pending'];
        $this->assertFalse($model->isDirty('asEnumCollectionAttribute'));

        $model->asEnumCollectionAttribute = ['draft', 'done'];
        $this->assertTrue($model->isDirty('asEnumCollectionAttribute'));
    }

    public function testDirtyOnCustomEnumCollectionObject(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asCustomEnumCollectionAttribute' => '["draft", "pending"]',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(BaseCollection::class, $model->asCustomEnumCollectionAttribute);
        $this->assertFalse($model->isDirty('asCustomEnumCollectionAttribute'));

        $model->asCustomEnumCollectionAttribute = ['draft', 'pending'];
        $this->assertFalse($model->isDirty('asCustomEnumCollectionAttribute'));

        $model->asCustomEnumCollectionAttribute = ['draft', 'done'];
        $this->assertTrue($model->isDirty('asCustomEnumCollectionAttribute'));
    }

    public function testDirtyOnEnumArrayObject(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asEnumArrayObjectAttribute' => '["draft", "pending"]',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(ArrayObject::class, $model->asEnumArrayObjectAttribute);
        $this->assertFalse($model->isDirty('asEnumArrayObjectAttribute'));

        $model->asEnumArrayObjectAttribute = ['draft', 'pending'];
        $this->assertFalse($model->isDirty('asEnumArrayObjectAttribute'));

        $model->asEnumArrayObjectAttribute = ['draft', 'done'];
        $this->assertTrue($model->isDirty('asEnumArrayObjectAttribute'));
    }

    public function testDirtyOnCustomEnumArrayObjectUsing(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asCustomEnumArrayObjectAttribute' => '["draft", "pending"]',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(ArrayObject::class, $model->asCustomEnumArrayObjectAttribute);
        $this->assertFalse($model->isDirty('asCustomEnumArrayObjectAttribute'));

        $model->asCustomEnumArrayObjectAttribute = ['draft', 'pending'];
        $this->assertFalse($model->isDirty('asCustomEnumArrayObjectAttribute'));

        $model->asCustomEnumArrayObjectAttribute = ['draft', 'done'];
        $this->assertTrue($model->isDirty('asCustomEnumArrayObjectAttribute'));
    }

    public function testHasCastsOnEnumAttribute(): void
    {
        $model = new EnumCastingStub;
        $this->assertTrue($model->hasCast('enumAttribute', StringStatus::class));
    }

    public function testCleanAttributes(): void
    {
        $model = new ModelStub(['foo' => '1', 'bar' => 2, 'baz' => 3]);
        $model->syncOriginal();
        $model->foo = 1;
        $model->bar = 20;
        $model->baz = 30;

        $this->assertFalse($model->isClean());
        $this->assertTrue($model->isClean('foo'));
        $this->assertFalse($model->isClean('bar'));
        $this->assertFalse($model->isClean('foo', 'bar'));
        $this->assertFalse($model->isClean(['foo', 'bar']));
    }

    public function testANullAttributeListAsksAboutEveryAttribute(): void
    {
        $model = new ModelStub(['foo' => '1', 'bar' => 2]);
        $model->syncOriginal();
        $model->bar = 20;
        $model->syncChanges();

        $this->assertTrue($model->isDirty(null));
        $this->assertFalse($model->isClean(null));
        $this->assertTrue($model->wasChanged(null));
    }

    public function testCleanWhenFloatUpdateAttribute(): void
    {
        // test is equivalent
        $model = new ModelStub(['castedFloat' => 8 - 6.4]);
        $model->syncOriginal();
        $model->castedFloat = 1.6;
        $this->assertTrue($model->originalIsEquivalent('castedFloat'));

        // test is not equivalent
        $model = new ModelStub(['castedFloat' => 5.6]);
        $model->syncOriginal();
        $model->castedFloat = 5.5;
        $this->assertFalse($model->originalIsEquivalent('castedFloat'));
    }

    public function testCalculatedAttributes(): void
    {
        $model = new ModelStub;
        $model->password = 'secret';
        $attributes = $model->getAttributes();

        // ensure password attribute was not set to null
        $this->assertArrayNotHasKey('password', $attributes);
        $this->assertSame('******', $model->password);

        $hash = 'e5e9fa1ba31ecd1ae84f75caaa474f3a663f05f4';

        $this->assertEquals($hash, $attributes['password_hash']);
        $this->assertEquals($hash, $model->password_hash);
    }

    public function testArrayAccessToAttributes(): void
    {
        $model = new ModelStub(['attributes' => 1, 'connection' => 2, 'table' => 3]);
        unset($model['table']);

        $this->assertTrue(isset($model['attributes']));
        $this->assertEquals(1, $model['attributes']);
        $this->assertTrue(isset($model['connection']));
        $this->assertEquals(2, $model['connection']);
        $this->assertFalse(isset($model['table']));
        $this->assertEquals(null, $model['table']);
        $this->assertFalse(isset($model['with']));
    }

    public function testArrayAccessToIntegerOffsets(): void
    {
        $model = new ModelStub;

        $this->assertFalse(isset($model[0]));
        $this->assertNull($model[0]);

        $model[0] = 'zero';
        $model[1] = 'one';

        $this->assertTrue(isset($model[0]));
        $this->assertSame('zero', $model[0]);
        $this->assertSame(['one' => 'zero'], (new Collection([$model]))->pluck([0], [1])->all());

        $model->exists = true;
        $this->assertFalse(isset($model[2]));
    }

    public function testOnly(): void
    {
        $model = new ModelStub;
        $model->first_name = 'taylor';
        $model->last_name = 'otwell';
        $model->project = 'laravel';

        $this->assertEquals(['project' => 'laravel'], $model->only('project'));
        $this->assertEquals(['first_name' => 'taylor', 'last_name' => 'otwell'], $model->only('first_name', 'last_name'));
        $this->assertEquals(['first_name' => 'taylor', 'last_name' => 'otwell'], $model->only(['first_name', 'last_name']));
    }

    public function testExcept(): void
    {
        $model = new ModelStub;
        $model->first_name = 'taylor';
        $model->last_name = 'otwell';
        $model->project = 'laravel';

        $this->assertEquals(['first_name' => 'taylor', 'last_name' => 'otwell'], $model->except('project'));
        $this->assertEquals(['project' => 'laravel'], $model->except('first_name', 'last_name'));
        $this->assertEquals(['project' => 'laravel'], $model->except(['first_name', 'last_name']));
    }

    public function testNewInstanceReturnsNewInstanceWithAttributesSet(): void
    {
        $model = new ModelStub;
        $instance = $model->newInstance(['name' => 'taylor']);
        $this->assertInstanceOf(ModelStub::class, $instance);
        $this->assertSame('taylor', $instance->name);
    }

    public function testNewInstanceReturnsNewInstanceWithTableSet(): void
    {
        $model = new ModelStub;
        $model->setTable('test');
        $newInstance = $model->newInstance();

        $this->assertSame('test', $newInstance->getTable());
    }

    public function testNewInstanceReturnsNewInstanceWithMergedCasts(): void
    {
        $model = new ModelStub;
        $model->mergeCasts(['foo' => 'date']);
        $newInstance = $model->newInstance();

        $this->assertArrayHasKey('foo', $newInstance->getCasts());
        $this->assertSame('date', $newInstance->getCasts()['foo']);
    }

    public function testCreateMethodSavesNewModel(): void
    {
        $_SERVER['__eloquent.saved'] = false;
        $model = SaveStub::create(['name' => 'taylor']);
        $this->assertTrue($_SERVER['__eloquent.saved']);
        $this->assertSame('taylor', $model->name);
    }

    public function testMakeMethodDoesNotSaveNewModel(): void
    {
        $_SERVER['__eloquent.saved'] = false;
        $model = SaveStub::make(['name' => 'taylor']);
        $this->assertFalse($_SERVER['__eloquent.saved']);
        $this->assertSame('taylor', $model->name);
    }

    public function testForceCreateMethodSavesNewModelWithGuardedAttributes(): void
    {
        $_SERVER['__eloquent.saved'] = false;
        $model = SaveStub::forceCreate(['id' => 21]);
        $this->assertTrue($_SERVER['__eloquent.saved']);
        $this->assertEquals(21, $model->id);
    }

    public function testRefreshForUpdateUsesLockForUpdate(): void
    {
        $model = $this->getMockBuilder(ModelStub::class)->onlyMethods(['newQueryWithoutScopes', 'load'])->getMock();
        $model->exists = true;
        $model->setRawAttributes(['id' => 1, 'name' => 'Taylor'], true);

        $freshModel = new ModelStub;
        $freshModel->setRawAttributes(['id' => 1, 'name' => 'Abigail']);

        $query = Double::for($this->newBuilder()->setModel($model))->passthru();
        $model->expects($this->once())->method('newQueryWithoutScopes')->willReturn($query);
        $query->expects('firstOrFail')->returns($freshModel);
        $model->expects($this->once())->method('load')->with([])->willReturnSelf();

        $result = $model->refreshForUpdate();

        $this->assertSame($model, $result);
        $this->assertSame('Abigail', $model->name);
        $this->assertEmpty($model->getDirty());
        $this->assertSame('Abigail', $model->getOriginal('name'));
        $this->assertTrue($query->getQuery()->lock);
        $this->assertTrue($query->getQuery()->useWritePdo);
        $this->assertSame('select * from "stub" where "id" = ?', $query->toSql());
        $this->assertSame([1], $query->getBindings());
    }

    public function testWithoutMethodRemovesEagerLoadedRelationshipCorrectly(): void
    {
        $model = new WithoutRelationStub;
        $this->addMockConnection($model);
        $instance = $model->newInstance()->newQuery()->without('foo');
        $this->assertEmpty($instance->getEagerLoads());
    }

    public function testWithOnlyMethodLoadsRelationshipCorrectly(): void
    {
        $model = new WithoutRelationStub;
        $this->addMockConnection($model);
        $instance = $model->newInstance()->newQuery()->withOnly('taylor');
        $this->assertNotNull($instance->getEagerLoads()['taylor']);
        $this->assertArrayNotHasKey('foo', $instance->getEagerLoads());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testEagerLoadingWithColumns(bool $useArray): void
    {
        $instance = $useArray
            ? WithoutRelationStub::with(['foo:bar,baz', 'hadi'])
            : WithoutRelationStub::with('foo:bar,baz', 'hadi');
        $this->assertNotNull($instance->getEagerLoads()['hadi']);
        $this->assertNotNull($instance->getEagerLoads()['foo']);
        $closure = $instance->getEagerLoads()['foo'];

        $builder = $this->newBuilder()->select('id');
        $closure($builder);

        $this->assertSame('select "bar", "baz"', $builder->toSql());
    }

    public function testWithWhereHasWithSpecificColumns(): void
    {
        $model = new WithWhereHasStub;
        $instance = $model->newInstance()->newQuery()->withWhereHas('foo:diaa,fares');
        $this->assertNotNull($instance->getEagerLoads()['foo']);
        $closure = $instance->getEagerLoads()['foo'];

        $builder = $this->newBuilder()->select('id');
        $closure($builder);

        $this->assertSame('select "diaa", "fares"', $builder->toSql());
    }

    public function testWithWhereHasWorksInNestedQuery(): void
    {
        $model = new WithWhereHasStub;
        $instance = $model->newInstance()->newQuery()->where(fn (Builder $q) => $q->withWhereHas('foo:diaa,fares'));
        $this->assertNotNull($instance->getEagerLoads()['foo']);
        $closure = $instance->getEagerLoads()['foo'];

        $builder = $this->newBuilder()->select('id');
        $closure($builder);

        $this->assertSame('select "diaa", "fares"', $builder->toSql());
    }

    public function testSaveRejectsFalseFromSavingListener(): void
    {
        $model = $this->getMockBuilder(ModelStub::class)->onlyMethods(['newModelQuery'])->getMock();
        $query = $this->newBuilder();
        $model->expects($this->once())->method('newModelQuery')->willReturn($query);
        $events = new EventDispatcher;
        $events->listen('eloquent.saving: ' . $model::class, fn (): bool => false);
        $model::setEventDispatcher($events);
        $model->exists = true;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must return nothing');
        $model->save();
    }

    public function testUpdateRejectsFalseFromUpdatingListener(): void
    {
        $model = $this->getMockBuilder(ModelStub::class)->onlyMethods(['newModelQuery'])->getMock();
        $query = $this->newBuilder();
        $model->expects($this->once())->method('newModelQuery')->willReturn($query);
        $events = new EventDispatcher;
        $events->listen('eloquent.updating: ' . $model::class, fn (): bool => false);
        $model::setEventDispatcher($events);
        $model->exists = true;
        $model->foo = 'bar';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must return nothing');
        $model->save();
    }

    public function testEventsCanBeFiredWithCustomEventObjects(): void
    {
        $model = $this->getMockBuilder(EventObjectStub::class)->onlyMethods(['newModelQuery'])->getMock();
        $query = $this->newBuilder();
        $model->expects($this->once())->method('newModelQuery')->willReturn($query);
        $events = new EventDispatcher;
        $events->listen(SavingEventStub::class, fn (): bool => false);
        $model::setEventDispatcher($events);
        $model->exists = true;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must return nothing');
        $model->save();
    }

    public function testTimestampsAreReturnedAsObjects(): void
    {
        $model = new class extends DateModelStub {
            public function getDateFormat(): string
            {
                return 'Y-m-d';
            }
        };
        $model->setRawAttributes([
            'created_at' => '2012-12-04',
            'updated_at' => '2012-12-05',
        ]);

        $this->assertSame(CarbonImmutable::class, $model->created_at::class);
        $this->assertSame(CarbonImmutable::class, $model->updated_at::class);
    }

    public function testTimestampsAreReturnedAsObjectsFromPlainDatesAndTimestamps(): void
    {
        $model = new class extends DateModelStub {
            public function getDateFormat(): string
            {
                return 'Y-m-d H:i:s';
            }
        };
        $model->setRawAttributes([
            'created_at' => '2012-12-04',
            'updated_at' => $this->currentTime(),
        ]);

        $this->assertSame(CarbonImmutable::class, $model->created_at::class);
        $this->assertSame(CarbonImmutable::class, $model->updated_at::class);
    }

    public function testToArrayWithNullUpdatedAt(): void
    {
        $model = new class extends Model {
            public const ?string CREATED_AT = 'create_time';

            public const ?string UPDATED_AT = null;

            protected ?string $dateFormat = 'Y-m-d H:i:s';
        };
        $model->setRawAttributes(['id' => 1, 'create_time' => '2026-11-12 12:00:00']);

        $this->assertSame(['create_time', null], $model->getDates());
        $this->assertSame([
            'id' => 1,
            'create_time' => '2026-11-12T12:00:00.000000Z',
        ], $model->toArray());
    }

    public function testDateSerializationCallsCustomJsonOnACopy(): void
    {
        $date = new class('2026-01-02') extends CarbonImmutable {
            public int $calls = 0;

            /**
             * Include the invocation count in the custom date representation.
             */
            public function toJSON(): string
            {
                return 'custom-' . ++$this->calls;
            }
        };
        $model = new class extends Model {
            /**
             * Return the date as supplied by the driver.
             */
            protected function asDateTime(mixed $value): CarbonInterface
            {
                return $value;
            }
        };
        $model->setRawAttributes(['created_at' => $date]);

        $this->assertSame(['created_at' => 'custom-1'], $model->toArray());
        $this->assertSame(0, $date->calls);
    }

    public function testTimestampsAreReturnedAsObjectsOnCreate(): void
    {
        $timestamps = [
            'created_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now(),
        ];
        $model = new DateModelStub;
        $this->useInMemoryConnection();
        $instance = $model->newInstance($timestamps);
        $this->assertSame(CarbonImmutable::class, $instance->updated_at::class);
        $this->assertSame(CarbonImmutable::class, $instance->created_at::class);
    }

    public function testDateTimeAttributesReturnNullIfSetToNull(): void
    {
        $timestamps = [
            'created_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now(),
        ];
        $model = new DateModelStub;
        $this->useInMemoryConnection();
        $instance = $model->newInstance($timestamps);

        $instance->created_at = null;
        $this->assertNull($instance->created_at);
    }

    public function testTimestampsAreCreatedFromStringsAndIntegers(): void
    {
        $model = new DateModelStub;
        $model->created_at = '2013-05-22 00:00:00';
        $this->assertSame(CarbonImmutable::class, $model->created_at::class);

        $model = new DateModelStub;
        $model->created_at = $this->currentTime();
        $this->assertSame(CarbonImmutable::class, $model->created_at::class);

        $model = new DateModelStub;
        $model->created_at = 0;
        $this->assertSame(CarbonImmutable::class, $model->created_at::class);

        $model = new DateModelStub;
        $model->created_at = '2012-01-01';
        $this->assertSame(CarbonImmutable::class, $model->created_at::class);
    }

    public function testFromDateTime(): void
    {
        $model = new ModelStub;

        $value = CarbonImmutable::parse('2015-04-17 22:59:01');
        $this->assertSame('2015-04-17 22:59:01', $model->fromDateTime($value));

        $value = new DateTime('2015-04-17 22:59:01');
        $this->assertInstanceOf(DateTime::class, $value);
        $this->assertInstanceOf(DateTimeInterface::class, $value);
        $this->assertSame('2015-04-17 22:59:01', $model->fromDateTime($value));

        $value = new DateTimeImmutable('2015-04-17 22:59:01');
        $this->assertInstanceOf(DateTimeImmutable::class, $value);
        $this->assertInstanceOf(DateTimeInterface::class, $value);
        $this->assertSame('2015-04-17 22:59:01', $model->fromDateTime($value));

        $value = '2015-04-17 22:59:01';
        $this->assertSame('2015-04-17 22:59:01', $model->fromDateTime($value));

        $value = '2015-04-17';
        $this->assertSame('2015-04-17 00:00:00', $model->fromDateTime($value));

        $value = '2015-4-17';
        $this->assertSame('2015-04-17 00:00:00', $model->fromDateTime($value));

        $value = '1429311541';
        $this->assertSame('2015-04-17 22:59:01', $model->fromDateTime($value));

        $this->assertNull($model->fromDateTime(null));
    }

    public function testFromDateTimeMilliseconds(): void
    {
        $model = new class extends DateModelStub {
            public function getDateFormat(): string
            {
                return 'Y-m-d H:s.vi';
            }
        };
        $model->setRawAttributes([
            'created_at' => '2012-12-04 22:59.32130',
        ]);

        $this->assertSame(CarbonImmutable::class, $model->created_at::class);
        $this->assertSame('22:30:59.321000', $model->created_at->format('H:i:s.u'));
    }

    public function testInsertProcess(): void
    {
        $connection = $this->newStubConnection();
        $events = $this->recordEvents();

        $model = new ModelStub;
        $model->name = 'taylor';
        $model->save();
        $this->assertSame(1, $model->id);
        $this->assertTrue($model->exists);
        $this->assertSame('taylor', $connection->scalar('select "name" from "stub" where "id" = 1'));
        $this->assertSame(['eloquent.saving', 'eloquent.creating', 'eloquent.created', 'eloquent.saved'], $events->getArrayCopy());

        $model = new ModelStub;
        $model->setIncrementing(false);
        $model->name = 'taylor';
        $model->save();
        $this->assertNull($model->id);
        $this->assertTrue($model->exists);
        $this->assertSame(2, $connection->table('stub')->count());
    }

    #[TestWith([['tags' => ['api'], 'tenant_id' => 42], 'insert into "stub" ("tags", "tenant_id") values (?, ?)', [['api'], 42]])]
    #[TestWith([['labels' => ['region' => 'eu']], 'insert into "stub" ("labels") values (?)', [['region' => 'eu']]])]
    #[TestWith([['tags' => [], 'labels' => ['region' => 'eu']], 'insert into "stub" ("labels", "tags") values (?, ?)', [['region' => 'eu'], []]])]
    #[TestWith([['name' => 'taylor'], 'insert into "stub" ("name") values (?)', ['taylor']])]
    public function testNonIncrementingModelInsertsOneRow(array $attributes, string $sql, array $bindings): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getWritableName')->returns('testing');
        $grammar = new Grammar($connection);
        $processor = new Processor;
        $connection->allows('query')->resolves(
            fn () => new BaseBuilder($connection, $grammar, $processor)
        );
        $connection->expects('insert')->with($sql, $bindings)->returns(true);

        Model::setConnectionResolver($resolver = Double::for(ConnectionResolverInterface::class)->strict());
        $resolver->allows('connection')->returns($connection);

        $model = new class extends ModelStub {
            public bool $incrementing = false;

            public bool $timestamps = false;
        };

        $created = $model->newQuery()->create($attributes);

        $this->assertSame($attributes, $created->getAttributes());
        $this->assertTrue($created->exists);
        $this->assertTrue($created->wasRecentlyCreated);
        $this->assertFalse($created->isDirty());
    }

    public function testNonIncrementingModelWithoutAttributesDoesNotInsert(): void
    {
        $model = $this->getMockBuilder(ModelStub::class)->onlyMethods(['newModelQuery'])->getMock();
        $model->setConnection('testing');
        $model->setIncrementing(false);
        $model->timestamps = false;
        $baseQuery = Double::for(BaseBuilder::class)->strict();
        $baseQuery->expects('insert')->never();
        $query = new Builder($baseQuery);
        $model->expects($this->once())->method('newModelQuery')->willReturn($query);

        try {
            $model->save();
            $this->fail('Expected the insert to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('without attributes', $exception->getMessage());
        }
        $this->assertFalse($model->exists);
        $this->assertFalse($model->wasRecentlyCreated);
    }

    public function testInsertRejectsFalseFromCreatingListener(): void
    {
        $connection = $this->newStubConnection();
        $events = new EventDispatcher;
        $events->listen('eloquent.creating: ' . ModelStub::class, fn (): bool => false);
        Model::setEventDispatcher($events);

        $model = new ModelStub;
        $model->name = 'taylor';

        try {
            $model->save();
            $this->fail('Expected the insert to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('must return nothing', $exception->getMessage());
        }
        $this->assertFalse($model->exists);
        $this->assertSame(0, $connection->table('stub')->count());
    }

    public function testInsertOrIgnoreProcessWithIncrementing(): void
    {
        $connection = $this->newStubConnection();
        $events = $this->recordEvents();

        $model = new ModelStub;
        $model->name = 'taylor';

        $this->assertTrue($model->saveOrIgnore());
        $this->assertSame(1, $model->id);
        $this->assertTrue($model->exists);
        $this->assertTrue($model->wasRecentlyCreated);
        $this->assertSame(1, $connection->table('stub')->count());
        $this->assertSame(['eloquent.saving', 'eloquent.creating', 'eloquent.created', 'eloquent.saved'], $events->getArrayCopy());
    }

    public function testInsertOrIgnoreProcessWithConflict(): void
    {
        $connection = $this->newStubConnection(unique: true);
        $connection->table('stub')->insert(['name' => 'taylor']);
        $events = $this->recordEvents();

        $model = new ModelStub;
        $model->name = 'taylor';

        $this->assertFalse($model->saveOrIgnore());
        $this->assertFalse($model->exists);
        $this->assertFalse($model->wasRecentlyCreated);
        $this->assertSame(1, $connection->table('stub')->count());
        $this->assertSame(['eloquent.saving', 'eloquent.creating'], $events->getArrayCopy());
    }

    public function testInsertOrIgnoreProcessWithNonIncrementing(): void
    {
        $connection = $this->newStubConnection();
        $events = $this->recordEvents();

        $model = new ModelStub;
        $model->setIncrementing(false);
        $model->name = 'taylor';

        $this->assertTrue($model->saveOrIgnore());
        $this->assertNull($model->id);
        $this->assertTrue($model->exists);
        $this->assertTrue($model->wasRecentlyCreated);
        $this->assertSame(1, $connection->table('stub')->count());
        $this->assertSame(['eloquent.saving', 'eloquent.creating', 'eloquent.created', 'eloquent.saved'], $events->getArrayCopy());
    }

    public function testInsertOrIgnoreProcessWithNamedUnique(): void
    {
        $connection = $this->newStubConnection(unique: true);
        $connection->table('stub')->insert(['name' => 'taylor']);
        $events = $this->recordEvents();

        $model = new ModelStub;
        $model->name = 'taylor';

        $this->assertFalse($model->saveOrIgnore(uniqueBy: ['name']));
        $this->assertFalse($model->exists);
        $this->assertFalse($model->wasRecentlyCreated);
        $this->assertSame(1, $connection->table('stub')->count());
        $this->assertSame(['eloquent.saving', 'eloquent.creating'], $events->getArrayCopy());
    }

    #[TestWith([true, ['tags' => ['api'], 'name' => 'taylor'], ['name'], 'insert into "stub" ("name", "tags") values (?, ?) on conflict ("name") do nothing returning "id"', ['taylor', ['api']]])]
    #[TestWith([false, ['tags' => ['api'], 'name' => 'taylor'], ['name'], 'insert into "stub" ("name", "tags") values (?, ?) on conflict ("name") do nothing returning 1', ['taylor', ['api']]])]
    #[TestWith([false, ['tags' => [], 'labels' => ['region' => 'eu']], ['labels'], 'insert into "stub" ("labels", "tags") values (?, ?) on conflict ("labels") do nothing returning 1', [['region' => 'eu'], []]])]
    #[TestWith([true, ['name' => 'taylor'], ['name'], 'insert into "stub" ("name") values (?) on conflict ("name") do nothing returning "id"', ['taylor']])]
    public function testInsertOrIgnorePreservesOneModelRow(bool $incrementing, array $attributes, array $uniqueBy, string $sql, array $bindings): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getWritableName')->returns('testing');
        $grammar = new PostgresGrammar($connection);
        $processor = new Processor;
        $connection->allows('query')->resolves(
            fn () => new BaseBuilder($connection, $grammar, $processor)
        );
        if (! $incrementing) {
            $connection->expects('raw')->with(1)->returns(new Expression(1));
        }
        $connection->expects('selectFromWriteConnection')
            ->with($sql, $bindings)->returns([(object) ($incrementing ? ['id' => 1] : ['?column?' => 1])]);
        $connection->expects('recordsHaveBeenModified')->with(true);

        Model::setConnectionResolver($resolver = Double::for(ConnectionResolverInterface::class)->strict());
        $resolver->allows('connection')->returns($connection);

        $model = new class($attributes) extends ModelStub {
            public bool $timestamps = false;
        };
        $model->setIncrementing($incrementing);

        $this->assertTrue($model->saveOrIgnore(uniqueBy: $uniqueBy));
        $this->assertSame($incrementing ? 1 : null, $model->getKey());
        $this->assertTrue($model->exists);
        $this->assertTrue($model->wasRecentlyCreated);
    }

    public function testInsertOrIgnoreThrowsOnExistingModel(): void
    {
        $this->expectException(LogicException::class);

        $model = new ModelStub;
        $model->exists = true;
        $model->saveOrIgnore();
    }

    public function testInsertOrIgnoreThrowsWithoutAttributes(): void
    {
        $model = $this->getMockBuilder(ModelStub::class)
            ->onlyMethods(['newModelQuery', 'updateTimestamps'])
            ->getMock();
        $query = Double::for(Builder::class)->strict();
        $model->expects($this->once())->method('newModelQuery')->willReturn($query);
        $model->expects($this->once())->method('updateTimestamps');

        $model::setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $events->expects('dispatchBefore')->with('eloquent.saving: ' . $model::class, Argument::same($model));
        $events->expects('dispatchBefore')->with('eloquent.creating: ' . $model::class, Argument::same($model));

        $this->expectExceptionObject(new LogicException('Cannot use saveOrIgnore on a model without attributes.'));

        $model->saveOrIgnore();
    }

    public function testPushNoRelations(): void
    {
        $this->newStubConnection();

        $model = new ModelStub;
        $model->name = 'taylor';

        $model->push();
        $this->assertEquals(1, $model->id);
        $this->assertTrue($model->exists);
    }

    public function testPushEmptyOneRelation(): void
    {
        $this->newStubConnection();

        $model = new ModelStub;
        $model->name = 'taylor';
        $model->setRelation('relationOne', null);

        $model->push();
        $this->assertEquals(1, $model->id);
        $this->assertTrue($model->exists);
        $this->assertNull($model->relationOne);
    }

    public function testPushOneRelation(): void
    {
        $this->newStubConnection();

        $related1 = new ModelStub;
        $related1->name = 'related1';

        $model = new ModelStub;
        $model->name = 'taylor';
        $model->setRelation('relationOne', $related1);

        $model->push();
        $this->assertEquals(1, $model->id);
        $this->assertTrue($model->exists);
        $this->assertEquals(2, $model->relationOne->id);
        $this->assertTrue($model->relationOne->exists);
        $this->assertEquals(2, $related1->id);
        $this->assertTrue($related1->exists);
    }

    public function testPushEmptyManyRelation(): void
    {
        $this->newStubConnection();

        $model = new ModelStub;
        $model->name = 'taylor';
        $model->setRelation('relationMany', new Collection([]));

        $model->push();
        $this->assertEquals(1, $model->id);
        $this->assertTrue($model->exists);
        $this->assertCount(0, $model->relationMany);
    }

    public function testPushManyRelation(): void
    {
        $this->newStubConnection();

        $related1 = new ModelStub;
        $related1->name = 'related1';

        $related2 = new ModelStub;
        $related2->name = 'related2';

        $model = new ModelStub;
        $model->name = 'taylor';
        $model->setRelation('relationMany', new Collection([$related1, $related2]));

        $model->push();
        $this->assertEquals(1, $model->id);
        $this->assertTrue($model->exists);
        $this->assertCount(2, $model->relationMany);
        $this->assertEquals([2, 3], $model->relationMany->pluck('id')->all());
    }

    public function testPushCircularRelations(): void
    {
        $parent = new RecursiveRelationshipsStub(['id' => 1, 'parent_id' => null]);
        $lastId = $parent->id;
        $parent->setRelation('self', $parent);

        $children = new Collection;
        for ($count = 0; $count < 2; ++$count) {
            $child = new RecursiveRelationshipsStub(['id' => ++$lastId, 'parent_id' => $parent->id]);
            $child->setRelation('parent', $parent);
            $child->setRelation('self', $child);
            $children->push($child);
        }
        $parent->setRelation('children', $children);

        $parent->push();

        $this->assertSame(1, $parent->saves);
        foreach ($children as $child) {
            $this->assertSame(1, $child->saves);
        }
    }

    public function testGetAndSetTableOperations(): void
    {
        $model = new ModelStub;
        $this->assertSame('stub', $model->getTable());
        $model->setTable('foo');
        $this->assertSame('foo', $model->getTable());
    }

    public function testGetKeyReturnsValueOfPrimaryKey(): void
    {
        $model = new ModelStub;
        $model->id = 1;
        $this->assertEquals(1, $model->getKey());
        $this->assertSame('id', $model->getKeyName());
    }

    public function testConnectionManagement(): void
    {
        $db = new DB;
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'foo');
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'bar');
        $db->bootEloquent();
        $foo = $db->getConnection('foo');
        $bar = $db->getConnection('bar');
        $model = new ModelStub;

        $retval = $model->setConnection('foo');
        $this->assertSame($model, $retval);
        $this->assertSame('foo', $model->getConnectionName());
        $this->assertSame($foo, $model->getConnection());

        $this->assertSame($bar, $model->setConnection('bar')->getConnection());
    }

    #[TestWith(['Foo'])]
    #[TestWith([ConnectionName::Foo])]
    #[TestWith([ConnectionNameBacked::Foo])]
    public function testConnectionEnums(string|UnitEnum $connectionName): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        ModelStub::setConnectionResolver($resolver);
        $model = new ModelStub;

        $retval = $model->setConnection($connectionName);
        $this->assertEquals($retval, $model);
        $this->assertSame('Foo', $model->getConnectionName());

        $mockConnection = Double::for(Connection::class)->strict();
        $resolver->expects('connection')->with('Foo')->returns($mockConnection);

        $this->assertSame($mockConnection, $model->getConnection());
    }

    public function testIntegerBackedConnectionEnumIsExposedAsAString(): void
    {
        $model = new ModelStub;

        $model->setConnection(IntegerBackedConnectionName::Zero);

        $this->assertSame('0', $model->getConnectionName());
    }

    public function testToArray(): void
    {
        $model = new ModelStub;
        $model->name = 'foo';
        $model->age = null;
        $model->password = 'password1';
        $model->setHidden(['password']);
        $model->setRelation('names', new BaseCollection([
            new ModelStub(['bar' => 'baz']), new ModelStub(['bam' => 'boom']),
        ]));
        $model->setRelation('partner', new ModelStub(['name' => 'abby']));
        $model->setRelation('group', null);
        $model->setRelation('unsupported', 'skip this value');
        $model->setRelation('multi', new BaseCollection);
        $array = $model->toArray();

        $this->assertIsArray($array);
        $this->assertSame('foo', $array['name']);
        $this->assertSame('baz', $array['names'][0]['bar']);
        $this->assertSame('boom', $array['names'][1]['bam']);
        $this->assertSame('abby', $array['partner']['name']);
        $this->assertNull($array['group']);
        $this->assertArrayNotHasKey('unsupported', $array);
        $this->assertSame([], $array['multi']);
        $this->assertFalse(isset($array['password']));

        $model->setAppends(['appendable']);
        $array = $model->toArray();
        $this->assertSame('appended', $array['appendable']);
    }

    public function testToArrayWithCircularRelations(): void
    {
        $parent = new RecursiveRelationshipsStub(['id' => 1, 'parent_id' => null]);
        $lastId = $parent->id;
        $parent->setRelation('self', $parent);

        $children = new Collection;
        for ($count = 0; $count < 2; ++$count) {
            $child = new RecursiveRelationshipsStub(['id' => ++$lastId, 'parent_id' => $parent->id]);
            $child->setRelation('parent', $parent);
            $child->setRelation('self', $child);
            $children->push($child);
        }
        $parent->setRelation('children', $children);

        try {
            $this->assertSame(
                [
                    'id' => 1,
                    'parent_id' => null,
                    'self' => ['id' => 1, 'parent_id' => null],
                    'children' => [
                        [
                            'id' => 2,
                            'parent_id' => 1,
                            'parent' => ['id' => 1, 'parent_id' => null],
                            'self' => ['id' => 2, 'parent_id' => 1],
                        ],
                        [
                            'id' => 3,
                            'parent_id' => 1,
                            'parent' => ['id' => 1, 'parent_id' => null],
                            'self' => ['id' => 3, 'parent_id' => 1],
                        ],
                    ],
                ],
                $parent->toArray()
            );
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage());
        }
    }

    public function testGetQueueableRelationsWithCircularRelations(): void
    {
        $parent = new RecursiveRelationshipsStub(['id' => 1, 'parent_id' => null]);
        $lastId = $parent->id;
        $parent->setRelation('self', $parent);

        $children = new Collection;
        for ($count = 0; $count < 2; ++$count) {
            $child = new RecursiveRelationshipsStub(['id' => ++$lastId, 'parent_id' => $parent->id]);
            $child->setRelation('parent', $parent);
            $child->setRelation('self', $child);
            $children->push($child);
        }
        $parent->setRelation('children', $children);

        try {
            $this->assertSame(
                [
                    'self',
                    'children',
                    'children.parent',
                    'children.self',
                ],
                $parent->getQueueableRelations()
            );
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage());
        }
    }

    public function testVisibleCreatesArrayWhitelist(): void
    {
        $model = new ModelStub;
        $model->setVisible(['name']);
        $model->name = 'Taylor';
        $model->age = 26;
        $array = $model->toArray();

        $this->assertEquals(['name' => 'Taylor'], $array);
    }

    public function testHiddenCanAlsoExcludeRelationships(): void
    {
        $model = new ModelStub;
        $model->name = 'Taylor';
        $model->setRelation('foo', ['bar']);
        $model->setHidden(['foo', 'list_items', 'password']);
        $array = $model->toArray();

        $this->assertEquals(['name' => 'Taylor'], $array);
    }

    public function testGetArrayableRelationsFunctionExcludeHiddenRelationships(): void
    {
        $model = new ModelStub;

        $class = new ReflectionClass($model);
        $method = $class->getMethod('getArrayableRelations');

        $model->setRelation('foo', ['bar']);
        $model->setRelation('bam', ['boom']);
        $model->setHidden(['foo']);

        $array = $method->invokeArgs($model, []);

        $this->assertSame(['bam' => ['boom']], $array);
    }

    public function testToArraySnakeAttributes(): void
    {
        $model = new ModelStub;
        $model->setRelation('namesList', new BaseCollection([
            new ModelStub(['bar' => 'baz']), new ModelStub(['bam' => 'boom']),
        ]));
        $array = $model->toArray();

        $this->assertSame('baz', $array['names_list'][0]['bar']);
        $this->assertSame('boom', $array['names_list'][1]['bam']);

        $model = new CamelStub;
        $model->setRelation('namesList', new BaseCollection([
            new ModelStub(['bar' => 'baz']), new ModelStub(['bam' => 'boom']),
        ]));
        $array = $model->toArray();

        $this->assertSame('baz', $array['namesList'][0]['bar']);
        $this->assertSame('boom', $array['namesList'][1]['bam']);
    }

    public function testToArrayUsesMutators(): void
    {
        $model = new ModelStub;
        $model->list_items = [1, 2, 3];
        $array = $model->toArray();

        $this->assertEquals([1, 2, 3], $array['list_items']);
    }

    public function testHidden(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar', 'id' => 'baz']);
        $model->setHidden(['age', 'id']);
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
    }

    public function testMergeHiddenMergesHidden(): void
    {
        $model = new HiddenStub;

        $hiddenCount = count($model->getHidden());
        $this->assertContains('foo', $model->getHidden());

        $model->mergeHidden(['bar']);
        $this->assertCount($hiddenCount + 1, $model->getHidden());
        $this->assertContains('bar', $model->getHidden());
    }

    public function testVisible(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar', 'id' => 'baz']);
        $model->setVisible(['name', 'id']);
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
    }

    public function testMergeVisibleMergesVisible(): void
    {
        $model = new VisibleStub;

        $visibleCount = count($model->getVisible());
        $this->assertContains('foo', $model->getVisible());

        $model->mergeVisible(['bar']);
        $this->assertCount($visibleCount + 1, $model->getVisible());
        $this->assertContains('bar', $model->getVisible());
    }

    public function testDynamicHidden(): void
    {
        $model = new DynamicHiddenStub(['name' => 'foo', 'age' => 'bar', 'id' => 'baz']);
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
    }

    public function testWithHidden(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar', 'id' => 'baz']);
        $model->setHidden(['age', 'id']);
        $model->makeVisible('age');
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayNotHasKey('id', $array);
    }

    public function testMakeHidden(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar', 'address' => 'foobar', 'id' => 'baz']);
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayHasKey('address', $array);
        $this->assertArrayHasKey('id', $array);

        $array = $model->makeHidden('address')->toArray();
        $this->assertArrayNotHasKey('address', $array);
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayHasKey('id', $array);

        $array = $model->makeHidden(['name', 'age'])->toArray();
        $this->assertArrayNotHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
        $this->assertArrayNotHasKey('address', $array);
        $this->assertArrayHasKey('id', $array);
    }

    public function testMakingNoAttributesHiddenOrVisibleKeepsTheListsOfNames(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar']);
        $model->setHidden(['age']);
        $model->setVisible(['name', 'age']);

        $model->makeHidden(null);
        $this->assertSame(['age'], $model->getHidden());

        $model->makeVisible(null);
        $this->assertSame(['name', 'age'], $model->getVisible());
        $this->assertSame(['name' => 'foo'], $model->toArray());
    }

    public function testDynamicVisible(): void
    {
        $model = new DynamicVisibleStub(['name' => 'foo', 'age' => 'bar', 'id' => 'baz']);
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
    }

    public function testMakeVisibleIf(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar', 'id' => 'baz']);
        $model->setHidden(['age', 'id']);
        $model->makeVisibleIf(true, 'age');
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayNotHasKey('id', $array);

        $model->setHidden(['age', 'id']);
        $model->makeVisibleIf(false, 'age');
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
        $this->assertArrayNotHasKey('id', $array);

        $model->setHidden(['age', 'id']);
        $model->makeVisibleIf(function ($model) {
            return ! is_null($model->name);
        }, 'age');
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayNotHasKey('id', $array);
    }

    public function testMakeHiddenIf(): void
    {
        $model = new ModelStub(['name' => 'foo', 'age' => 'bar', 'address' => 'foobar', 'id' => 'baz']);
        $array = $model->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayHasKey('address', $array);
        $this->assertArrayHasKey('id', $array);

        $array = $model->makeHiddenIf(true, 'address')->toArray();
        $this->assertArrayNotHasKey('address', $array);
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayHasKey('id', $array);

        $model->makeVisible('address');

        $array = $model->makeHiddenIf(false, ['name', 'age'])->toArray();
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('age', $array);
        $this->assertArrayHasKey('address', $array);
        $this->assertArrayHasKey('id', $array);

        $array = $model->makeHiddenIf(function ($model) {
            return ! is_null($model->id);
        }, ['name', 'age'])->toArray();
        $this->assertArrayHasKey('address', $array);
        $this->assertArrayNotHasKey('name', $array);
        $this->assertArrayNotHasKey('age', $array);
        $this->assertArrayHasKey('id', $array);
    }

    public function testFillable(): void
    {
        $model = new ModelStub;
        $model->fillable(['name', 'age']);
        $model->fill(['name' => 'foo', 'age' => 'bar']);
        $this->assertSame('foo', $model->name);
        $this->assertSame('bar', $model->age);
    }

    public function testQualifyColumn(): void
    {
        $model = new ModelStub;

        $this->assertSame('stub.column', $model->qualifyColumn('column'));
    }

    public function testEmptyFillsStillApplyTheModelsFillableFilter(): void
    {
        $model = new class extends Model {
            protected array $fillable = ['name'];

            protected function fillableFromArray(array $attributes): array
            {
                return parent::fillableFromArray($attributes + ['name' => 'default']);
            }
        };

        $model->fill(['name' => 'changed']);
        $this->assertSame('default', $model->fill([])->name);
    }

    public function testForceFillMethodFillsGuardedAttributes(): void
    {
        $model = (new SaveStub)->forceFill(['id' => 21]);
        $this->assertEquals(21, $model->id);
    }

    public function testFillingJSONAttributes(): void
    {
        $model = new ModelStub;
        $model->fillable(['meta->name', 'meta->price', 'meta->size->width']);
        $model->fill(['meta->name' => 'foo', 'meta->price' => 'bar', 'meta->size->width' => 'baz']);
        $this->assertEquals(
            ['meta' => json_encode(['name' => 'foo', 'price' => 'bar', 'size' => ['width' => 'baz']])],
            $model->toArray()
        );

        $model = new ModelStub(['meta' => json_encode(['name' => 'Taylor'])]);
        $model->fillable(['meta->name', 'meta->price', 'meta->size->width']);
        $model->fill(['meta->name' => 'foo', 'meta->price' => 'bar', 'meta->size->width' => 'baz']);
        $this->assertEquals(
            ['meta' => json_encode(['name' => 'foo', 'price' => 'bar', 'size' => ['width' => 'baz']])],
            $model->toArray()
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testJsonPathWritesRequireTheStoredDocument(bool $recent): void
    {
        $model = new ModelStub;
        $model->exists = true;
        $model->wasRecentlyCreated = $recent;

        $this->expectExceptionObject(new MissingAttributeException($model, 'meta'));
        $model['meta->theme'] = 'dark';
    }

    public function testJsonPathWritesCanBuildOnALoadedNullDocument(): void
    {
        $model = (new ModelStub)->mergeCasts(['meta' => 'array'])->setRawAttributes(['meta' => null]);
        $model->exists = true;
        $model['meta->theme'] = 'dark';
        $model['meta->size->width'] = 5;

        $this->assertSame(['theme' => 'dark', 'size' => ['width' => 5]], $model->meta);
    }

    public function testFillingJSONAttributesKeepsUnsavedChangesOnCastObjects(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'asarrayobjectAttribute' => '{"foo":"bar"}',
            'ascollectionAttribute' => '{"foo":"bar"}',
            'asFluentAttribute' => '{"foo":"bar"}',
        ]);

        $model->asarrayobjectAttribute['foo'] = 'baz';
        $model->ascollectionAttribute->put('foo', 'baz');
        $model->asFluentAttribute->foo = 'baz';

        $model->forceFill([
            'asarrayobjectAttribute->bar' => 'qux',
            'ascollectionAttribute->bar' => 'qux',
            'asFluentAttribute->bar' => 'qux',
        ]);

        $this->assertSame(['foo' => 'baz', 'bar' => 'qux'], $model->asarrayobjectAttribute->getArrayCopy());
        $this->assertSame(['foo' => 'baz', 'bar' => 'qux'], $model->ascollectionAttribute->all());
        $this->assertSame(['foo' => 'baz', 'bar' => 'qux'], $model->asFluentAttribute->toArray());
    }

    public function testFillingJSONAttributesRefreshesObjectsCachedByAttributeAccessors(): void
    {
        $model = new class extends Model {
            /**
             * Get the settings attribute.
             */
            protected function settings(): Attribute
            {
                return Attribute::make(
                    get: fn (string $value): Fluent => new Fluent(json_decode($value, true)),
                    set: fn (mixed $value): string|false => json_encode($value),
                );
            }
        };

        $model->setRawAttributes(['settings' => '{"theme":"light"}'], true);

        $this->assertSame('light', $model->settings->theme);

        $model->forceFill(['settings->theme' => 'dark']);

        $this->assertSame('dark', $model->settings->theme);
        $this->assertSame(['settings' => '{"theme":"dark"}'], $model->getDirty());
    }

    public function testSettingAttributesRefreshesObjectsCachedByGetOnlyAttributeAccessors(): void
    {
        $model = new class extends Model {
            /**
             * Get the settings attribute.
             */
            protected function settings(): Attribute
            {
                return Attribute::get(fn (string $value): Fluent => new Fluent(json_decode($value, true)));
            }
        };

        $model->setRawAttributes(['settings' => '{"theme":"light"}'], true);

        $this->assertSame('light', $model->settings->theme);

        $model->settings = '{"theme":"dark"}';

        $this->assertSame('dark', $model->settings->theme);
    }

    public function testSettingEnumAttributesRefreshesCachedGetOnlyAccessors(): void
    {
        $model = new class extends Model {
            protected array $casts = ['status' => StringStatus::class];

            /**
             * Get the status attribute.
             */
            protected function status(): Attribute
            {
                return Attribute::get(fn (string $value): Fluent => new Fluent(['value' => $value]));
            }
        };
        $model->setRawAttributes(['status' => 'draft'], true);

        $this->assertSame('draft', $model->status->value);

        $model->status = StringStatus::Done;

        $this->assertSame('done', $model->status->value);
        $this->assertSame(['status' => 'done'], $model->getDirty());
    }

    public function testClassCastThatReadsAnAccessorDoesNotLeaveItsCachedValueStale(): void
    {
        $model = new class extends Model {
            protected array $casts = ['settings' => MergingSettingsCast::class];

            /**
             * Get the settings attribute.
             */
            protected function settings(): Attribute
            {
                return Attribute::get(fn (string $value): Fluent => new Fluent(json_decode($value, true)));
            }
        };
        $model->setRawAttributes(['settings' => '{"theme":"light","locale":"en"}'], true);

        $this->assertSame('light', $model->settings->theme);

        $model->settings = ['theme' => 'dark'];

        $this->assertSame(['theme' => 'dark', 'locale' => 'en'], $model->settings->toArray());
        $this->assertSame(['settings' => '{"theme":"dark","locale":"en"}'], $model->getDirty());
    }

    public function testLegacySetterThatReadsAnAccessorDoesNotLeaveItsCachedValueStale(): void
    {
        $model = new class extends Model {
            /**
             * Get the settings attribute.
             */
            protected function settings(): Attribute
            {
                return Attribute::get(fn (string $value): Fluent => new Fluent(json_decode($value, true)));
            }

            /**
             * Merge the given settings with the existing values.
             */
            public function setSettingsAttribute(array $value): void
            {
                $this->attributes['settings'] = json_encode(array_replace($this->settings->toArray(), $value));
            }
        };
        $model->setRawAttributes(['settings' => '{"theme":"light","locale":"en"}'], true);

        $this->assertSame('light', $model->settings->theme);

        $model->settings = ['theme' => 'dark'];

        $this->assertSame(['theme' => 'dark', 'locale' => 'en'], $model->settings->toArray());
        $this->assertSame(['settings' => '{"theme":"dark","locale":"en"}'], $model->getDirty());
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testMutatorsReplaceCachedClassCastValues(bool $legacy, bool $encrypted): void
    {
        Crypt::swap(new ConcreteEncrypter(str_repeat('a', 32), 'AES-256-CBC'));

        if ($legacy) {
            $model = new class extends Model {
                protected array $casts = ['settings' => AsArrayObject::class];

                /**
                 * Set the settings attribute.
                 */
                public function setSettingsAttribute(array $value): void
                {
                    $this->attributes['settings'] = $this->getCasts()['settings'] === AsEncryptedArrayObject::class
                        ? Crypt::encryptString(json_encode($value))
                        : json_encode($value);
                    $this->attributes['selected_theme'] = $this->settings['theme'];
                    $this->settings['locale'] = 'fr';
                }
            };
        } else {
            $model = new class extends Model {
                protected array $casts = ['settings' => AsArrayObject::class];

                /**
                 * Set the settings attribute.
                 */
                protected function settings(): Attribute
                {
                    return Attribute::set(fn (array $value): string|false => $this->getCasts()['settings'] === AsEncryptedArrayObject::class
                        ? Crypt::encryptString(json_encode($value))
                        : json_encode($value));
                }
            };
        }

        $model->mergeCasts(['settings' => $encrypted ? AsEncryptedArrayObject::class : AsArrayObject::class]);
        $model->setRawAttributes(['settings' => $encrypted ? Crypt::encryptString('{"theme":"light"}') : '{"theme":"light"}'], true);

        $this->assertSame('light', $model->settings['theme']);

        $model->settings = ['theme' => 'dark'];

        $this->assertSame('dark', $model->settings['theme']);
        if ($legacy) {
            $this->assertSame('dark', $model->selected_theme);
            $this->assertSame('fr', $model->settings['locale']);
        }

        $stored = $model->getDirty()['settings'];
        $this->assertSame(
            $legacy ? '{"theme":"dark","locale":"fr"}' : '{"theme":"dark"}',
            $encrypted ? Crypt::decryptString($stored) : $stored
        );
    }

    #[TestWith([LegacySettingsMutationModel::class, false, false])]
    #[TestWith([LegacySettingsMutationModel::class, true, false])]
    #[TestWith([LegacySettingsMutationModel::class, false, true])]
    #[TestWith([LegacySettingsMutationModel::class, true, true])]
    #[TestWith([AttributeSettingsMutationModel::class, false, false])]
    #[TestWith([AttributeSettingsMutationModel::class, true, false])]
    #[TestWith([AttributeSettingsMutationModel::class, false, true])]
    #[TestWith([AttributeSettingsMutationModel::class, true, true])]
    public function testMutatorsKeepInPlaceClassCastEdits(string $modelClass, bool $encrypted, bool $readFirst): void
    {
        Crypt::swap(new ConcreteEncrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $model = new $modelClass;
        $model->mergeCasts(['settings' => $encrypted ? AsEncryptedArrayObject::class : AsArrayObject::class]);
        $model->setRawAttributes(['settings' => $encrypted ? Crypt::encryptString('{"theme":"light"}') : '{"theme":"light"}'], true);
        $held = $readFirst ? $model->settings : null;

        $model->settings = ['theme' => 'dark'];

        $this->assertSame('dark', $model->settings['theme']);
        $this->assertSame(7, $model->settings_updated_by);
        if ($readFirst) {
            $this->assertSame($held, $model->settings);
            $held['locale'] = 'fr';
        }

        $stored = $model->getDirty()['settings'];
        $this->assertSame(
            $readFirst ? '{"theme":"dark","locale":"fr"}' : '{"theme":"dark"}',
            $encrypted ? Crypt::decryptString($stored) : $stored
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacingOneBackingColumnKeepsOtherCastEdits(bool $attribute): void
    {
        $model = $attribute ? new class extends Model {
            /**
             * Get and set the address columns.
             */
            protected function address(): Attribute
            {
                return Attribute::make(
                    get: static fn (mixed $value, array $attributes): Address => new Address($attributes['address_line_one'], $attributes['address_line_two']),
                    set: static fn (Address $value): array => [
                        'address_line_one' => $value->lineOne,
                        'address_line_two' => $value->lineTwo,
                    ],
                );
            }
        } : (new ModelStub)->mergeCasts(['address' => Address::class]);
        $model->setRawAttributes(['address_line_one' => 'First', 'address_line_two' => 'Second'], true);
        $address = $model->address;
        $address->lineTwo = 'Unsaved';
        $model->address_line_one = 'Replacement';

        $this->assertSame('Replacement', $model->address->lineOne);
        $this->assertSame('Unsaved', $model->address->lineTwo);
        $this->assertSame(['address_line_one' => 'Replacement', 'address_line_two' => 'Unsaved'], $model->getDirty());
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testPartialCastWritebackKeepsTheBaselineForLaterEdits(bool $attribute, bool $assign): void
    {
        $model = $attribute ? new class extends Model {
            /**
             * Get the address and write only its changed columns.
             */
            protected function address(): Attribute
            {
                return Attribute::make(
                    get: static fn (mixed $value, array $attributes): Address => new Address($attributes['address_line_one'], $attributes['address_line_two']),
                    set: static fn (Address $value, array $attributes): array => array_diff_assoc([
                        'address_line_one' => $value->lineOne,
                        'address_line_two' => $value->lineTwo,
                    ], $attributes),
                );
            }
        } : (new ModelStub)->mergeCasts(['address' => PartialAddressCast::class]);
        $model->setRawAttributes(['address_line_one' => 'First', 'address_line_two' => 'Second'], true);
        if ($assign) {
            $model->address = new Address('First', 'Second');
        }
        $address = $model->address;

        $this->assertSame([], $model->getDirty());

        $address->lineOne = 'Changed';
        $this->assertSame(['address_line_one' => 'Changed'], $model->getDirty());

        $address->lineTwo = 'Later';
        $this->assertSame(['address_line_one' => 'Changed', 'address_line_two' => 'Later'], $model->getDirty());
        $this->assertSame($address, $model->address);
    }

    #[TestWith([false, 'old'])]
    #[TestWith([true, 'old'])]
    #[TestWith([false, null])]
    #[TestWith([true, null])]
    public function testCachedAccessorsRefreshAfterAnotherSetterWritesTheirRawValue(bool $getOnly, ?string $initial): void
    {
        $model = new class extends Model {
            public bool $getOnly = false;

            public int $setterCalls = 0;

            /**
             * Get the slug, optionally allowing explicit updates.
             */
            protected function slug(): Attribute
            {
                return Attribute::make(
                    get: static fn (?string $value): ?string => $value === null ? null : '/' . $value,
                    set: $this->getOnly ? null : function (string $value): string {
                        ++$this->setterCalls;

                        return ltrim($value, '/');
                    },
                )->shouldCache();
            }

            /**
             * Set the name and its stored slug.
             */
            public function setNameAttribute(string $value): void
            {
                $this->attributes['name'] = $value;
                $this->attributes['slug'] = strtolower($value);
            }
        };
        $model->getOnly = $getOnly;
        $model->setRawAttributes(['name' => 'Old', 'slug' => $initial], true);
        $this->assertSame($initial === null ? null : '/old', $model->slug);

        $model->name = 'New';

        if ($getOnly || $initial === null) {
            $this->assertSame(0, $model->setterCalls);
        }
        $this->assertSame('/new', $model->slug);
        $this->assertSame(['name' => 'New', 'slug' => 'new'], $model->getDirty());
    }

    public function testRawAttributeReplacementDoesNotWriteBackCachedObjects(): void
    {
        $model = (new ModelStub)->mergeCasts(['settings' => AsArrayObject::class]);
        $model->setRawAttributes(['settings' => '{"theme":"light"}'], true);
        $model->settings['theme'] = 'unsaved';

        $model->setRawAttributes(['settings' => '{"theme":"dark"}'], true);

        $this->assertSame('dark', $model->settings['theme']);
        $this->assertSame('{"theme":"dark"}', $model->getRawOriginal('settings'));
        $this->assertSame([], $model->getDirty());
    }

    public function testReplacingACastWritesBackItsCachedObjectFirst(): void
    {
        $model = (new ModelStub)->mergeCasts(['settings' => AsArrayObject::class]);
        $model->setRawAttributes(['settings' => '{"theme":"light"}'], true);
        $model->settings['theme'] = 'dark';

        $model->mergeCasts(['settings' => 'string']);

        $this->assertSame('{"theme":"dark"}', $model->settings);
    }

    public function testRedeclaringACastKeepsItsCachedObject(): void
    {
        $model = (new ModelStub)->mergeCasts(['settings' => AsArrayObject::class]);
        $model->setRawAttributes(['settings' => '{"theme":"light"}'], true);
        $settings = $model->settings;

        $model->mergeCasts(['settings' => AsArrayObject::class, 'name' => 'string']);

        $this->assertSame($settings, $model->settings);
    }

    public function testCasterWritesToOtherAttributesSurviveAssignmentAndWriteback(): void
    {
        $model = (new ModelStub)->mergeCasts(['settings' => AuditedSettingsCast::class]);
        $settings = new Fluent(['theme' => 'dark']);
        $model->settings = $settings;

        $this->assertSame('dark', $model->settings_theme);
        $settings->theme = 'light';
        $this->assertSame(['settings_theme' => 'light', 'settings' => '{"theme":"light"}'], $model->getAttributes());
    }

    public function testAttributeSetterWritesToOtherAttributesSurviveAssignmentAndWriteback(): void
    {
        $model = new class extends Model {
            /**
             * Get and set the settings attribute.
             */
            protected function settings(): Attribute
            {
                return Attribute::make(
                    get: fn (string $value): Fluent => new Fluent(json_decode($value, true)),
                    set: function (Fluent $value): string|false {
                        $this->attributes['settings_theme'] = $value->theme;

                        return json_encode($value);
                    },
                );
            }
        };
        $settings = new Fluent(['theme' => 'dark']);
        $model->settings = $settings;

        $this->assertSame('dark', $model->settings_theme);
        $settings->theme = 'light';
        $this->assertSame(['settings_theme' => 'light', 'settings' => '{"theme":"light"}'], $model->getAttributes());
    }

    public function testSetOnlyMutatorDoesNotOverwriteChangesToClassCastObjects(): void
    {
        $model = new class extends Model {
            protected array $casts = ['settings' => AsArrayObject::class];

            /**
             * Set the settings attribute.
             */
            protected function settings(): Attribute
            {
                return Attribute::set(fn (ArrayObject $value): string|false => json_encode($value));
            }
        };
        $model->setRawAttributes(['settings' => '{"theme":"light"}'], true);

        $model->settings = new ArrayObject(['theme' => 'dark']);
        $model->settings['locale'] = 'fr';

        $this->assertSame(['settings' => '{"theme":"dark","locale":"fr"}'], $model->getDirty());
    }

    #[DataProvider('assignedObjectsOutsideTheCastFormProvider')]
    public function testAssignedObjectsOutsideTheCastFormAreReadInTheCastForm(string $cast, Closure $value, string $type, ?string $itemType): void
    {
        Crypt::swap(new ConcreteEncrypter(str_repeat('a', 32), 'AES-256-CBC'));

        $model = (new ModelStub)->mergeCasts(['settings' => $cast]);
        $model->settings = $value();
        $model->getAttributes();

        $this->assertSame($type, get_debug_type($model->settings));

        if ($itemType !== null) {
            foreach ($model->settings as $item) {
                $this->assertSame($itemType, get_debug_type($item));
            }
        }

        $this->assertArrayHasKey('settings', $model->toArray());
    }

    /**
     * Get the casts with assigned objects they do not read back as.
     */
    public static function assignedObjectsOutsideTheCastFormProvider(): array
    {
        return [
            'array object from a collection' => [AsArrayObject::class, fn () => new BaseCollection(['theme' => 'dark']), ArrayObject::class, null],
            'encrypted array object from a collection' => [AsEncryptedArrayObject::class, fn () => new BaseCollection(['theme' => 'dark']), ArrayObject::class, null],
            'collection from a lazy collection' => [AsCollection::class, fn () => LazyCollection::make(['dark']), BaseCollection::class, null],
            'encrypted collection from a lazy collection' => [AsEncryptedCollection::class, fn () => LazyCollection::make(['dark']), BaseCollection::class, null],
            'custom collection from a base collection' => [AsCollection::using(CustomCollection::class), fn () => new BaseCollection(['dark']), CustomCollection::class, null],
            'mapped collection from arrays' => [AsCollection::of(Fluent::class), fn () => new BaseCollection([['theme' => 'dark']]), BaseCollection::class, Fluent::class],
            'enum collection from a generator' => [AsEnumCollection::of(StringStatus::class), fn () => (fn () => yield StringStatus::Draft)(), BaseCollection::class, StringStatus::class],
            'enum collection from backing values' => [AsEnumCollection::of(StringStatus::class), fn () => new BaseCollection(['draft']), BaseCollection::class, StringStatus::class],
            'enum array object from a collection' => [AsEnumArrayObject::of(StringStatus::class), fn () => new BaseCollection([StringStatus::Draft]), ArrayObject::class, StringStatus::class],
            'fluent from a plain object' => [AsFluent::class, fn () => (object) ['theme' => 'dark'], Fluent::class, null],
            'stringable from another stringable' => [AsStringable::class, fn () => new HtmlString('<b>Taylor</b>'), Stringable::class, null],
            'binary uuid from a uuid object' => [AsBinary::uuid(), fn () => Uuid::v4(), 'string', null],
        ];
    }

    #[DataProvider('assignedObjectsInTheCastFormProvider')]
    public function testAssignedObjectsInTheCastFormKeepTheirIdentity(string $cast, Closure $value, Closure $edit, string $stored): void
    {
        $model = (new ModelStub)->mergeCasts(['settings' => $cast]);
        $model->settings = $object = $value();

        $this->assertSame($object, $model->settings);

        $edit($object);

        $this->assertSame($stored, $model->getAttributes()['settings']);
    }

    /**
     * Get the casts with assigned objects they read back unchanged, and an edit to each object.
     */
    public static function assignedObjectsInTheCastFormProvider(): array
    {
        return [
            'array object' => [AsArrayObject::class, fn () => new ArrayObject(['theme' => 'dark']), fn (ArrayObject $object) => $object['theme'] = 'light', '{"theme":"light"}'],
            'collection' => [AsCollection::class, fn () => new BaseCollection(['dark']), fn (BaseCollection $collection) => $collection->push('light'), '["dark","light"]'],
            'mapped collection' => [AsCollection::of(Fluent::class), fn () => new BaseCollection([new Fluent(['theme' => 'dark'])]), fn (BaseCollection $collection) => $collection->first()->theme = 'light', '[{"theme":"light"}]'],
            'enum collection' => [AsEnumCollection::of(StringStatus::class), fn () => new BaseCollection([StringStatus::Draft]), fn (BaseCollection $collection) => $collection->push(StringStatus::Done), '["draft","done"]'],
            'fluent' => [AsFluent::class, fn () => new Fluent(['theme' => 'dark']), fn (Fluent $fluent) => $fluent->theme = 'light', '{"theme":"light"}'],
        ];
    }

    public function testCallbackMappedCollectionIsCachedFromItsFirstRead(): void
    {
        $model = (new ModelStub)->mergeCasts(['settings' => AsCollection::of([Fluent::class, 'make'])]);
        $model->settings = new BaseCollection([new Fluent(['theme' => 'dark'])]);

        $settings = $model->settings;

        $this->assertInstanceOf(Fluent::class, $settings->first());
        $this->assertSame($settings, $model->settings);

        $settings->first()->theme = 'light';

        $this->assertSame('[{"theme":"light"}]', $model->getAttributes()['settings']);
    }

    #[TestWith([AsArrayObject::class])]
    #[TestWith([AsEncryptedArrayObject::class])]
    #[TestWith([AsCollection::class])]
    #[TestWith([AsEncryptedCollection::class])]
    public function testGeneratorsAreStoredWithTheirItems(string $cast): void
    {
        Crypt::swap(new ConcreteEncrypter(str_repeat('a', 32), 'AES-256-CBC'));

        $model = (new ModelStub)->mergeCasts(['settings' => $cast]);
        $model->settings = (fn () => yield 'theme' => 'dark')();
        $model->setRawAttributes($model->getAttributes());

        $this->assertSame(['theme' => 'dark'], iterator_to_array($model->settings));
    }

    public function testUnguardAllowsAnythingToBeSet(): void
    {
        $model = new ModelStub;
        ModelStub::unguard();
        $model->guard(['*']);
        $model->fill(['name' => 'foo', 'age' => 'bar']);
        $this->assertSame('foo', $model->name);
        $this->assertSame('bar', $model->age);
        ModelStub::unguard(false);
    }

    public function testUnderscorePropertiesAreNotFilled(): void
    {
        $model = new ModelStub;
        $model->fill(['_method' => 'PUT']);
        $this->assertSame([], $model->getAttributes());
    }

    public function testGuarded(): void
    {
        $model = new ModelStub;

        $resolver = Double::for(Resolver::class)->strict();
        ModelStub::setConnectionResolver($resolver);
        $connection = Double::for(Connection::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $schema = Double::for(SchemaBuilder::class)->strict();
        $schema->expects('getColumnListing')->returns(['name', 'age', 'foo']);
        $connection->expects('getSchemaBuilder')->returns($schema);

        $model->guard(['name', 'age']);
        $model->fill(['name' => 'foo', 'age' => 'bar', 'foo' => 'bar']);
        $this->assertFalse(isset($model->name));
        $this->assertFalse(isset($model->age));
        $this->assertSame('bar', $model->foo);

        $model = new ModelStub;
        $model->guard(['name', 'age']);
        $model->fill(['Foo' => 'bar']);
        $this->assertFalse(isset($model->Foo));

        Model::preventSilentlyDiscardingAttributes();

        $this->expectException(MassAssignmentException::class);
        $model = new ModelStub;
        $model->guard(['name', 'age']);
        $model->fill(['Foo' => 'bar']);
    }

    public function testGuardedWithFillableConfig(): void
    {
        $model = new ModelStub;
        $model::unguard();

        $model->guard([]);
        $model->fillable(['name']);
        $model->fill(['name' => 'Leto Atreides', 'age' => 51]);

        $this->assertSame(
            ['name' => 'Leto Atreides', 'age' => 51],
            $model->getAttributes(),
        );

        $model::reguard();
    }

    public function testUsesOverriddenHandlerWhenDiscardingAttributes(): void
    {
        $resolver = Double::for(Resolver::class)->strict();
        ModelStub::setConnectionResolver($resolver);
        $connection = Double::for(Connection::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $schema = Double::for(SchemaBuilder::class)->strict();
        $schema->expects('getColumnListing')->returns(['name', 'age', 'foo']);
        $connection->expects('getSchemaBuilder')->returns($schema);

        Model::preventSilentlyDiscardingAttributes();

        $callbackModel = null;
        $callbackKeys = null;
        $callbackException = null;
        Model::handleDiscardedAttributeViolationUsing(function (Model $model, array $keys, MassAssignmentException $exception) use (&$callbackModel, &$callbackKeys, &$callbackException): void {
            $callbackModel = $model;
            $callbackKeys = $keys;
            $callbackException = $exception;
        });

        $model = new ModelStub;
        $model->guard(['name', 'age']);
        $model->fill(['Foo' => 'bar']);

        $this->assertInstanceOf(ModelStub::class, $callbackModel);
        $this->assertEquals(['Foo'], $callbackKeys);
        $this->assertInstanceOf(MassAssignmentException::class, $callbackException);
        $this->assertSame('Add [Foo] to fillable property to allow mass assignment on [' . ModelStub::class . '].', $callbackException->getMessage());

        $model->fillable(['name'])->fill(['name' => 'Taylor', '2024' => 1]);
        $this->assertSame([1 => '2024'], $callbackKeys);

        Model::preventSilentlyDiscardingAttributes(false);
        Model::handleDiscardedAttributeViolationUsing(null);
    }

    public function testFillableOverridesGuarded(): void
    {
        Model::preventSilentlyDiscardingAttributes(false);

        $model = new ModelStub;
        $model->guard([]);
        $model->fillable(['age', 'foo']);
        $model->fill(['name' => 'foo', 'age' => 'bar', 'foo' => 'bar']);
        $this->assertFalse(isset($model->name));
        $this->assertSame('bar', $model->age);
        $this->assertSame('bar', $model->foo);
    }

    public function testGlobalGuarded(): void
    {
        $this->expectExceptionObject(new MassAssignmentException('name'));

        $model = new ModelStub;
        $model->guard(['*']);
        $model->fill(['name' => 'foo', 'age' => 'bar', 'votes' => 'baz']);
    }

    public function testUnguardedRunsCallbackWhileBeingUnguarded(): void
    {
        $model = Model::unguarded(function () {
            return (new ModelStub)->guard(['*'])->fill(['name' => 'Taylor']);
        });
        $this->assertSame('Taylor', $model->name);
        $this->assertFalse(Model::isUnguarded());
    }

    public function testUnguardedCallDoesNotChangeUnguardedState(): void
    {
        Model::unguard();
        $model = Model::unguarded(function () {
            return (new ModelStub)->guard(['*'])->fill(['name' => 'Taylor']);
        });
        $this->assertSame('Taylor', $model->name);
        $this->assertTrue(Model::isUnguarded());
        Model::reguard();
    }

    public function testUnguardedCallDoesNotChangeUnguardedStateOnException(): void
    {
        $expectedException = new Exception;
        $caughtException = null;

        try {
            Model::unguarded(function () use ($expectedException): never {
                throw $expectedException;
            });
        } catch (Exception $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertFalse(Model::isUnguarded());
    }

    public function testHasOneCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->hasOne(SaveStub::class);
        $this->assertSame('save_stub.model_stub_id', $relation->getQualifiedForeignKeyName());

        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->hasOne(SaveStub::class, 'foo');
        $this->assertSame('save_stub.foo', $relation->getQualifiedForeignKeyName());
        $this->assertSame($model, $relation->getParent());
        $this->assertInstanceOf(SaveStub::class, $relation->getQuery()->getModel());
    }

    public function testMorphOneCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->morphOne(SaveStub::class, 'morph');
        $this->assertSame('save_stub.morph_id', $relation->getQualifiedForeignKeyName());
        $this->assertSame('save_stub.morph_type', $relation->getQualifiedMorphType());
        $this->assertEquals(ModelStub::class, $relation->getMorphClass());
    }

    public function testCorrectMorphClassIsReturned(): void
    {
        Relation::morphMap(['alias' => 'AnotherModel']);
        $model = new ModelStub;

        try {
            $this->assertEquals(ModelStub::class, $model->getMorphClass());

            Relation::morphMap([0 => ModelStub::class, 'other' => ModelStub::class], false);
            $this->assertSame('0', $model->getMorphClass());

            Relation::morphMap(['other' => ModelStub::class], false);
            $this->assertSame('other', $model->getMorphClass());
        } finally {
            Relation::morphMap([], false);
        }
    }

    public function testHasManyCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->hasMany(SaveStub::class);
        $this->assertSame('save_stub.model_stub_id', $relation->getQualifiedForeignKeyName());

        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->hasMany(SaveStub::class, 'foo');

        $this->assertSame('save_stub.foo', $relation->getQualifiedForeignKeyName());
        $this->assertSame($model, $relation->getParent());
        $this->assertInstanceOf(SaveStub::class, $relation->getQuery()->getModel());
    }

    public function testMorphManyCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->morphMany(SaveStub::class, 'morph');
        $this->assertSame('save_stub.morph_id', $relation->getQualifiedForeignKeyName());
        $this->assertSame('save_stub.morph_type', $relation->getQualifiedMorphType());
        $this->assertEquals(ModelStub::class, $relation->getMorphClass());
    }

    public function testBelongsToCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->belongsToStub();
        $this->assertSame('belongs_to_stub_id', $relation->getForeignKeyName());
        $this->assertSame($model, $relation->getParent());
        $this->assertInstanceOf(SaveStub::class, $relation->getQuery()->getModel());

        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->belongsToExplicitKeyStub();
        $this->assertSame('foo', $relation->getForeignKeyName());
    }

    public function testMorphToCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);

        // $this->morphTo();
        $model->setAttribute('morph_to_stub_type', SaveStub::class);
        $relation = $model->morphToStub();
        $this->assertSame('morph_to_stub_id', $relation->getForeignKeyName());
        $this->assertSame('morph_to_stub_type', $relation->getMorphType());
        $this->assertSame('morphToStub', $relation->getRelationName());
        $this->assertSame($model, $relation->getParent());
        $this->assertInstanceOf(SaveStub::class, $relation->getQuery()->getModel());

        // $this->morphTo(null, 'type', 'id');
        $relation2 = $model->morphToStubWithKeys();
        $this->assertSame('id', $relation2->getForeignKeyName());
        $this->assertSame('type', $relation2->getMorphType());
        $this->assertSame('morphToStubWithKeys', $relation2->getRelationName());

        // $this->morphTo('someName');
        $relation3 = $model->morphToStubWithName();
        $this->assertSame('some_name_id', $relation3->getForeignKeyName());
        $this->assertSame('some_name_type', $relation3->getMorphType());
        $this->assertSame('someName', $relation3->getRelationName());

        // $this->morphTo('someName', 'type', 'id');
        $relation4 = $model->morphToStubWithNameAndKeys();
        $this->assertSame('id', $relation4->getForeignKeyName());
        $this->assertSame('type', $relation4->getMorphType());
        $this->assertSame('someName', $relation4->getRelationName());
    }

    public function testForeignKeysFollowTheInstanceKeyNameAndIgnoreCustomJoiningTableSegments(): void
    {
        $model = new CustomSegmentModel;

        $this->assertSame('custom_segment_model_id', $model->getForeignKey());
        $model->setKeyName('uuid');
        $this->assertSame('custom_segment_model_uuid', $model->getForeignKey());
        $this->assertSame('custom_save_stub', $model->joiningTable(SaveStub::class));
    }

    public function testBelongsToManyCreatesProperRelation(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);

        $relation = $model->belongsToMany(SaveStub::class);
        $this->assertSame('model_stub_save_stub.model_stub_id', $relation->getQualifiedForeignPivotKeyName());
        $this->assertSame('model_stub_save_stub.save_stub_id', $relation->getQualifiedRelatedPivotKeyName());
        $this->assertSame($model, $relation->getParent());
        $this->assertInstanceOf(SaveStub::class, $relation->getQuery()->getModel());
        $this->assertEquals(__FUNCTION__, $relation->getRelationName());

        $model = new ModelStub;
        $this->addMockConnection($model);
        $relation = $model->belongsToMany(SaveStub::class, 'table', 'foreign', 'other');
        $this->assertSame('table.foreign', $relation->getQualifiedForeignPivotKeyName());
        $this->assertSame('table.other', $relation->getQualifiedRelatedPivotKeyName());
        $this->assertSame($model, $relation->getParent());
        $this->assertInstanceOf(SaveStub::class, $relation->getQuery()->getModel());
    }

    public function testRelationsWithVariedConnections(): void
    {
        // Has one
        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->hasOne(NoConnectionModelStub::class);
        $this->assertSame('non_default', $relation->getRelated()->getConnectionName());

        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->hasOne(DifferentConnectionModelStub::class);
        $this->assertSame('different_connection', $relation->getRelated()->getConnectionName());

        // Morph One
        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->morphOne(NoConnectionModelStub::class, 'type');
        $this->assertSame('non_default', $relation->getRelated()->getConnectionName());

        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->morphOne(DifferentConnectionModelStub::class, 'type');
        $this->assertSame('different_connection', $relation->getRelated()->getConnectionName());

        // Belongs to
        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->belongsTo(NoConnectionModelStub::class);
        $this->assertSame('non_default', $relation->getRelated()->getConnectionName());

        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->belongsTo(DifferentConnectionModelStub::class);
        $this->assertSame('different_connection', $relation->getRelated()->getConnectionName());

        // has many
        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->hasMany(NoConnectionModelStub::class);
        $this->assertSame('non_default', $relation->getRelated()->getConnectionName());

        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->hasMany(DifferentConnectionModelStub::class);
        $this->assertSame('different_connection', $relation->getRelated()->getConnectionName());

        // has many through
        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->hasManyThrough(NoConnectionModelStub::class, SaveStub::class);
        $this->assertSame('non_default', $relation->getRelated()->getConnectionName());

        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->hasManyThrough(DifferentConnectionModelStub::class, SaveStub::class);
        $this->assertSame('different_connection', $relation->getRelated()->getConnectionName());

        // belongs to many
        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->belongsToMany(NoConnectionModelStub::class);
        $this->assertSame('non_default', $relation->getRelated()->getConnectionName());

        $model = new ModelStub;
        $model->setConnection('non_default');
        $this->addMockConnection($model);
        $relation = $model->belongsToMany(DifferentConnectionModelStub::class);
        $this->assertSame('different_connection', $relation->getRelated()->getConnectionName());
    }

    public function testModelsAssumeTheirName(): void
    {
        require_once __DIR__ . '/Fixtures/EloquentModelNamespacedStub.php';

        $model = new ModelWithoutTableStub;
        $this->assertSame('model_without_table_stubs', $model->getTable());

        $namespacedModel = new EloquentModelNamespacedStub;
        $this->assertSame('eloquent_model_namespaced_stubs', $namespacedModel->getTable());
    }

    public function testTheMutatorCacheIsPopulated(): void
    {
        $class = new ModelStub;

        $expectedAttributes = [
            'list_items',
            'password',
            'appendable',
        ];

        $this->assertEquals($expectedAttributes, $class->getMutatedAttributes());
    }

    public function testRouteKeyIsPrimaryKey(): void
    {
        $model = new NonIncrementingStub;
        $model->id = 'foo';
        $this->assertSame('foo', $model->getRouteKey());
    }

    public function testRouteNameIsPrimaryKeyName(): void
    {
        $model = new ModelStub;
        $this->assertSame('id', $model->getRouteKeyName());
    }

    public function testCloneModelMakesAFreshCopyOfTheModel(): void
    {
        $class = new ModelStub;
        $class->id = 1;
        $class->exists = true;
        $class->first = 'taylor';
        $class->last = 'otwell';
        $class->created_at = $class->freshTimestamp();
        $class->updated_at = $class->freshTimestamp();
        $class->setRelation('foo', ['bar']);

        $clone = $class->replicate();

        $this->assertNull($clone->id);
        $this->assertFalse($clone->exists);
        $this->assertSame('taylor', $clone->first);
        $this->assertSame('otwell', $clone->last);
        $this->assertArrayNotHasKey('created_at', $clone->getAttributes());
        $this->assertArrayNotHasKey('updated_at', $clone->getAttributes());
        $this->assertEquals(['bar'], $clone->foo);
    }

    public function testCloneModelMakesAFreshCopyOfTheModelWhenModelHasUuidPrimaryKey(): void
    {
        $class = new PrimaryUuidModelStub;
        $class->uuid = 'ccf55569-bc4a-4450-875f-b5cffb1b34ec';
        $class->exists = true;
        $class->first = 'taylor';
        $class->last = 'otwell';
        $class->created_at = $class->freshTimestamp();
        $class->updated_at = $class->freshTimestamp();
        $class->setRelation('foo', ['bar']);

        $clone = $class->replicate();

        $this->assertNull($clone->uuid);
        $this->assertFalse($clone->exists);
        $this->assertSame('taylor', $clone->first);
        $this->assertSame('otwell', $clone->last);
        $this->assertArrayNotHasKey('created_at', $clone->getAttributes());
        $this->assertArrayNotHasKey('updated_at', $clone->getAttributes());
        $this->assertEquals(['bar'], $clone->foo);
    }

    public function testCloneModelMakesAFreshCopyOfTheModelWhenModelHasUuid(): void
    {
        $class = new NonPrimaryUuidModelStub;
        $class->id = 1;
        $class->uuid = 'ccf55569-bc4a-4450-875f-b5cffb1b34ec';
        $class->exists = true;
        $class->first = 'taylor';
        $class->last = 'otwell';
        $class->created_at = $class->freshTimestamp();
        $class->updated_at = $class->freshTimestamp();
        $class->setRelation('foo', ['bar']);

        $clone = $class->replicate();

        $this->assertNull($clone->id);
        $this->assertNull($clone->uuid);
        $this->assertFalse($clone->exists);
        $this->assertSame('taylor', $clone->first);
        $this->assertSame('otwell', $clone->last);
        $this->assertArrayNotHasKey('created_at', $clone->getAttributes());
        $this->assertArrayNotHasKey('updated_at', $clone->getAttributes());
        $this->assertEquals(['bar'], $clone->foo);
    }

    public function testCloneModelMakesAFreshCopyOfTheModelWhenModelHasUlidPrimaryKey(): void
    {
        $class = new PrimaryUlidModelStub;
        $class->ulid = '01HBZ975D8606P6CV672KW1AP2';
        $class->exists = true;
        $class->first = 'taylor';
        $class->last = 'otwell';
        $class->created_at = $class->freshTimestamp();
        $class->updated_at = $class->freshTimestamp();
        $class->setRelation('foo', ['bar']);

        $clone = $class->replicate();

        $this->assertNull($clone->ulid);
        $this->assertFalse($clone->exists);
        $this->assertSame('taylor', $clone->first);
        $this->assertSame('otwell', $clone->last);
        $this->assertArrayNotHasKey('created_at', $clone->getAttributes());
        $this->assertArrayNotHasKey('updated_at', $clone->getAttributes());
        $this->assertEquals(['bar'], $clone->foo);
    }

    public function testCloneModelMakesAFreshCopyOfTheModelWhenModelHasUlid(): void
    {
        $class = new NonPrimaryUlidModelStub;
        $class->id = 1;
        $class->ulid = '01HBZ975D8606P6CV672KW1AP2';
        $class->exists = true;
        $class->first = 'taylor';
        $class->last = 'otwell';
        $class->created_at = $class->freshTimestamp();
        $class->updated_at = $class->freshTimestamp();
        $class->setRelation('foo', ['bar']);

        $clone = $class->replicate();

        $this->assertNull($clone->id);
        $this->assertNull($clone->ulid);
        $this->assertFalse($clone->exists);
        $this->assertSame('taylor', $clone->first);
        $this->assertSame('otwell', $clone->last);
        $this->assertArrayNotHasKey('created_at', $clone->getAttributes());
        $this->assertArrayNotHasKey('updated_at', $clone->getAttributes());
        $this->assertEquals(['bar'], $clone->foo);
    }

    public function testModelObserversCanBeAttachedToModels(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('dispatch');
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@saved');
        $events->allows('forget');
        ModelStub::setEventDispatcher($events);
        ModelStub::observe(new TestObserverStub);
        ModelStub::flushEventListeners();
    }

    public function testModelObserversCanBeAttachedToModelsWithString(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('dispatch');
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@saved');
        $events->allows('forget');
        ModelStub::setEventDispatcher($events);
        ModelStub::observe(TestObserverStub::class);
        ModelStub::flushEventListeners();
    }

    public function testModelObserversCanBeAttachedToModelsThroughAnArray(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('dispatch');
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@saved');
        $events->allows('forget');
        ModelStub::setEventDispatcher($events);
        ModelStub::observe([TestObserverStub::class]);
        ModelStub::flushEventListeners();
    }

    public function testModelObserversCanBeAttachedToModelsWithStringUsingAttribute(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->times(2);
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeStub', TestObserverStub::class . '@saved');
        $events->allows('forget');
        ModelWithObserveAttributeStub::setEventDispatcher($events);
        ModelWithObserveAttributeStub::flushEventListeners();
    }

    public function testModelObserversCanBeAttachedToModelsThroughAnArrayUsingAttribute(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->times(2);
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeUsingArrayStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeUsingArrayStub', TestObserverStub::class . '@saved');
        $events->allows('forget');
        ModelWithObserveAttributeUsingArrayStub::setEventDispatcher($events);
        ModelWithObserveAttributeUsingArrayStub::flushEventListeners();
    }

    public function testModelObserversCanBeAttachedToModelsThroughAttributesOnParentClasses(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->times(2);
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeGrandchildStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeGrandchildStub', TestObserverStub::class . '@saved');
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeGrandchildStub', TestAnotherObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeGrandchildStub', TestAnotherObserverStub::class . '@saved');
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeGrandchildStub', TestThirdObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelWithObserveAttributeGrandchildStub', TestThirdObserverStub::class . '@saved');
        $events->allows('forget');
        ModelWithObserveAttributeGrandchildStub::setEventDispatcher($events);
        ModelWithObserveAttributeGrandchildStub::flushEventListeners();
    }

    public function testBootingModelWithoutObserveAttributeCreatesNoOtherInstance(): void
    {
        ModelCountingInstancesStub::$instances = 0;
        Model::clearBootedModels();

        new ModelCountingInstancesStub;

        $this->assertSame(1, ModelCountingInstancesStub::$instances);
    }

    public function testThrowExceptionOnAttachingNotExistsModelObserverWithString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ModelStub::observe(NotExistClass::class);
    }

    public function testThrowExceptionOnAttachingNotExistsModelObserversThroughAnArray(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ModelStub::observe([NotExistClass::class]);
    }

    public function testModelObserversCanBeAttachedToModelsThroughCallingObserveMethodOnlyOnce(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('dispatch');
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestObserverStub::class . '@saved');
        ModelStub::setEventDispatcher($events);

        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestAnotherObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub', TestAnotherObserverStub::class . '@saved');

        $events->allows('forget');

        ModelStub::observe([
            TestObserverStub::class,
            TestAnotherObserverStub::class,
        ]);

        ModelStub::flushEventListeners();
    }

    public function testWithoutEventDispatcher(): void
    {
        // Boot the model before the dispatcher is set so booting events aren't dispatched.
        new SaveStub;

        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('listen')->with('eloquent.creating: Hypervel\Tests\Database\DatabaseEloquentModelTest\SaveStub', TestObserverStub::class . '@creating');
        $events->expects('listen')->with('eloquent.saved: Hypervel\Tests\Database\DatabaseEloquentModelTest\SaveStub', TestObserverStub::class . '@saved');
        SaveStub::setEventDispatcher($events);
        $dispatched = [];
        $events->allows('dispatchBefore')->resolves(function (...$arguments) use (&$dispatched): void {
            $dispatched[] = ['dispatchBefore', ...$arguments];
        });
        $events->allows('dispatch')->resolves(function (...$arguments) use (&$dispatched): void {
            $dispatched[] = ['dispatch', ...$arguments];
        });
        $events->allows('forget');
        SaveStub::observe(TestObserverStub::class);

        $model = SaveStub::withoutEvents(function (): SaveStub {
            $model = new SaveStub;
            $model->save();

            return $model;
        });

        $model->withoutEvents(function () use ($model): void {
            $model->first_name = 'Taylor';
            $model->save();
        });

        $this->assertSame([], $dispatched);

        $model->last_name = 'Otwell';
        $model->save();

        $this->assertSame([
            ['dispatchBefore', 'eloquent.saving: ' . SaveStub::class, $model],
            ['dispatch', 'eloquent.saved: ' . SaveStub::class, $model],
        ], $dispatched);

        SaveStub::flushEventListeners();
    }

    public function testSetObservableEvents(): void
    {
        $class = new ModelStub;
        $class->setObservableEvents(['foo']);

        $this->assertContains('foo', $class->getObservableEvents());
    }

    public function testAddObservableEvent(): void
    {
        $class = new ModelStub;
        $class->addObservableEvents('foo');

        $this->assertContains('foo', $class->getObservableEvents());
    }

    public function testAddMultipleObserveableEvents(): void
    {
        $class = new ModelStub;
        $class->addObservableEvents('foo', 'bar');

        $this->assertContains('foo', $class->getObservableEvents());
        $this->assertContains('bar', $class->getObservableEvents());
    }

    public function testRemoveObservableEvent(): void
    {
        $class = new ModelStub;
        $class->setObservableEvents(['foo', 'bar']);
        $class->removeObservableEvents('bar');

        $this->assertNotContains('bar', $class->getObservableEvents());
    }

    public function testRemoveMultipleObservableEvents(): void
    {
        $class = new ModelStub;
        $class->setObservableEvents(['foo', 'bar']);
        $class->removeObservableEvents('foo', 'bar');

        $this->assertNotContains('foo', $class->getObservableEvents());
        $this->assertNotContains('bar', $class->getObservableEvents());
    }

    public function testGetModelAttributeMethodThrowsExceptionIfNotRelation(): void
    {
        $this->expectExceptionObject(new LogicException('Hypervel\Tests\Database\DatabaseEloquentModelTest\ModelStub::incorrectRelationStub must return a relationship instance.'));

        $model = new ModelStub;
        $model->incorrectRelationStub;
    }

    public function testModelIsBootedOnUnserialize(): void
    {
        $model = new BootingTestStub;
        $this->assertTrue(BootingTestStub::isBooted());
        $model->foo = 'bar';
        $string = serialize($model);
        $model = null;
        BootingTestStub::unboot();
        $this->assertFalse(BootingTestStub::isBooted());
        unserialize($string);
        $this->assertTrue(BootingTestStub::isBooted());
    }

    public function testCallbacksCanBeRunAfterBootingHasFinished(): void
    {
        $this->assertFalse(BootingCallbackTestStub::$bootHasFinished);

        $model = new BootingCallbackTestStub;

        $this->assertTrue($model::$bootHasFinished);

        BootingCallbackTestStub::unboot();
    }

    public function testBootedCallbacksAreSeparatedByClass(): void
    {
        $this->assertFalse(BootingCallbackTestStub::$bootHasFinished);

        $model = new BootingCallbackTestStub;

        $this->assertTrue($model::$bootHasFinished);

        $this->assertFalse(ChildBootingCallbackTestStub::$bootHasFinished);

        $model = new ChildBootingCallbackTestStub;

        $this->assertTrue($model::$bootHasFinished);

        BootingCallbackTestStub::unboot();
        ChildBootingCallbackTestStub::unboot();
    }

    public function testModelsTraitIsInitialized(): void
    {
        $model = new ModelStubWithTrait;
        $this->assertTrue($model->fooBarIsInitialized);
    }

    public function testModelsTraitsAreBootedAndInitializedAgainAfterClearingBootedModels(): void
    {
        Model::clearBootedModels();
        ModelStubWithBootingTrait::$bootCount = 0;

        new ModelStubWithBootingTrait;
        Model::clearBootedModels();
        $model = new ModelStubWithBootingTrait;

        $this->assertSame(2, ModelStubWithBootingTrait::$bootCount);
        $this->assertTrue($model->fooBarIsInitialized);
    }

    public function testAttributedBootMethodMustBeStatic(): void
    {
        $this->expectException(ReflectionException::class);
        $this->expectExceptionMessage('registerObservers');

        new class extends Model {
            #[Boot]
            protected function registerObservers(): void
            {
            }
        };
    }

    public function testPrivateModelInitializerReportsItsVisibility(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('::applyDefaults] must be protected or public');

        new class extends Model {
            #[Initialize]
            private function applyDefaults(): void
            {
            }
        };
    }

    public function testAppendingOfAttributes(): void
    {
        $model = new AppendsStub;

        $this->assertTrue(isset($model->is_admin));
        $this->assertTrue(isset($model->camelCased));
        $this->assertTrue(isset($model->StudlyCased));

        $this->assertSame('admin', $model->is_admin);
        $this->assertSame('camelCased', $model->camelCased);
        $this->assertSame('StudlyCased', $model->StudlyCased);

        $this->assertEquals(['is_admin', 'camelCased', 'StudlyCased'], $model->getAppends());

        $this->assertTrue($model->hasAppended('is_admin'));
        $this->assertTrue($model->hasAppended('camelCased'));
        $this->assertTrue($model->hasAppended('StudlyCased'));
        $this->assertFalse($model->hasAppended('not_appended'));

        $model->setHidden(['is_admin', 'camelCased', 'StudlyCased']);
        $this->assertSame([], $model->toArray());

        $model->setVisible([]);
        $this->assertSame([], $model->toArray());
    }

    public function testToArrayPassesRealValueToAppendedAccessor(): void
    {
        $model = new AppendsWithExistingAttributeStub;
        $model->price = 100;

        $this->assertSame(100, $model->price);
        $this->assertSame(100, $model->toArray()['price']);
    }

    public function testToArraySerializesEnumCastAttributesThroughTheirGetAccessors(): void
    {
        $model = new EnumCastWithAccessorsStub;
        $model->setRawAttributes(['legacy_status' => 'draft', 'status' => 'done']);

        $this->assertSame(['legacy_status' => 'Draft', 'status' => 'Done'], $model->toArray());
    }

    public function testToArrayAppendsCamelCaseAttributeAccessorBeforeItIsRead(): void
    {
        $model = new AppendsCamelCaseAttributeStub;

        $this->assertSame(['fullName' => 'Taylor Otwell'], $model->toArray());
        $this->assertSame('Taylor Otwell', $model->fullName);
        $this->assertSame(['fullName' => 'Taylor Otwell'], $model->toArray());
    }

    public function testMergeAppendsMergesAppends(): void
    {
        $model = new AppendsStub;

        $appendsCount = count($model->getAppends());
        $this->assertEquals(['is_admin', 'camelCased', 'StudlyCased'], $model->getAppends());

        $model->mergeAppends(['bar']);
        $this->assertCount($appendsCount + 1, $model->getAppends());
        $this->assertContains('bar', $model->getAppends());
    }

    public function testHasAppendedReturnsTrueWhenAttributeIsAppended(): void
    {
        $model = new AppendsStub;

        $this->assertTrue($model->hasAppended('is_admin'));
        $this->assertTrue($model->hasAppended('camelCased'));
        $this->assertTrue($model->hasAppended('StudlyCased'));
    }

    public function testHasAppendedReturnsFalseWhenAttributeIsNotAppended(): void
    {
        $model = new AppendsStub;

        $this->assertFalse($model->hasAppended('foo'));
        $this->assertFalse($model->hasAppended('bar'));
    }

    public function testWithoutAppendsRemovesAppends(): void
    {
        $model = new AppendsStub;

        $this->assertEquals(['is_admin', 'camelCased', 'StudlyCased'], $model->getAppends());

        $model->withoutAppends();

        $this->assertEmpty($model->getAppends());
    }

    public function testGetMutatedAttributes(): void
    {
        $model = new GetMutatorsStub;

        $this->assertEquals(['first_name', 'middle_name', 'last_name'], $model->getMutatedAttributes());

        GetMutatorsStub::resetMutatorCache();

        GetMutatorsStub::$snakeAttributes = false;
        $this->assertEquals(['firstName', 'middleName', 'lastName'], $model->getMutatedAttributes());
    }

    public function testReplicateCreatesANewModelInstanceWithSameAttributeValues(): void
    {
        $model = new ModelStub;
        $model->id = 'id';
        $model->foo = 'bar';
        $model->created_at = new DateTime;
        $model->updated_at = new DateTime;
        $replicated = $model->replicate();

        $this->assertNull($replicated->id);
        $this->assertSame('bar', $replicated->foo);
        $this->assertNull($replicated->created_at);
        $this->assertNull($replicated->updated_at);
    }

    public function testReplicatingEventIsFiredWhenReplicatingModel(): void
    {
        $model = new ModelStub;

        $events = new EventDispatcher;
        $replicatedWith = null;
        $events->listen('eloquent.replicating: ' . $model::class, function (Model $replica) use (&$replicatedWith): void {
            $replicatedWith = $replica;
        });
        $model::setEventDispatcher($events);

        $model->replicate();

        $this->assertInstanceOf(ModelStub::class, $replicatedWith);
        $this->assertNotSame($model, $replicatedWith);
    }

    public function testReplicateQuietlyCreatesANewModelInstanceWithSameAttributeValuesAndIsQuiet(): void
    {
        $model = new ModelStub;
        $model->id = 'id';
        $model->foo = 'bar';
        $model->created_at = new DateTime;
        $model->updated_at = new DateTime;

        $events = $this->recordEvents();

        $replicated = $model->replicateQuietly();

        $this->assertNull($replicated->id);
        $this->assertSame('bar', $replicated->foo);
        $this->assertNull($replicated->created_at);
        $this->assertNull($replicated->updated_at);
        $this->assertSame([], $events->getArrayCopy());
    }

    public function testUpdatingListenerCanRejectIncrement(): void
    {
        $model = Double::for(new ModelStub)->passthru();
        $model->exists = true;
        $model->foo = 1;
        $model->expects('newQueryWithoutScopes')->never();

        $model->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $events->expects('dispatchBefore')
            ->with('eloquent.updating: ' . $model::class, Argument::same($model))
            ->throws($failure = new RuntimeException('Rejected.'));

        try {
            $model->increment('foo');
            $this->fail('Expected the increment to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame(2, $model->foo);
    }

    public function testIncrementEachQuietlyOnExistingModelCallsQueryAndSetsAttributeAndIsQuiet(): void
    {
        $model = Double::for(new ModelStub)->passthru();
        $model->exists = true;
        $model->id = 1;
        $model->syncOriginalAttribute('id');
        $model->foo = 2;
        $model->bar = 5;

        $query = Double::for(Builder::class)->strict();
        $model->expects('newQueryWithoutScopes')->times(2)->returns($query);
        $query->expects('where')->times(2)->returns($query);
        $query->expects('incrementEach')->times(2)->returns(1);

        $events = $this->recordEvents();

        $model->incrementEachQuietly(['foo' => 1, 'bar' => 2]);

        $this->assertSame(3, $model->foo);
        $this->assertSame(7, $model->bar);
        $this->assertFalse($model->isDirty());

        $model->incrementEachQuietly(['foo' => 1], ['category' => 1]);

        $this->assertSame(4, $model->foo);
        $this->assertSame(1, $model->category);
        $this->assertFalse($model->isDirty('category'));
        $this->assertSame([], $events->getArrayCopy());
    }

    public function testDecrementEachQuietlyOnExistingModelCallsQueryAndSetsAttributeAndIsQuiet(): void
    {
        $model = Double::for(new ModelStub)->passthru();
        $model->exists = true;
        $model->id = 1;
        $model->syncOriginalAttribute('id');
        $model->foo = 10;
        $model->bar = 5;

        $query = Double::for(Builder::class)->strict();
        $model->expects('newQueryWithoutScopes')->times(2)->returns($query);
        $query->expects('where')->times(2)->returns($query);
        $query->expects('decrementEach')->times(2)->returns(1);

        $events = $this->recordEvents();

        $model->decrementEachQuietly(['foo' => 3, 'bar' => 2]);

        $this->assertSame(7, $model->foo);
        $this->assertSame(3, $model->bar);
        $this->assertFalse($model->isDirty());

        $model->decrementEachQuietly(['foo' => 1], ['category' => 1]);

        $this->assertSame(6, $model->foo);
        $this->assertSame(1, $model->category);
        $this->assertFalse($model->isDirty('category'));
        $this->assertSame([], $events->getArrayCopy());
    }

    public function testModelAttributesAreCastedWhenPresentInCastsPropertyOrCastsMethod(): void
    {
        $model = new CastingStub;
        $model->setDateFormat('Y-m-d H:i:s');
        $model->intAttribute = '3';
        $model->floatAttribute = '4.0';
        $model->stringAttribute = 2.5;
        $model->boolAttribute = 1;
        $model->booleanAttribute = 0;
        $model->objectAttribute = ['foo' => 'bar'];
        $obj = new stdClass;
        $obj->foo = 'bar';
        $model->arrayAttribute = $obj;
        $model->jsonAttribute = ['foo' => 'bar'];
        $model->jsonAttributeWithUnicode = ['こんにちは' => '世界'];
        $model->dateAttribute = '1969-07-20';
        $model->datetimeAttribute = '1969-07-20 22:56:00';
        $model->timestampAttribute = '1969-07-20 22:56:00';
        $model->collectionAttribute = new BaseCollection;
        $model->asCustomCollectionAttribute = new CustomCollection;

        $this->assertIsInt($model->intAttribute);
        $this->assertIsFloat($model->floatAttribute);
        $this->assertIsString($model->stringAttribute);
        $this->assertIsBool($model->boolAttribute);
        $this->assertIsBool($model->booleanAttribute);
        $this->assertIsObject($model->objectAttribute);
        $this->assertIsArray($model->arrayAttribute);
        $this->assertIsArray($model->jsonAttribute);
        $this->assertIsArray($model->jsonAttributeWithUnicode);
        $this->assertTrue($model->boolAttribute);
        $this->assertFalse($model->booleanAttribute);
        $this->assertEquals($obj, $model->objectAttribute);
        $this->assertEquals(['foo' => 'bar'], $model->arrayAttribute);
        $this->assertEquals(['foo' => 'bar'], $model->jsonAttribute);
        $this->assertSame('{"foo":"bar"}', $model->jsonAttributeValue());
        $this->assertEquals(['こんにちは' => '世界'], $model->jsonAttributeWithUnicode);
        $this->assertSame('{"こんにちは":"世界"}', $model->jsonAttributeWithUnicodeValue());
        $this->assertSame(CarbonImmutable::class, $model->dateAttribute::class);
        $this->assertSame(CarbonImmutable::class, $model->datetimeAttribute::class);
        $this->assertInstanceOf(BaseCollection::class, $model->collectionAttribute);
        $this->assertInstanceOf(CustomCollection::class, $model->asCustomCollectionAttribute);
        $this->assertSame('1969-07-20', $model->dateAttribute->toDateString());
        $this->assertSame('1969-07-20 22:56:00', $model->datetimeAttribute->toDateTimeString());
        $this->assertEquals(-14173440, $model->timestampAttribute);

        $arr = $model->toArray();

        $this->assertIsInt($arr['intAttribute']);
        $this->assertIsFloat($arr['floatAttribute']);
        $this->assertIsString($arr['stringAttribute']);
        $this->assertIsBool($arr['boolAttribute']);
        $this->assertIsBool($arr['booleanAttribute']);
        $this->assertIsObject($arr['objectAttribute']);
        $this->assertIsArray($arr['arrayAttribute']);
        $this->assertIsArray($arr['jsonAttribute']);
        $this->assertIsArray($arr['jsonAttributeWithUnicode']);
        $this->assertIsArray($arr['collectionAttribute']);
        $this->assertTrue($arr['boolAttribute']);
        $this->assertFalse($arr['booleanAttribute']);
        $this->assertEquals($obj, $arr['objectAttribute']);
        $this->assertEquals(['foo' => 'bar'], $arr['arrayAttribute']);
        $this->assertEquals(['foo' => 'bar'], $arr['jsonAttribute']);
        $this->assertEquals(['こんにちは' => '世界'], $arr['jsonAttributeWithUnicode']);
        $this->assertSame('1969-07-20 00:00:00', $arr['dateAttribute']);
        $this->assertSame('1969-07-20 22:56:00', $arr['datetimeAttribute']);
        $this->assertEquals(-14173440, $arr['timestampAttribute']);
    }

    public function testModelDateAttributeCastingResetsTime(): void
    {
        $model = new CastingStub;
        $model->setDateFormat('Y-m-d H:i:s');
        $model->dateAttribute = '1969-07-20 22:56:00';

        $this->assertSame('1969-07-20 00:00:00', $model->dateAttribute->toDateTimeString());

        $arr = $model->toArray();
        $this->assertSame('1969-07-20 00:00:00', $arr['dateAttribute']);
    }

    public function testModelAttributeCastingPreservesNull(): void
    {
        $model = new CastingStub;
        $model->intAttribute = null;
        $model->floatAttribute = null;
        $model->stringAttribute = null;
        $model->boolAttribute = null;
        $model->booleanAttribute = null;
        $model->objectAttribute = null;
        $model->arrayAttribute = null;
        $model->jsonAttribute = null;
        $model->jsonAttributeWithUnicode = null;
        $model->dateAttribute = null;
        $model->datetimeAttribute = null;
        $model->timestampAttribute = null;
        $model->collectionAttribute = null;

        $attributes = $model->getAttributes();

        $this->assertNull($attributes['intAttribute']);
        $this->assertNull($attributes['floatAttribute']);
        $this->assertNull($attributes['stringAttribute']);
        $this->assertNull($attributes['boolAttribute']);
        $this->assertNull($attributes['booleanAttribute']);
        $this->assertNull($attributes['objectAttribute']);
        $this->assertNull($attributes['arrayAttribute']);
        $this->assertNull($attributes['jsonAttribute']);
        $this->assertNull($attributes['jsonAttributeWithUnicode']);
        $this->assertNull($attributes['dateAttribute']);
        $this->assertNull($attributes['datetimeAttribute']);
        $this->assertNull($attributes['timestampAttribute']);
        $this->assertNull($attributes['collectionAttribute']);

        $this->assertNull($model->intAttribute);
        $this->assertNull($model->floatAttribute);
        $this->assertNull($model->stringAttribute);
        $this->assertNull($model->boolAttribute);
        $this->assertNull($model->booleanAttribute);
        $this->assertNull($model->objectAttribute);
        $this->assertNull($model->arrayAttribute);
        $this->assertNull($model->jsonAttribute);
        $this->assertNull($model->jsonAttributeWithUnicode);
        $this->assertNull($model->dateAttribute);
        $this->assertNull($model->datetimeAttribute);
        $this->assertNull($model->timestampAttribute);
        $this->assertNull($model->collectionAttribute);

        $array = $model->toArray();

        $this->assertNull($array['intAttribute']);
        $this->assertNull($array['floatAttribute']);
        $this->assertNull($array['stringAttribute']);
        $this->assertNull($array['boolAttribute']);
        $this->assertNull($array['booleanAttribute']);
        $this->assertNull($array['objectAttribute']);
        $this->assertNull($array['arrayAttribute']);
        $this->assertNull($array['jsonAttribute']);
        $this->assertNull($array['jsonAttributeWithUnicode']);
        $this->assertNull($array['dateAttribute']);
        $this->assertNull($array['datetimeAttribute']);
        $this->assertNull($array['timestampAttribute']);
        $this->assertNull($array['collectionAttribute']);
    }

    public function testModelAttributeCastingFailsOnUnencodableData(): void
    {
        $this->expectExceptionObject(new JsonEncodingException('Unable to encode attribute [objectAttribute] for model [Hypervel\Tests\Database\DatabaseEloquentModelTest\CastingStub] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded.'));

        $model = new CastingStub;
        $model->objectAttribute = ['foo' => "b\xF8r"];
        $obj = new stdClass;
        $obj->foo = "b\xF8r";
        $model->arrayAttribute = $obj;

        $model->getAttributes();
    }

    public function testModelJsonCastingFailsOnUnencodableData(): void
    {
        $this->expectExceptionObject(new JsonEncodingException('Unable to encode attribute [jsonAttribute] for model [Hypervel\Tests\Database\DatabaseEloquentModelTest\CastingStub] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded.'));

        $model = new CastingStub;
        $model->jsonAttribute = ['foo' => "b\xF8r"];

        $model->getAttributes();
    }

    public function testModelJsonPathCastingFailsOnUnencodableData(): void
    {
        $model = new CastingStub;
        $model->jsonAttribute = ['theme' => 'dark'];

        try {
            $model->{'jsonAttribute->name'} = "b\xF8r";

            $this->fail('JsonEncodingException was not thrown.');
        } catch (JsonEncodingException $e) {
            $this->assertSame('Unable to encode attribute [jsonAttribute] for model [Hypervel\Tests\Database\DatabaseEloquentModelTest\CastingStub] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded.', $e->getMessage());
        }

        $this->assertSame(['theme' => 'dark'], $model->jsonAttribute);
    }

    public function testModelAttributeCastingFailsOnUnencodableDataWithUnicode(): void
    {
        $this->expectExceptionObject(new JsonEncodingException('Unable to encode attribute [jsonAttributeWithUnicode] for model [Hypervel\Tests\Database\DatabaseEloquentModelTest\CastingStub] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded.'));

        $model = new CastingStub;
        $model->jsonAttributeWithUnicode = ['foo' => "b\xF8r"];

        $model->getAttributes();
    }

    #[TestWith(['asarrayobjectAttribute'])]
    #[TestWith(['ascollectionAttribute'])]
    #[TestWith(['asFluentAttribute'])]
    #[TestWith(['asEncryptedArrayObjectAttribute'])]
    #[TestWith(['asEncryptedCollectionAttribute'])]
    public function testObjectCastsFailOnUnencodableData(string $attribute): void
    {
        $this->expectExceptionObject(new JsonEncodingException("Unable to encode attribute [{$attribute}] for model [Hypervel\\Tests\\Database\\DatabaseEloquentModelTest\\CastingStub] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded."));

        $model = new CastingStub;
        $model->{$attribute} = ['foo' => "b\xF8r"];
    }

    public function testJsonCastingRespectsUnicodeOption(): void
    {
        $data = ['こんにちは' => '世界'];
        $model = new CastingStub;
        $model->jsonAttribute = $data;
        $model->jsonAttributeWithUnicode = $data;

        $this->assertSame('{"\u3053\u3093\u306b\u3061\u306f":"\u4e16\u754c"}', $model->jsonAttributeValue());
        $this->assertSame('{"こんにちは":"世界"}', $model->jsonAttributeWithUnicodeValue());
        $this->assertSame(['こんにちは' => '世界'], $model->jsonAttribute);
        $this->assertSame(['こんにちは' => '世界'], $model->jsonAttributeWithUnicode);
    }

    public function testModelAttributeCastingWithFloats(): void
    {
        $model = new CastingStub;

        $model->floatAttribute = 0;
        $this->assertSame(0.0, $model->floatAttribute);

        $model->floatAttribute = 'Infinity';
        $this->assertSame(INF, $model->floatAttribute);

        $model->floatAttribute = INF;
        $this->assertSame(INF, $model->floatAttribute);

        $model->floatAttribute = '-Infinity';
        $this->assertSame(-INF, $model->floatAttribute);

        $model->floatAttribute = -INF;
        $this->assertSame(-INF, $model->floatAttribute);

        $model->floatAttribute = 'NaN';
        $this->assertNan($model->floatAttribute);

        $model->floatAttribute = NAN;
        $this->assertNan($model->floatAttribute);
    }

    public function testModelAttributeCastingWithArrays(): void
    {
        $model = new CastingStub;

        $model->asEnumArrayObjectAttribute = ['draft', 'pending'];
        $this->assertInstanceOf(ArrayObject::class, $model->asEnumArrayObjectAttribute);
    }

    public function testMergeCastsMergesCasts(): void
    {
        $model = new CastingStub;

        $castCount = count($model->getCasts());
        $this->assertArrayNotHasKey('foo', $model->getCasts());

        $model->mergeCasts(['foo' => 'date']);
        $this->assertCount($castCount + 1, $model->getCasts());
        $this->assertArrayHasKey('foo', $model->getCasts());
    }

    public function testGetCastsCacheIsInvalidatedByMergeCasts(): void
    {
        $model = new ModelStub;

        $before = $model->getCasts();
        $this->assertArrayNotHasKey('foo', $before);

        $model->mergeCasts(['foo' => 'date']);

        $after = $model->getCasts();
        $this->assertArrayHasKey('foo', $after);
        $this->assertSame('date', $after['foo']);
    }

    public function testGetCastsFollowsPrimaryKeyChanges(): void
    {
        $model = new CastingStub;
        $this->assertSame('int', $model->getCasts()['id']);

        $model->setKeyType('string');
        $this->assertSame('string', $model->getCasts()['id']);

        $model->setKeyName('uuid');
        $this->assertArrayNotHasKey('id', $model->getCasts());
        $this->assertSame('string', $model->getCasts()['uuid']);

        $model->setIncrementing(false);
        $this->assertArrayNotHasKey('uuid', $model->getCasts());

        $this->assertEquals($model, unserialize(serialize($model)));
    }

    public function testGetCastsForNonIncrementingModelReturnsCastsDirectly(): void
    {
        $model = new ModelStub;
        $model->setIncrementing(false);
        $model->mergeCasts(['foo' => 'int']);

        $casts = $model->getCasts();

        $this->assertArrayNotHasKey($model->getKeyName(), $casts);
        $this->assertArrayHasKey('foo', $casts);
        $this->assertSame('int', $casts['foo']);
    }

    public function testGetCastsIsIsolatedPerInstance(): void
    {
        $a = new ModelStub;
        $b = new ModelStub;

        $b->mergeCasts(['extra' => 'int']);

        $this->assertArrayNotHasKey('extra', $a->getCasts());
        $this->assertArrayHasKey('extra', $b->getCasts());
    }

    public function testGetCastsOnNewInstanceIsNotSharedWithSource(): void
    {
        $source = new ModelStub;
        $source->mergeCasts(['a' => 'int']);
        $source->getCasts();

        $clone = $source->newInstance();
        $clone->mergeCasts(['b' => 'string']);

        $this->assertArrayHasKey('b', $clone->getCasts());
        $this->assertArrayNotHasKey('b', $source->getCasts());
    }

    public function testGetCastsCacheIsInvalidatedDuringInitializeHasAttributes(): void
    {
        Model::clearBootedModels();

        Model::setEventDispatcher($dispatcher = new EventDispatcher);

        try {
            $dispatcher->listen(
                'eloquent.booting: ' . GetCastsBootingStub::class,
                function (GetCastsBootingStub $model) {
                    $model->getCasts();
                }
            );

            $instance = new GetCastsBootingStub;

            $casts = $instance->getCasts();

            $this->assertArrayHasKey('foo', $casts);
            $this->assertSame('integer', $casts['foo']);
        } finally {
            GetCastsBootingStub::flushEventListeners();
            Model::clearBootedModels();
            Model::unsetEventDispatcher();
        }
    }

    public function testGetCastsCacheIsInvalidatedDuringInitializeSoftDeletes(): void
    {
        Model::clearBootedModels();

        Model::setEventDispatcher($dispatcher = new EventDispatcher);

        try {
            $dispatcher->listen(
                'eloquent.booting: ' . GetCastsSoftDeletingBootingStub::class,
                function (GetCastsSoftDeletingBootingStub $model) {
                    $model->getCasts();
                }
            );

            $instance = new GetCastsSoftDeletingBootingStub;

            $casts = $instance->getCasts();

            $this->assertArrayHasKey('deleted_at', $casts);
            $this->assertSame('datetime', $casts['deleted_at']);
        } finally {
            GetCastsSoftDeletingBootingStub::flushEventListeners();
            Model::clearBootedModels();
            Model::unsetEventDispatcher();
        }
    }

    public function testCastCacheIsInvalidatedByMergeCasts(): void
    {
        $model = new ModelStub;
        $model->mergeCasts(['foo' => 'array']);

        $this->assertTrue($model->hasCast('foo', 'array'));

        $model->mergeCasts(['foo' => 'integer']);

        $this->assertFalse($model->hasCast('foo', 'array'));
    }

    public function testCastCacheIsInvalidatedBySetKeyType(): void
    {
        $model = new ModelStub;

        $this->assertTrue($model->hasCast($model->getKeyName(), 'int'));

        $model->setKeyType('string');

        $this->assertFalse($model->hasCast($model->getKeyName(), 'int'));
        $this->assertTrue($model->hasCast($model->getKeyName(), 'string'));
    }

    public function testCastCacheIsInvalidatedBySetKeyName(): void
    {
        $model = new ModelStub;
        $model->hasCast('id', 'int');

        $invoker = new ClassInvoker($model);
        $this->assertNotEmpty($invoker->castMetadataCache, 'cache should be populated before mutation');

        $model->setKeyName('uuid');

        $this->assertSame([], $invoker->castMetadataCache, 'cache should be cleared after setKeyName');
    }

    public function testCastCacheIsInvalidatedBySetIncrementing(): void
    {
        $model = new ModelStub;
        $model->hasCast('id', 'int');

        $invoker = new ClassInvoker($model);
        $this->assertNotEmpty($invoker->castMetadataCache, 'cache should be populated before mutation');

        $model->setIncrementing(false);

        $this->assertSame([], $invoker->castMetadataCache, 'cache should be cleared after setIncrementing');
    }

    public function testCastCacheIsInvalidatedDuringInitializeHasAttributes(): void
    {
        Model::clearBootedModels();

        Model::setEventDispatcher($dispatcher = new EventDispatcher);

        try {
            $dispatcher->listen(
                'eloquent.booting: ' . GetCastsBootingStub::class,
                function (GetCastsBootingStub $model) {
                    $model->hasCast('id', 'int');
                }
            );

            $instance = new GetCastsBootingStub;

            $invoker = new ClassInvoker($instance);
            $this->assertSame([], $invoker->castMetadataCache, 'cache should be cleared after initializeHasAttributes');
        } finally {
            GetCastsBootingStub::flushEventListeners();
            Model::clearBootedModels();
            Model::unsetEventDispatcher();
        }
    }

    public function testInitializeSoftDeletesClearsCastMetadataCache(): void
    {
        $model = new GetCastsSoftDeletingBootingStub;
        $invoker = new ClassInvoker($model);

        $invoker->isDateCastable($model->getDeletedAtColumn());
        $this->assertNotEmpty($invoker->castMetadataCache, 'cache should be populated');

        $invoker->initializeSoftDeletes();

        $this->assertSame([], $invoker->castMetadataCache, 'initializeSoftDeletes should clear the cache');
    }

    public function testCastCacheIsClearedDuringSleep(): void
    {
        $model = new ModelStub;
        $model->hasCast('id', 'int');

        $invoker = new ClassInvoker($model);
        $this->assertNotEmpty($invoker->castMetadataCache, 'cache should be populated');

        $model->__sleep();

        $this->assertSame([], $invoker->castMetadataCache, 'cache should be cleared by __sleep');
    }

    public function testSerializationKeepsSubclassStateWithoutRunningPropertyHooks(): void
    {
        $model = new ModelPrivateStateStub;
        $model->setRawAttributes(['name' => 'taylor']);
        $model->changeState('child-changed');
        $model->changeParentState('parent-changed');
        $model->hookedLabel = 'label-changed';
        $model->changeHookedState('hooked-changed');

        $unserialized = unserialize(serialize($model));

        $this->assertSame('taylor', $unserialized->name);
        $this->assertSame('child-changed', $unserialized->state());
        $this->assertSame('parent-changed', $unserialized->parentState());
        $this->assertSame('label-changed', (new ReflectionProperty($unserialized, 'hookedLabel'))->getRawValue($unserialized));
        $this->assertSame('hooked-changed', (new ReflectionProperty($unserialized, 'hookedState'))->getRawValue($unserialized));
    }

    public function testSleepOverridesCanExcludeProtectedPropertiesByName(): void
    {
        $model = new ModelFilteredSleepStub;
        $model->changeTransientToken('changed');

        $this->assertSame('default', unserialize(serialize($model))->transientToken());
    }

    public function testIsClassCastableThrowsRepeatedlyForInvalidCast(): void
    {
        $invoker = new ClassInvoker(new CastCacheInvalidClassStub);

        try {
            $invoker->isClassCastable('foo');
            $this->fail('Expected InvalidCastException on first call');
        } catch (InvalidCastException) {
            // expected
        }

        $this->expectException(InvalidCastException::class);
        $invoker->isClassCastable('foo');
    }

    public function testPrimitiveCastsInAnotherCaseReadAndWrite(): void
    {
        Crypt::swap(new ConcreteEncrypter(str_repeat('a', 32), 'AES-256-CBC'));

        $model = new class extends Model {
            protected array $casts = [
                'flag' => 'BOOLEAN',
                'secrets' => 'ENCRYPTED:ARRAY',
            ];
        };

        $model->flag = false;
        $model->secrets = ['key' => 'value'];

        $this->assertFalse($model->flag);
        $this->assertSame(['key' => 'value'], json_decode(Crypt::decrypt($model->getAttributes()['secrets'], false), true));
        $this->assertSame(['key' => 'value'], $model->secrets);

        $model->setRawAttributes(['flag' => 1]);

        $this->assertTrue($model->flag);
    }

    public function testCastCacheIsIsolatedPerInstance(): void
    {
        $a = new ModelStub;
        $b = new ModelStub;

        $a->mergeCasts(['castedFloat' => 'integer']);

        // Populate $a's cache first to make any class-level leakage visible.
        $this->assertTrue($a->hasCast('castedFloat', 'integer'));

        // $b retains the default 'float' cast for castedFloat.
        $this->assertTrue($b->hasCast('castedFloat', 'float'));
        $this->assertFalse($b->hasCast('castedFloat', 'integer'));
    }

    public function testEachPredicatePopulatesItsExpectedBucket(): void
    {
        $cases = [
            ['castType', 'id', fn (ClassInvoker $i) => $i->getCastType('id')],
            ['dateCastable', 'foo', fn (ClassInvoker $i) => $i->isDateCastable('foo')],
            ['dateCastableWithCustomFormat', 'foo', fn (ClassInvoker $i) => $i->isDateCastableWithCustomFormat('foo')],
            ['jsonCastable', 'foo', fn (ClassInvoker $i) => $i->isJsonCastable('foo')],
            ['encryptedCastable', 'foo', fn (ClassInvoker $i) => $i->isEncryptedCastable('foo')],
            ['classCastable', 'foo', fn (ClassInvoker $i) => $i->isClassCastable('foo')],
            ['enumCastable', 'foo', fn (ClassInvoker $i) => $i->isEnumCastable('foo')],
            ['classDeviable', 'foo', fn (ClassInvoker $i) => $i->isClassDeviable('foo')],
            ['classSerializable', 'foo', fn (ClassInvoker $i) => $i->isClassSerializable('foo')],
            ['classComparable', 'foo', fn (ClassInvoker $i) => $i->isClassComparable('foo')],
        ];

        foreach ($cases as [$bucket, $key, $call]) {
            $invoker = new ClassInvoker(new ModelStub);
            $call($invoker);

            $this->assertArrayHasKey(
                $bucket,
                $invoker->castMetadataCache,
                "Predicate should populate '{$bucket}' bucket"
            );
            $this->assertArrayHasKey(
                $key,
                $invoker->castMetadataCache[$bucket],
                "Predicate should write to '{$bucket}'[{$key}], not under any other key"
            );
        }
    }

    public function testToArraySkipsClassAndEnumChecksForPrimitiveCasts(): void
    {
        Crypt::swap($encrypter = new ConcreteEncrypter(str_repeat('a', 32), 'AES-256-CBC'));

        $model = new class extends Model {
            /** @var list<string> */
            public array $checked = [];

            protected array $casts = [
                'price' => 'decimal:2',
                'published_at' => 'datetime:Y-m-d',
                'items' => 'encrypted:collection',
                'flag' => 'BOOLEAN',
            ];

            /**
             * Determine if the given key is cast using a custom class.
             */
            protected function isClassCastable(string $key): bool
            {
                $this->checked[] = "class:{$key}";

                return parent::isClassCastable($key);
            }

            /**
             * Determine if the key is serializable using a custom class.
             */
            protected function isClassSerializable(string $key): bool
            {
                $this->checked[] = "serializable:{$key}";

                return parent::isClassSerializable($key);
            }

            /**
             * Determine if the given key is cast using an enum.
             */
            protected function isEnumCastable(string $key): bool
            {
                $this->checked[] = "enum:{$key}";

                return parent::isEnumCastable($key);
            }
        };

        $model->setRawAttributes([
            'price' => '12.345',
            'published_at' => '2026-12-14 10:20:30',
            'items' => $encrypter->encryptString('["a","b"]'),
            'flag' => 1,
        ]);

        $array = $model->toArray();

        $this->assertSame([
            'price' => '12.35',
            'published_at' => '2026-12-14',
            'items' => ['a', 'b'],
            'flag' => true,
        ], $array);
        $this->assertSame([], $model->checked);
    }

    public function testMergeCastsMergesCastsUsingArrays(): void
    {
        $model = new CastingStub;

        $castCount = count($model->getCasts());
        $this->assertArrayNotHasKey('foo', $model->getCasts());

        $model->mergeCasts([
            'foo' => ['MyClass', 'myArgumentA'],
            'bar' => ['MyClass', 'myArgumentA', 'myArgumentB'],
        ]);

        $this->assertCount($castCount + 2, $model->getCasts());
        $this->assertArrayHasKey('foo', $model->getCasts());
        $this->assertSame('MyClass:myArgumentA', $model->getCasts()['foo']);
        $this->assertSame('MyClass:myArgumentA,myArgumentB', $model->getCasts()['bar']);
    }

    public function testUnsetCastAttributes(): void
    {
        $model = new CastingStub;
        $model->asToObjectCast = TestValueObject::make([
            'myPropertyA' => 'A',
            'myPropertyB' => 'B',
        ]);
        unset($model->asToObjectCast);
        $this->assertArrayNotHasKey('asToObjectCast', $model->getAttributes());
    }

    #[TestWith(['update'])]
    #[TestWith(['refresh'])]
    #[TestWith(['refreshForUpdate'])]
    #[TestWith(['restore'])]
    #[TestWith(['touch'])]
    #[TestWith(['increment', ['votes']])]
    #[TestWith(['decrement', ['votes']])]
    public function testOperationsRequireAStoredModel(string $method, array $arguments = []): void
    {
        $model = new GetCastsSoftDeletingBootingStub;
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Cannot call {$method}() on an unsaved");
        $model->{$method}(...$arguments);
    }

    public function testIssetBehavesCorrectlyWithAttributesAndRelationships(): void
    {
        $model = new ModelStub;
        $this->assertFalse(isset($model->nonexistent));

        $model->some_attribute = 'some_value';
        $this->assertTrue(isset($model->some_attribute));

        $model->setRelation('some_relation', 'some_value');
        $this->assertTrue(isset($model->some_relation));
    }

    public function testNonExistingAttributeWithInternalMethodNameDoesntCallMethod(): void
    {
        $model = Double::for(new ModelStub)->passthru();
        $model->name = 'Spark';
        $model->expects('delete')->never();
        $model->expects('getRelationValue')->with('belongsToStub')->returns('relation');

        // Can return a normal relation
        $this->assertSame('relation', $model->belongsToStub);

        // Can return a normal attribute
        $this->assertSame('Spark', $model->name);

        // Returns null for a Model.php method name
        $this->assertNull($model->delete);

        $model = Double::for(new ModelStub)->passthru();
        $model->delete = 123;
        $this->assertEquals(123, $model->delete);
    }

    public function testIntKeyTypePreserved(): void
    {
        $this->newStubConnection();

        $model = new ModelStub;

        $model->save();
        $this->assertSame(1, $model->id);
    }

    public function testStringKeyTypePreserved(): void
    {
        $this->newStubConnection();

        $model = new KeyTypeModelStub;

        $model->save();
        $this->assertSame('1', $model->id);
    }

    public function testScopesMethod(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);

        $scopes = [
            'published',
            'category' => 'Laravel',
            'framework' => ['Laravel', '5.3'],
            'date' => CarbonImmutable::now(),
        ];

        $this->assertInstanceOf(Builder::class, $model->scopes($scopes));
        $this->assertSame($scopes, $model->scopesCalled);
    }

    public function testScopesMethodWithString(): void
    {
        $model = new ModelStub;
        $this->addMockConnection($model);

        $this->assertInstanceOf(Builder::class, $model->scopes('published'));
        $this->assertSame(['published'], $model->scopesCalled);
    }

    public function testIsWithNull(): void
    {
        $firstInstance = new ModelStub(['id' => 1]);
        $secondInstance = null;

        $this->assertFalse($firstInstance->is($secondInstance));
    }

    public function testIsWithNullDoesNotReadAMissingLocalKey(): void
    {
        $model = new ModelStub;
        $model->exists = true;

        $this->assertFalse($model->is(null));
        $this->assertTrue($model->isNot(null));
    }

    public function testKeylessModelsDoNotHaveTheSameStoredIdentity(): void
    {
        $firstInstance = new ModelStub;
        $secondInstance = new ModelStub;

        $this->assertFalse($firstInstance->is($firstInstance));
        $this->assertFalse($firstInstance->is($secondInstance));
        $this->assertTrue($firstInstance->isNot($secondInstance));
    }

    public function testIsOnANewModelDoesNotReadAMissingKeyFromTheOtherModel(): void
    {
        $partial = (new ModelStub)->setRawAttributes(['name' => 'Taylor'], true);
        $partial->exists = true;

        $this->assertFalse((new ModelStub)->is($partial));
    }

    public function testIsWithTheSameModelInstance(): void
    {
        $firstInstance = new ModelStub(['id' => 1]);
        $secondInstance = new ModelStub(['id' => 1]);
        $result = $firstInstance->is($secondInstance);
        $this->assertTrue($result);
    }

    public function testIsWithAnotherModelInstance(): void
    {
        $firstInstance = new ModelStub(['id' => 1]);
        $secondInstance = new ModelStub(['id' => 2]);
        $result = $firstInstance->is($secondInstance);
        $this->assertFalse($result);
    }

    public function testIsWithAnotherTable(): void
    {
        $firstInstance = new ModelStub(['id' => 1]);
        $secondInstance = new ModelStub(['id' => 1]);
        $secondInstance->setTable('foo');
        $result = $firstInstance->is($secondInstance);
        $this->assertFalse($result);
    }

    public function testIsWithAnotherConnection(): void
    {
        $firstInstance = new ModelStub(['id' => 1]);
        $secondInstance = new ModelStub(['id' => 1]);
        $secondInstance->setConnection('foo');
        $result = $firstInstance->is($secondInstance);
        $this->assertFalse($result);
    }

    public function testSaveQueryRejectsAMissingPrimaryKey(): void
    {
        $model = new ModelStub;
        $model->exists = true;
        $query = Double::for(Builder::class)->strict();
        $query->expects('where')->never();

        $this->expectException(MissingAttributeException::class);

        (new ClassInvoker($model))->setKeysForSaveQuery($query);
    }

    public function testSelectQueryRejectsAMissingPrimaryKey(): void
    {
        $model = new ModelStub;
        $model->exists = true;
        $query = Double::for(Builder::class)->strict();
        $query->expects('where')->never();

        $this->expectException(MissingAttributeException::class);

        (new ClassInvoker($model))->setKeysForSelectQuery($query);
    }

    public function testWithoutTouchingCallback(): void
    {
        new ModelStub(['id' => 1]);

        $called = false;

        ModelStub::withoutTouching(function () use (&$called) {
            $called = true;
        });

        $this->assertTrue($called);
    }

    public function testWithoutTouchingOnCallback(): void
    {
        new ModelStub(['id' => 1]);

        $called = false;

        Model::withoutTouchingOn([ModelStub::class], function () use (&$called) {
            $called = true;
        });

        $this->assertTrue($called);
    }

    public function testFlushGuardableColumnsRestoresOnlyGuardableColumnMetadata(): void
    {
        $reflection = new ReflectionClass(Model::class);
        $resolver = Double::for(Resolver::class)->strict();

        Model::setConnectionResolver($resolver);
        $reflection->setStaticPropertyValue('guardableColumns', [ModelStub::class => ['id']]);

        Model::flushGuardableColumns();

        $this->assertSame($resolver, Model::getConnectionResolver());
        $this->assertSame([], $reflection->getStaticPropertyValue('guardableColumns'));
    }

    public function testFlushStateRestoresStaticState(): void
    {
        $reflection = new ReflectionClass(Model::class);

        Model::setConnectionResolver(Double::for(Resolver::class)->strict());
        Model::setEventDispatcher(Double::for(Dispatcher::class)->strict());
        Model::preventLazyLoading();
        Model::automaticallyEagerLoadRelationships();
        Model::handleLazyLoadingViolationUsing(static function () {
        });
        Model::preventSilentlyDiscardingAttributes();
        Model::handleDiscardedAttributeViolationUsing(static function () {
        });
        Model::$snakeAttributes = false;
        Model::encryptUsing(Double::for(Encrypter::class)->strict());

        $reflection->setStaticPropertyValue('booting', [ModelStub::class => 1]);
        $reflection->setStaticPropertyValue('booted', [ModelStub::class => true]);
        $reflection->setStaticPropertyValue('bootedCallbacks', [ModelStub::class => [static function () {
        }]]);
        $reflection->setStaticPropertyValue('traitInitializers', [ModelStub::class => ['initializeFoo']]);
        $reflection->setStaticPropertyValue('globalScopes', [ModelStub::class => ['scope' => static function () {
        }]]);
        $reflection->setStaticPropertyValue('resolvedBuilderClasses', [ModelStub::class => Builder::class]);
        $reflection->setStaticPropertyValue('isSoftDeletable', [ModelStub::class => true]);
        $reflection->setStaticPropertyValue('isPrunable', [ModelStub::class => true]);
        $reflection->setStaticPropertyValue('isMassPrunable', [ModelStub::class => true]);
        $reflection->setStaticPropertyValue('resolvedCollectionClasses', [ModelStub::class => Collection::class]);
        $reflection->setStaticPropertyValue('relationResolvers', [ModelStub::class => ['foo' => fn () => null]]);
        $reflection->setStaticPropertyValue('defaultRelationResolvers', [ModelStub::class => true]);
        $reflection->setStaticPropertyValue('guardableColumns', [ModelStub::class => ['id']]);
        $reflection->setStaticPropertyValue('explicitPrimaryKeySettings', [ModelStub::class => true]);
        $reflection->setStaticPropertyValue('mutatorCache', [ModelStub::class => ['foo']]);
        $reflection->setStaticPropertyValue('attributeMutatorCache', [ModelStub::class => ['foo' => true]]);
        $reflection->setStaticPropertyValue('getAttributeMutatorCache', [ModelStub::class => ['foo' => true]]);
        $reflection->setStaticPropertyValue('setAttributeMutatorCache', [ModelStub::class => ['foo' => true]]);
        $reflection->setStaticPropertyValue('attributeMethodNames', [ModelStub::class => ['foo' => ['studly' => 'Foo', 'camel' => 'foo']]]);
        $reflection->setStaticPropertyValue('declaredCasts', [ModelStub::class => ['foo' => 'string']]);
        $reflection->setStaticPropertyValue('casterCache', [ModelStub::class => ['foo' => new stdClass]]);
        $reflection->setStaticPropertyValue('castTypeCache', ['foo' => 'bar']);

        Model::flushState();

        $this->assertNull(Model::getConnectionResolver());
        $this->assertNull($reflection->getStaticPropertyValue('dispatcher'));
        $this->assertSame([], $reflection->getStaticPropertyValue('booting'));
        $this->assertSame([], $reflection->getStaticPropertyValue('booted'));
        $this->assertSame([], $reflection->getStaticPropertyValue('bootedCallbacks'));
        $this->assertSame([], $reflection->getStaticPropertyValue('traitInitializers'));
        $this->assertSame([], $reflection->getStaticPropertyValue('globalScopes'));
        $this->assertFalse(Model::preventsLazyLoading());
        $this->assertFalse(Model::isAutomaticallyEagerLoadingRelationships());
        $this->assertNull($reflection->getStaticPropertyValue('lazyLoadingViolationCallback'));
        $this->assertFalse(Model::preventsSilentlyDiscardingAttributes());
        $this->assertNull($reflection->getStaticPropertyValue('discardedAttributeViolationCallback'));
        $this->assertSame([], $reflection->getStaticPropertyValue('resolvedBuilderClasses'));
        $this->assertSame([], $reflection->getStaticPropertyValue('isSoftDeletable'));
        $this->assertSame([], $reflection->getStaticPropertyValue('isPrunable'));
        $this->assertSame([], $reflection->getStaticPropertyValue('isMassPrunable'));
        $this->assertSame([], $reflection->getStaticPropertyValue('resolvedCollectionClasses'));
        $this->assertSame([], $reflection->getStaticPropertyValue('relationResolvers'));
        $this->assertSame([], $reflection->getStaticPropertyValue('defaultRelationResolvers'));
        $this->assertSame([], $reflection->getStaticPropertyValue('guardableColumns'));
        $this->assertSame([], $reflection->getStaticPropertyValue('explicitPrimaryKeySettings'));
        $this->assertTrue(Model::$snakeAttributes);
        $this->assertSame([], $reflection->getStaticPropertyValue('mutatorCache'));
        $this->assertSame([], $reflection->getStaticPropertyValue('attributeMutatorCache'));
        $this->assertSame([], $reflection->getStaticPropertyValue('getAttributeMutatorCache'));
        $this->assertSame([], $reflection->getStaticPropertyValue('setAttributeMutatorCache'));
        $this->assertSame([], $reflection->getStaticPropertyValue('attributeMethodNames'));
        $this->assertSame([], $reflection->getStaticPropertyValue('declaredCasts'));
        $this->assertSame([], $reflection->getStaticPropertyValue('casterCache'));
        $this->assertSame([], $reflection->getStaticPropertyValue('castTypeCache'));
        $this->assertNull(Model::$encrypter);
    }

    public function testJsonFlushStateRestoresDefaultEncoderAndDecoder(): void
    {
        try {
            Json::encodeUsing(fn () => 'encoded');
            Json::decodeUsing(fn () => ['decoded' => true]);

            $this->assertSame('encoded', Json::encode(['foo' => 'bar']));
            $this->assertSame(['decoded' => true], Json::decode('{"foo":"bar"}'));

            Json::flushState();

            $this->assertSame('{"foo":"bar"}', Json::encode(['foo' => 'bar']));
            $this->assertSame(['foo' => 'bar'], Json::decode('{"foo":"bar"}'));
        } finally {
            Json::flushState();
        }
    }

    public function testThrowsWhenAccessingMissingAttributes(): void
    {
        $model = new ModelStub(['id' => 1]);
        $model->exists = true;

        $this->assertSame(1, $model->id);
        $this->assertNull($model->getOriginal('missing'));

        foreach ([
            fn () => $model->missing,
            fn () => $model['missing'],
            fn () => $model->getAttribute('missing'),
            fn () => $model->getAttributeValue('missing'),
        ] as $read) {
            try {
                $read();
                $this->fail('The missing attribute was read.');
            } catch (MissingAttributeException $exception) {
                $this->assertStringContainsString('[missing]', $exception->getMessage());
            }
        }
    }

    public function testThrowsWhenAccessingMissingAttributesWhichArePrimitiveCasts(): void
    {
        $model = new ModelWithPrimitiveCasts(['id' => 1]);
        $model->exists = true;

        foreach (['backed_enum', 'items', 'inbound', ...array_keys(ModelWithPrimitiveCasts::makePrimitiveCastsArray())] as $key) {
            try {
                $model->{$key};
                $this->fail("The missing attribute [{$key}] was read.");
            } catch (MissingAttributeException $exception) {
                $this->assertStringContainsString("[{$key}]", $exception->getMessage());
            }
        }

        $this->assertInstanceOf(Address::class, $model->address);
        $this->assertSame(1, $model->id);
        $this->assertSame('ok', $model->this_is_fine);
        $this->assertSame('ok', $model->this_is_also_fine);
    }

    public function testChangingACastChangesWhetherItsColumnIsRequired(): void
    {
        $model = new ModelWithPrimitiveCasts;
        $model->exists = true;
        $this->assertInstanceOf(Address::class, $model->address);

        $model->mergeCasts(['address' => 'string']);

        $this->expectExceptionObject(new MissingAttributeException($model, 'address'));
        $model->address;
    }

    #[TestWith(['preventAccessingMissingAttributes', [false], 'remove this call'])]
    #[TestWith(['preventsAccessingMissingAttributes', [], 'remove this check'])]
    #[TestWith(['handleMissingAttributeViolationUsing', [null], 'exception handler'])]
    public function testMissingAttributeChecksCannotBeConfigured(string $method, array $arguments, string $guidance): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($guidance);

        Model::{$method}(...$arguments);
    }

    public function testDoesntThrowWhenAccessingMissingAttributesOnModelThatIsNotSaved(): void
    {
        $this->assertUnsetAttributesAreReadable(new ModelWithPrimitiveCasts(['id' => 1]));
    }

    public function testDoesntThrowWhenAccessingMissingAttributesOnModelThatWasRecentlyCreated(): void
    {
        $model = new ModelWithPrimitiveCasts(['id' => 1]);
        $model->exists = true;
        $model->wasRecentlyCreated = true;

        $this->assertUnsetAttributesAreReadable($model);
    }

    /**
     * Check that unset attributes still reach their casts and accessors.
     */
    private function assertUnsetAttributesAreReadable(ModelWithPrimitiveCasts $model): void
    {
        $this->assertSame(1, $model->id);
        $this->assertNull($model->missing);
        $this->assertNull($model->getAttributeValue('missing'));
        $this->assertNull($model->primitive_cast_0);
        $this->assertNull($model->backed_enum);
        $this->assertNull($model->items);
        $this->assertNull($model->inbound);
        $this->assertInstanceOf(Address::class, $model->address);
        $this->assertSame('ok', $model->this_is_fine);
    }

    public function testDoesntThrowWhenAssigningMissingAttributes(): void
    {
        $model = new ModelStub(['id' => 1]);
        $model->exists = true;

        $model->this_attribute_does_not_exist = 'now it does';
        $this->assertSame('now it does', $model->this_attribute_does_not_exist);
    }

    public function testDoesntThrowWhenTestingMissingAttributes(): void
    {
        $model = new ModelWithPrimitiveCasts(['id' => 1]);
        $model->exists = true;

        $this->assertTrue(isset($model->id));
        foreach (['missing', 'primitive_cast_0', 'items'] as $key) {
            $this->assertFalse(isset($model->{$key}));
            $this->assertTrue(empty($model->{$key}));
            $this->assertSame('default', $model->{$key} ?? 'default');
            $this->assertSame('default', Arr::get($model, $key, 'default'));
            $this->assertSame('default', data_get($model, $key, 'default'));
        }
    }

    public function testCheckingAnAccessorRequiresTheAttributesItReads(): void
    {
        $model = new ExistenceCheckModel;
        $model->exists = true;

        $this->expectExceptionObject(new MissingAttributeException($model, 'source'));
        isset($model->virtual);
    }

    public function testAnExistenceCheckAppliesOnlyToTheModelBeingChecked(): void
    {
        $model = new ExistenceCheckModel;
        $model->exists = true;
        $other = clone $model;
        $model->duringExistenceCheck = fn () => $other->missing;

        $this->expectExceptionObject(new MissingAttributeException($other, 'missing'));
        isset($model->missing);
    }

    public function testNestedExistenceChecksRestoreTheOuterCheck(): void
    {
        $model = new ExistenceCheckModel;
        $model->exists = true;
        $model->duringExistenceCheck = function () use ($model): void {
            $this->assertFalse(isset($model->other));
        };

        $this->assertFalse(isset($model->missing));
        $this->expectExceptionObject(new MissingAttributeException($model, 'missing'));
        $model->missing;
    }

    public function testThrowingExistenceCheckRestoresMissingAttributeChecks(): void
    {
        $model = new ExistenceCheckModel;
        $model->exists = true;
        $failure = new RuntimeException('Failed to read the attribute.');
        $model->duringExistenceCheck = fn () => throw $failure;

        try {
            isset($model->missing);
            $this->fail('The read failure did not propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->expectExceptionObject(new MissingAttributeException($model, 'missing'));
        $model->missing;
    }

    public function testAnExistenceCheckIsIsolatedFromOtherCoroutines(): void
    {
        $model = new ExistenceCheckModel;
        $model->exists = true;
        $started = new Channel;
        $resume = new Channel;
        $model->duringExistenceCheck = function () use ($started, $resume): void {
            $started->push(true);
            $this->assertTrue($resume->pop(2));
        };

        [$exists, $exception] = parallel([
            fn () => isset($model->missing),
            function () use ($model, $started, $resume): ?MissingAttributeException {
                $this->assertTrue($started->pop(2));

                try {
                    $model->missing;

                    return null;
                } catch (MissingAttributeException $exception) {
                    return $exception;
                } finally {
                    $resume->push(true);
                }
            },
        ]);

        $this->assertFalse($exists);
        $this->assertInstanceOf(MissingAttributeException::class, $exception);
    }

    public function testAChildCoroutineDoesNotInheritAnExistenceCheck(): void
    {
        $model = new ExistenceCheckModel;
        $model->exists = true;
        $model->duringExistenceCheck = function () use ($model): void {
            $failure = null;
            $child = Coroutine::fork(function () use ($model, &$failure): void {
                try {
                    $model->missing;
                } catch (MissingAttributeException $exception) {
                    $failure = $exception;
                }
            });

            Coroutine::join([$child], 2);
            $this->assertInstanceOf(MissingAttributeException::class, $failure);
        };

        $this->assertFalse(isset($model->missing));
    }

    /**
     * Configure a mock connection that creates real query builders for the model.
     */
    protected function addMockConnection(Model $model): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $model->setConnectionResolver($resolver);
        $connection = Double::for(Connection::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $grammar = new Grammar($connection);
        $connection->allows('getQueryGrammar')->returns($grammar);
        $processor = new Processor;
        $connection->allows('getPostProcessor')->returns($processor);
        $connection->allows('query')->resolves(function () use ($connection, $grammar, $processor): BaseBuilder {
            return new BaseBuilder($connection, $grammar, $processor);
        });
    }

    public function testTouchMethodWithMultipleAttributes(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $model = Double::for(new ModelStub)->passthru();
        $model->exists = true;
        $model->expects('save');

        $model->touch(['published_at', 'verified_at']);

        $this->assertEquals($now->toDateTimeString(), $model->published_at->toDateTimeString());
        $this->assertEquals($now->toDateTimeString(), $model->verified_at->toDateTimeString());
    }

    #[TestWith([ModelWithUpdatedAtNull::class])]
    #[TestWith([ModelWithoutTimestamps::class])]
    public function testTouchRequiresAnExplicitColumnWithoutAnUpdateTimestamp(string $class): void
    {
        $model = new $class;
        $model->exists = true;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Specify a timestamp column');
        $class::withoutTimestamps(fn () => $model->touch());
    }

    #[TestWith([[]])]
    #[TestWith([''])]
    #[TestWith([['published_at', '']])]
    public function testEmptyTouchTargetsFailBeforeWriting(array|string $columns): void
    {
        $connection = $this->newStubConnection();
        $model = new ModelStub;
        $model->name = 'original';
        $model->save();
        $model->name = 'dirty';

        foreach ([$model, $model->newQuery()] as $target) {
            try {
                $target->touch($columns);
                $this->fail('An empty touch target must be rejected.');
            } catch (InvalidArgumentException) {
                $this->assertSame(['name' => 'dirty'], $model->getDirty());
            }
        }

        $this->assertSame('original', $connection->table('stub')->value('name'));
    }

    public function testWithoutTimestampsSkipsTheDefaultTouch(): void
    {
        $model = new ModelStub;
        $model->exists = true;

        ModelStub::withoutTimestamps(fn () => $model->touch());

        $this->assertFalse($model->isDirty());
    }

    public function testTouchingModelWithTimestamps(): void
    {
        $this->assertFalse(
            Model::isIgnoringTouch(Model::class)
        );
    }

    public function testNotTouchingModelWithUpdatedAtNull(): void
    {
        $this->assertTrue(
            Model::isIgnoringTouch(ModelWithUpdatedAtNull::class)
        );
    }

    public function testNotTouchingModelWithoutTimestamps(): void
    {
        $this->assertTrue(
            Model::isIgnoringTouch(ModelWithoutTimestamps::class)
        );
    }

    public function testGetOriginalCastsAttributes(): void
    {
        $model = new CastingStub;
        $model->intAttribute = '1';
        $model->floatAttribute = '0.1234';
        $model->stringAttribute = 432;
        $model->boolAttribute = '1';
        $model->booleanAttribute = '0';
        $stdClass = new stdClass;
        $stdClass->json_key = 'json_value';
        $model->objectAttribute = $stdClass;
        $array = [
            'foo' => 'bar',
        ];
        $collection = collect($array);
        $model->arrayAttribute = $array;
        $model->jsonAttribute = $array;
        $model->jsonAttributeWithUnicode = $array;
        $model->collectionAttribute = $collection;

        $model->syncOriginal();

        $model->intAttribute = 2;
        $model->floatAttribute = 0.443;
        $model->stringAttribute = '12';
        $model->boolAttribute = true;
        $model->booleanAttribute = false;
        $model->objectAttribute = $stdClass;
        $model->arrayAttribute = [
            'foo' => 'bar2',
        ];
        $model->jsonAttribute = [
            'foo' => 'bar2',
        ];
        $model->jsonAttributeWithUnicode = [
            'foo' => 'bar2',
        ];
        $model->collectionAttribute = collect([
            'foo' => 'bar2',
        ]);

        $this->assertIsInt($model->getOriginal('intAttribute'));
        $this->assertEquals(1, $model->getOriginal('intAttribute'));
        $this->assertEquals(2, $model->intAttribute);
        $this->assertEquals(2, $model->getAttribute('intAttribute'));

        $this->assertIsFloat($model->getOriginal('floatAttribute'));
        $this->assertSame(0.1234, $model->getOriginal('floatAttribute'));
        $this->assertSame(0.443, $model->floatAttribute);

        $this->assertIsString($model->getOriginal('stringAttribute'));
        $this->assertSame('432', $model->getOriginal('stringAttribute'));
        $this->assertSame('12', $model->stringAttribute);

        $this->assertIsBool($model->getOriginal('boolAttribute'));
        $this->assertTrue($model->getOriginal('boolAttribute'));
        $this->assertTrue($model->boolAttribute);

        $this->assertIsBool($model->getOriginal('booleanAttribute'));
        $this->assertFalse($model->getOriginal('booleanAttribute'));
        $this->assertFalse($model->booleanAttribute);

        $this->assertEquals($stdClass, $model->getOriginal('objectAttribute'));
        $this->assertEquals($model->getAttribute('objectAttribute'), $model->getOriginal('objectAttribute'));

        $this->assertEquals($array, $model->getOriginal('arrayAttribute'));
        $this->assertEquals(['foo' => 'bar'], $model->getOriginal('arrayAttribute'));
        $this->assertEquals(['foo' => 'bar2'], $model->getAttribute('arrayAttribute'));

        $this->assertEquals($array, $model->getOriginal('jsonAttribute'));
        $this->assertEquals(['foo' => 'bar'], $model->getOriginal('jsonAttribute'));
        $this->assertEquals(['foo' => 'bar2'], $model->getAttribute('jsonAttribute'));

        $this->assertEquals($array, $model->getOriginal('jsonAttributeWithUnicode'));
        $this->assertEquals(['foo' => 'bar'], $model->getOriginal('jsonAttributeWithUnicode'));
        $this->assertEquals(['foo' => 'bar2'], $model->getAttribute('jsonAttributeWithUnicode'));

        $this->assertEquals(['foo' => 'bar'], $model->getOriginal('collectionAttribute')->toArray());
        $this->assertEquals(['foo' => 'bar2'], $model->getAttribute('collectionAttribute')->toArray());
    }

    public function testCastsMethodHasPriorityOverCastsProperty(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'duplicatedAttribute' => '1',
        ], true);

        $this->assertIsInt($model->duplicatedAttribute);
        $this->assertEquals(1, $model->duplicatedAttribute);
        $this->assertEquals(1, $model->getAttribute('duplicatedAttribute'));
    }

    public function testCastsMethodIsTakenInConsiderationOnSerialization(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'duplicatedAttribute' => '1',
        ], true);

        $model = unserialize(serialize($model));

        $this->assertIsInt($model->duplicatedAttribute);
        $this->assertEquals(1, $model->duplicatedAttribute);
        $this->assertEquals(1, $model->getAttribute('duplicatedAttribute'));
    }

    public function testCastOnArrayFormatWithOneElement(): void
    {
        $model = new CastingStub;
        $model->setRawAttributes([
            'singleElementInArrayAttribute' => '{"bar": "foo"}',
        ]);
        $model->syncOriginal();

        $this->assertInstanceOf(BaseCollection::class, $model->singleElementInArrayAttribute);
        $this->assertEquals(['bar' => 'foo'], $model->singleElementInArrayAttribute->toArray());
        $this->assertEquals(['bar' => 'foo'], $model->getAttribute('singleElementInArrayAttribute')->toArray());
    }

    public function testUsingStringableObjectCastUsesStringRepresentation(): void
    {
        $model = new CastingStub;

        $this->assertSame('int', $model->getCasts()['castStringableObject']);
    }

    public function testMergeingStringableObjectCastUSesStringRepresentation(): void
    {
        $stringable = new StringableCastBuilder;
        $stringable->cast = 'test';

        $model = (new CastingStub)->mergeCasts([
            'something' => $stringable,
        ]);

        $this->assertSame('test', $model->getCasts()['something']);
    }

    public function testUsingPlainObjectAsCastThrowsException(): void
    {
        $model = new CastingStub;

        $this->expectExceptionObject(new InvalidArgumentException('The cast object for the something attribute must implement Stringable.'));

        $model->mergeCasts([
            'something' => (object) [],
        ]);
    }

    public function testUnsavedModel(): void
    {
        $user = new UnsavedModel;
        $user->name = null;

        $this->assertNull($user->name);
    }

    public function testDiscardChanges(): void
    {
        $user = new ModelStub([
            'name' => 'Taylor Otwell',
        ]);

        $this->assertNotEmpty($user->isDirty());
        $this->assertNull($user->getOriginal('name'));
        $this->assertSame('Taylor Otwell', $user->getAttribute('name'));

        $user->discardChanges();

        $this->assertEmpty($user->isDirty());
        $this->assertNull($user->getOriginal('name'));
        $this->assertNull($user->getAttribute('name'));
    }

    public function testDiscardChangesWithCasts(): void
    {
        $model = new ModelWithPrimitiveCasts;

        $model->address_line_one = '123 Main Street';

        $this->assertSame('123 Main Street', $model->address->lineOne);
        $this->assertSame('123 MAIN STREET', $model->address_in_caps);

        $model->discardChanges();

        $this->assertNull($model->address->lineOne);
        $this->assertNull($model->address_in_caps);
    }

    public function testHasAttribute(): void
    {
        $user = new ModelStub([
            'name' => 'Mateus',
        ]);

        $this->assertTrue($user->hasAttribute('name'));
        $this->assertTrue($user->hasAttribute('password'));
        $this->assertTrue($user->hasAttribute('castedFloat'));
        $this->assertFalse($user->hasAttribute('nonexistent'));
        $this->assertFalse($user->hasAttribute('belongsToStub'));
    }

    public function testZeroNamedAttributesUseNormalAttributeAccess(): void
    {
        $model = new ModelStub;
        $model->setAttribute('0', '42');
        $model->mergeCasts(['0' => 'integer']);

        $this->assertTrue($model->hasAttribute('0'));
        $this->assertSame(42, $model->getAttribute('0'));
        $this->assertSame(42, $model->{'0'});
        $this->assertFalse($model->hasAttribute(''));
        $this->assertNull($model->getAttribute(''));
    }

    public function testSeparatorOnlyNamesDoNotInvokeTheAttributeMethodsAsMutators(): void
    {
        $model = new class extends Model {};
        $model->setRawAttributes(['id' => 7, '_' => 'id']);

        $this->assertFalse($model->hasAttribute('-'));
        $this->assertNull($model->getAttribute('-'));
        $this->assertSame('id', $model->getAttribute('_'));
        $model->setAttribute('_', 'updated');
        $this->assertSame('updated', $model->getAttribute('_'));
    }

    public function testAnEmptyAttributeNameIsNeverRead(): void
    {
        $model = new class extends Model {};
        $model->setRelation('', 'loaded');
        $this->assertNull($model->getAttribute(''));

        $model->setRawAttributes(['' => 'stored']);
        $model->exists = true;

        $this->assertNull($model->getAttribute(''));
    }

    public function testModelToJsonSucceedsWithPriorErrors(): void
    {
        $user = new ModelStub(['name' => 'Mateus']);

        // Simulate a JSON error
        json_decode('{');
        $this->assertNotSame(JSON_ERROR_NONE, json_last_error());

        $this->assertSame('{"name":"Mateus"}', $user->toJson(JSON_THROW_ON_ERROR));
    }

    public function testModelToPrettyJson(): void
    {
        $user = new ModelStub(['name' => 'Mateus', 'active' => true, 'number' => '123']);
        $results = $user->toPrettyJson();
        $expected = $user->toJson(JSON_PRETTY_PRINT);

        $this->assertJsonStringEqualsJsonString($expected, $results);
        $this->assertSame($expected, $results);
        $this->assertStringContainsString("\n", $results);
        $this->assertStringContainsString('    ', $results);

        $results = $user->toPrettyJson(JSON_NUMERIC_CHECK);
        $this->assertStringContainsString("\n", $results);
        $this->assertStringContainsString('    ', $results);
        $this->assertStringContainsString('"number": 123', $results);
    }

    public function testFillableWithMutators(): void
    {
        $model = new ModelWithMutators;
        $model->fillable(['full_name', 'full_address']);
        $model->fill(['id' => 1, 'full_name' => 'John Doe', 'full_address' => '123 Main Street, Anytown']);

        $this->assertNull($model->id);
        $this->assertSame('John', $model->first_name);
        $this->assertSame('Doe', $model->last_name);
        $this->assertSame('123 Main Street', $model->address_line_one);
        $this->assertSame('Anytown', $model->address_line_two);
    }

    public function testGuardedWithMutators(): void
    {
        $model = new ModelWithMutators;
        $model->guard(['id']);
        $model->fill(['id' => 1, 'full_name' => 'John Doe', 'full_address' => '123 Main Street, Anytown']);

        $this->assertNull($model->id);
        $this->assertSame('John', $model->first_name);
        $this->assertSame('Doe', $model->last_name);
        $this->assertSame('123 Main Street', $model->address_line_one);
        $this->assertSame('Anytown', $model->address_line_two);
    }

    public function testGuardedAttributesCannotBeBypassed(): void
    {
        // Test that guarded attributes with set-mutators cannot be bypassed
        // via alternate spellings (e.g., 'is-admin' vs 'is_admin', 'ro-le' vs 'role')
        // This addresses the vulnerability where normalized key paths (Str::studly/camel)
        // could bypass literal guard comparisons.
        $model = new GuardedAttributeTestModel;

        $resolver = Double::for(Resolver::class)->strict();
        GuardedAttributeTestModel::setConnectionResolver($resolver);
        $connection = Double::for(Connection::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $schemaBuilder = Double::for(SchemaBuilder::class)->strict();
        $schemaBuilder->allows('getColumnListing')->returns(['id', 'is_admin', 'role', 'name']);
        $connection->allows('getSchemaBuilder')->returns($schemaBuilder);

        // Test: attempt to bypass guard using hyphenated spelling of 'is_admin' (classic mutator)
        $model->fill(['is-admin' => true, 'name' => 'Test User']);
        $this->assertFalse($model->is_admin, 'Guarded attribute (classic mutator) with hyphen spelling should not be fillable');
        $this->assertSame('Test User', $model->name, 'Non-guarded attributes should still be fillable');

        // Test: attempt to bypass guard using hyphenated spelling of 'role' (Attribute mutator)
        $model = new GuardedAttributeTestModel;
        $model->fill(['ro-le' => 'admin', 'name' => 'Test User']);
        $this->assertNull($model->role, 'Guarded attribute (Attribute mutator) with hyphen spelling should not be fillable');
        $this->assertSame('Test User', $model->name, 'Non-guarded attributes should work');

        // Test: control - exact guarded keys should also be blocked
        $model = new GuardedAttributeTestModel;
        $model->fill(['is_admin' => true, 'role' => 'admin', 'name' => 'Test User']);
        $this->assertFalse($model->is_admin, 'Exact guarded key (classic mutator) should be protected');
        $this->assertNull($model->role, 'Exact guarded key (Attribute mutator) should be protected');
        $this->assertSame('Test User', $model->name, 'Non-guarded attributes should work');
    }

    public function testGuardedAttributeSpellingsOnlyMatchKeysThatReachTheGuardedSetter(): void
    {
        $resolver = Double::for(Resolver::class)->strict();
        GuardedDistinctColumnTestModel::setConnectionResolver($resolver);
        $connection = Double::for(Connection::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $schemaBuilder = Double::for(SchemaBuilder::class)->strict();
        $schemaBuilder->allows('getColumnListing')->returns(['id', 'user_name', 'username']);
        $connection->allows('getSchemaBuilder')->returns($schemaBuilder);

        $model = (new GuardedDistinctColumnTestModel)->fill(['user_name' => 'guarded', 'username' => 'taylor']);

        $this->assertArrayNotHasKey('user_name', $model->getAttributes());
        $this->assertSame('taylor', $model->username);
    }

    public function testMassAssignmentDoesNotCacheRejectedNames(): void
    {
        $resolver = Double::for(Resolver::class)->strict();
        AttributeLookupTestModel::setConnectionResolver($resolver);
        $connection = Double::for(Connection::class)->strict();
        $resolver->allows('connection')->returns($connection);
        $schemaBuilder = Double::for(SchemaBuilder::class)->strict();
        $schemaBuilder->allows('getColumnListing')->returns(['id', 'email']);
        $connection->allows('getSchemaBuilder')->returns($schemaBuilder);

        $model = (new AttributeLookupTestModel)->fill([
            'email' => 'taylor@example.com',
            'display_name' => 'Taylor',
            'displayName' => 'Taylor Otwell',
            'display__name' => 'Otwell',
            'nick_name' => 'tay',
            'unknown' => 'value',
            "bad\xFF" => 'value',
        ]);

        $this->assertSame(['email' => 'taylor@example.com', 'display_name' => 'Otwell', 'nickname' => 'tay'], $model->getAttributes());
        $this->assertSame('taylor@example.com', $model->email);
        $this->assertSame('OTWELL', $model->display_name);
        $this->assertSame('', $model->display__name);
        $this->assertSame('TAY', $model->nickname);
        $this->assertEqualsCanonicalizing(
            ['email', 'display_name', 'displayName', 'display__name', 'nick_name', 'nickname'],
            array_keys($this->attributeMethodNames(AttributeLookupTestModel::class))
        );
        $this->assertArrayNotHasKey('display__name', (new ReflectionProperty(StrCache::class, 'studlyCache'))->getValue());
        $this->assertArrayNotHasKey('unknown', (new ReflectionProperty(StrCache::class, 'studlyCache'))->getValue());

        Model::preventSilentlyDiscardingAttributes();

        foreach (['unknown' => 'unknown', 'malformed' => "bad\xFF", 'too long for a regex' => str_repeat('a', 70000)] as $label => $key) {
            try {
                (new AttributeLookupTestModel)->fill([$key => 'value']);
                $this->fail("Expected the {$label} key to be rejected.");
            } catch (MassAssignmentException) {
            }
        }
    }

    public function testAttributeLookupsDropTheOlderHalfAtTheLimit(): void
    {
        $limit = (new ReflectionClassConstant(Model::class, 'MAX_ATTRIBUTE_LOOKUPS'))->getValue();
        $model = new AttributeLookupTestModel;

        for ($i = 0; $i < $limit; ++$i) {
            $model->hasAttributeGetMutator("report_{$i}");
            $model->hasAttributeSetMutator("report_{$i}");
            $model->setAttribute("report_{$i}", $i);
            $model->getAttribute("report_{$i}");
        }

        $this->assertCount($limit, $this->attributeMethodNames(AttributeLookupTestModel::class));

        $model->hasGetMutator('email');
        $names = $this->attributeMethodNames(AttributeLookupTestModel::class);

        $this->assertCount(intdiv($limit, 2) + 1, $names);
        $this->assertArrayNotHasKey('report_0', $names);
        $this->assertArrayHasKey('report_' . ($limit - 1), $names);
        $this->assertArrayHasKey('email', $names);

        foreach (['attributeMutatorCache', 'getAttributeMutatorCache', 'setAttributeMutatorCache', 'directAttributes', 'directWrites'] as $property) {
            $results = (new ReflectionProperty(Model::class, $property))->getValue()[AttributeLookupTestModel::class];

            $this->assertArrayNotHasKey('report_0', $results);
            $this->assertArrayHasKey('report_' . ($limit - 1), $results);
        }
    }

    public function testOverlappingGuardChecksDoNotCacheRejectedNames(): void
    {
        $model = new YieldingGuardTestModel;

        $this->assertSame(
            [true, true],
            parallel([
                static fn (): bool => $model->isGuarded('first_rejected'),
                static fn (): bool => $model->isGuarded('second_rejected'),
            ])
        );

        $model->hasGetMutator('email');

        $this->assertSame(['email'], array_keys($this->attributeMethodNames(YieldingGuardTestModel::class)));
    }

    public function testChildCoroutineOfAGuardCheckCachesNames(): void
    {
        $this->assertTrue((new ChildCoroutineGuardTestModel)->isGuarded('rejected'));

        $this->assertSame(['email'], array_keys($this->attributeMethodNames(ChildCoroutineGuardTestModel::class)));
    }

    public function testAttributeLookupsPreserveUnicodeNamesAndExtensionHooks(): void
    {
        $model = new AttributeLookupHookTestModel;
        $model->display_name = 'Taylor';

        $this->assertSame('élève', $model->élève);
        $this->assertSame('https://hypervel.org', $model->url);
        $this->assertArrayHasKey('url', $this->attributeMethodNames(AttributeLookupHookTestModel::class));
        $this->assertSame('title', $model->title);
        $this->assertSame('labelled', $model->label);
        $this->assertSame(['setDisplayNameAttribute'], $model->calledSetters);
    }

    public function testCollectedByAttribute(): void
    {
        $model = new ModelWithCollectedByAttribute;
        $collection = $model->newCollection([$model]);

        $this->assertInstanceOf(CustomEloquentCollection::class, $collection);
    }

    public function testPositionalCollectedByAttribute(): void
    {
        $model = new ModelWithPositionalCollectedByAttribute;
        $collection = $model->newCollection([$model]);

        $this->assertInstanceOf(CustomEloquentCollection::class, $collection);
    }

    public function testCollectedByAttributeIsInherited(): void
    {
        $model = new ModelChildWithCollectedByAttribute;
        $collection = $model->newCollection([$model]);

        $this->assertInstanceOf(CustomEloquentCollection::class, $collection);
    }

    public function testCollectedByAttributeIsInheritedThroughAbstractParent(): void
    {
        $model = new ModelConcreteChildOfAbstractWithCollectedByAttribute;
        $collection = $model->newCollection([$model]);

        $this->assertInstanceOf(CustomEloquentCollection::class, $collection);
    }

    public function testNewCollectionWorksForConcreteModelExtendingAbstractModel(): void
    {
        $model = new ModelConcreteChild;
        $collection = $model->newCollection([$model]);

        $this->assertInstanceOf(Collection::class, $collection);
    }

    public function testCollectedByAttributeOnChildOverridesParent(): void
    {
        $model = new ModelChildWithCollectedByAttributeOverride;
        $collection = $model->newCollection([$model]);

        $this->assertInstanceOf(CustomChildEloquentCollection::class, $collection);
    }

    public function testMalformedCollectedByAttributeFailsFast(): void
    {
        $this->expectException(ArgumentCountError::class);

        (new ModelWithMalformedCollectedByAttribute)->newCollection();
    }

    public function testUseFactoryAttribute(): void
    {
        $model = new ModelWithUseFactoryAttribute;
        $instance = ModelWithUseFactoryAttribute::factory()->make(['name' => 'test name']);
        $factory = ModelWithUseFactoryAttribute::factory();
        $this->assertInstanceOf(ModelWithUseFactoryAttribute::class, $instance);
        $this->assertInstanceOf(ModelWithUseFactoryAttributeFactory::class, $model::factory());
        $this->assertInstanceOf(ModelWithUseFactoryAttributeFactory::class, $model::newFactory());
        $this->assertEquals(ModelWithUseFactoryAttribute::class, $factory->modelName());
        $this->assertSame('test name', $instance->name); // Small smoke test to ensure the factory is working
    }

    public function testNestedModelBootingIsDisallowed(): void
    {
        $this->expectExceptionMessageMatches('/The \[(.+)] method may not be called on model \[(.+)\] while it is being booted\./');

        $model = new class extends Model {
            /**
             * Bootstrap the model and its traits.
             */
            protected static function boot(): void
            {
                parent::boot();

                $tableName = (new self)->getTable();
            }
        };
    }

    public function testUseCustomBuilderWithUseEloquentBuilderAttribute(): void
    {
        $model = new ModelWithUseEloquentBuilderAttributeStub;

        $query = $this->createStub(BaseBuilder::class);
        $eloquentBuilder = $model->newEloquentBuilder($query);

        $this->assertInstanceOf(CustomBuilder::class, $eloquentBuilder);
    }

    public function testUseEloquentBuilderAttributeIsInherited(): void
    {
        $model = new EloquentModelInheritingBuilderStub;

        $query = $this->createStub(BaseBuilder::class);

        $this->assertInstanceOf(CustomBuilder::class, $model->newEloquentBuilder($query));
    }

    public function testUseEloquentBuilderAttributeOnChildClassOverridesParentAttribute(): void
    {
        $model = new EloquentModelOverridingBuilderStub;

        $query = $this->createStub(BaseBuilder::class);

        $this->assertInstanceOf(ChildCustomBuilder::class, $model->newEloquentBuilder($query));
    }

    public function testDefaultBuilderIsUsedWhenUseEloquentBuilderAttributeIsNotPresent(): void
    {
        $model = new ModelWithoutUseEloquentBuilderAttributeStub;

        $query = $this->createStub(BaseBuilder::class);
        $eloquentBuilder = $model->newEloquentBuilder($query);

        $this->assertNotInstanceOf(CustomBuilder::class, $eloquentBuilder);
    }

    public function testRouteKeyCanBeResolvedFromAttribute(): void
    {
        $model = new ModelWithRouteKeyAttributeStub;

        $this->assertSame('slug', $model->getRouteKeyName());
    }

    public function testRouteKeyAttributeIsInherited(): void
    {
        $model = new ModelInheritingRouteKeyAttributeStub;

        $this->assertSame('slug', $model->getRouteKeyName());
    }

    public function testDefaultsMethodSetsDefaultAttributeValues(): void
    {
        $model = new ModelWithDefaultsMethodStub;

        $this->assertSame(['status' => 'draft', 'views' => 0], $model->getAttributes());
        $this->assertFalse($model->isDirty());
    }

    public function testDefaultsMethodTakesPrecedenceOverAttributesProperty(): void
    {
        $model = new ModelWithDefaultsMethodAndPropertyStub;

        $this->assertSame(['title' => 'Untitled', 'status' => 'draft'], $model->getAttributes());
    }

    public function testDefaultsMethodValuesMayBeOverriddenOnInstantiation(): void
    {
        $model = new ModelWithDefaultsMethodStub(['status' => 'published']);

        $this->assertSame(['status' => 'published', 'views' => 0], $model->getAttributes());
    }

    public function testDefaultsMethodIsNotAppliedToExistingModels(): void
    {
        $model = (new ModelWithDefaultsMethodStub)->newFromBuilder(['status' => 'published']);

        $this->assertSame(['status' => 'published'], $model->getAttributes());
        $this->assertFalse($model->isDirty());
    }

    public function testDefaultsMethodIsNotReappliedWhenUnserializing(): void
    {
        $model = new ModelWithDefaultsMethodStub(['status' => 'published']);

        $model = unserialize(serialize($model));

        $this->assertSame(['status' => 'published', 'views' => 0], $model->getAttributes());
    }

    public function testDefaultsMethodIsEvaluatedForEachNewModel(): void
    {
        ModelWithRuntimeDefaultsStub::$trialDays = 14;

        $this->assertSame(['trial_days' => 14], (new ModelWithRuntimeDefaultsStub)->getAttributes());

        ModelWithRuntimeDefaultsStub::$trialDays = 30;

        $this->assertSame(['trial_days' => 30], (new ModelWithRuntimeDefaultsStub)->getAttributes());
    }

    /**
     * Create the "stub" table on an in-memory connection used by every model.
     */
    protected function newStubConnection(bool $unique = false): SQLiteConnection
    {
        $connection = $this->useInMemoryConnection();
        $pdo = $connection->getPdo();
        $pdo->exec('create table "stub" ("id" integer primary key autoincrement, "name" text, "created_at" text, "updated_at" text)');

        if ($unique) {
            $pdo->exec('create unique index "stub_name_unique" on "stub" ("name")');
        }

        return $connection;
    }

    /**
     * Record the names of the model events fired from now on.
     */
    protected function recordEvents(): NativeArrayObject
    {
        $log = new NativeArrayObject;
        $events = new EventDispatcher;
        $events->listen('eloquent.*', function (string $event) use ($log): void {
            $name = strstr($event, ':', true);

            if (! in_array($name, ['eloquent.booting', 'eloquent.booted'], true)) {
                $log[] = $name;
            }
        });
        Model::setEventDispatcher($events);

        return $log;
    }

    /**
     * Create a query builder on a fresh in-memory connection.
     */
    protected function newBuilder(): Builder
    {
        return new Builder((new SQLiteConnection(new PDO('sqlite::memory:')))->query());
    }

    /**
     * Get the attribute method names cached for the given model class.
     */
    protected function attributeMethodNames(string $class): array
    {
        return (new ReflectionProperty(Model::class, 'attributeMethodNames'))->getValue()[$class] ?? [];
    }
}

class CustomBuilder extends Builder
{
}

class ChildCustomBuilder extends Builder
{
}

#[UseEloquentBuilder(CustomBuilder::class)]
class ModelWithUseEloquentBuilderAttributeStub extends Model
{
}

class EloquentModelInheritingBuilderStub extends ModelWithUseEloquentBuilderAttributeStub
{
}

#[UseEloquentBuilder(ChildCustomBuilder::class)]
class EloquentModelOverridingBuilderStub extends ModelWithUseEloquentBuilderAttributeStub
{
}

class ModelWithoutUseEloquentBuilderAttributeStub extends Model
{
}

#[RouteKey('slug')]
class ModelWithRouteKeyAttributeStub extends Model
{
}

class ModelInheritingRouteKeyAttributeStub extends ModelWithRouteKeyAttributeStub
{
}

class ModelWithDefaultsMethodStub extends Model
{
    protected array $guarded = [];

    /**
     * Get the default attribute values for the model.
     */
    protected function defaults(): array
    {
        return ['status' => 'draft', 'views' => 0];
    }
}

class ModelWithRuntimeDefaultsStub extends Model
{
    public static int $trialDays = 14;

    /**
     * Get the default attribute values for the model.
     */
    protected function defaults(): array
    {
        return ['trial_days' => static::$trialDays];
    }
}

class ModelWithDefaultsMethodAndPropertyStub extends Model
{
    protected array $attributes = [
        'title' => 'Untitled',
        'status' => 'pending',
    ];

    /**
     * Get the default attribute values for the model.
     */
    protected function defaults(): array
    {
        return ['status' => 'draft'];
    }
}

class TestObserverStub
{
    public function creating()
    {
    }

    public function saved()
    {
    }
}

class TestAnotherObserverStub
{
    public function creating()
    {
    }

    public function saved()
    {
    }
}

class TestThirdObserverStub
{
    public function creating()
    {
    }

    public function saved()
    {
    }
}

class ModelStub extends Model
{
    public UnitEnum|string|null $connection = null;

    public array $scopesCalled = [];

    protected ?string $table = 'stub';

    protected array $guarded = [];

    protected array $casts = ['castedFloat' => 'float'];

    public function getListItemsAttribute($value)
    {
        return json_decode($value, true);
    }

    public function setListItemsAttribute($value)
    {
        $this->attributes['list_items'] = json_encode($value);
    }

    public function getPasswordAttribute()
    {
        return '******';
    }

    public function setPasswordAttribute($value)
    {
        $this->attributes['password_hash'] = sha1($value);
    }

    public function belongsToStub()
    {
        return $this->belongsTo(SaveStub::class);
    }

    public function morphToStub()
    {
        return $this->morphTo();
    }

    public function morphToStubWithKeys()
    {
        return $this->morphTo(null, 'type', 'id');
    }

    public function morphToStubWithName()
    {
        return $this->morphTo('someName');
    }

    public function morphToStubWithNameAndKeys()
    {
        return $this->morphTo('someName', 'type', 'id');
    }

    public function belongsToExplicitKeyStub()
    {
        return $this->belongsTo(SaveStub::class, 'foo');
    }

    public function incorrectRelationStub()
    {
        return 'foo';
    }

    public function getDates(): array
    {
        return [];
    }

    public function getAppendableAttribute()
    {
        return 'appended';
    }

    public function scopePublished(Builder $builder)
    {
        $this->scopesCalled[] = 'published';
    }

    public function scopeCategory(Builder $builder, $category)
    {
        $this->scopesCalled['category'] = $category;
    }

    public function scopeFramework(Builder $builder, $framework, $version)
    {
        $this->scopesCalled['framework'] = [$framework, $version];
    }

    public function scopeDate(Builder $builder, CarbonInterface $date)
    {
        $this->scopesCalled['date'] = $date;
    }
}

class ExistenceCheckModel extends ModelStub
{
    public ?Closure $duringExistenceCheck = null;

    /**
     * Run the hook once, before resolving the probed attribute.
     */
    public function getAttribute(string $key): mixed
    {
        if ($hook = $this->duringExistenceCheck) {
            $this->duringExistenceCheck = null;
            $hook();
        }

        return parent::getAttribute($key);
    }

    /**
     * Read a virtual attribute backed by another column.
     */
    public function getVirtualAttribute(): mixed
    {
        return $this->source;
    }
}

trait FooBarTrait
{
    public $fooBarIsInitialized = false;

    public function initializeFooBarTrait()
    {
        $this->fooBarIsInitialized = true;
    }
}

class ModelStubWithTrait extends ModelStub
{
    use FooBarTrait;
}

trait BootCountingTrait
{
    public static int $bootCount = 0;

    public static function bootBootCountingTrait(): void
    {
        ++static::$bootCount;
    }
}

class ModelStubWithBootingTrait extends ModelStub
{
    use BootCountingTrait;
    use FooBarTrait;
}

class CustomSegmentModel extends Model
{
    /**
     * Get the model's custom joining table segment.
     */
    public function joiningTableSegment(): string
    {
        return 'custom';
    }
}

class CamelStub extends ModelStub
{
    public static bool $snakeAttributes = false;
}

class DateModelStub extends ModelStub
{
    public function getDates(): array
    {
        return ['created_at', 'updated_at'];
    }
}

class SaveStub extends Model
{
    protected ?string $table = 'save_stub';

    protected array $guarded = [];

    public function save(bool $touch = true): void
    {
        $this->fireModelEvent('saving', true);

        $_SERVER['__eloquent.saved'] = true;

        $this->fireModelEvent('saved', false);
    }

    public function setIncrementing(bool $value): static
    {
        $this->incrementing = $value;

        return $this;
    }

    /**
     * Get a mock connection that creates real query builders.
     */
    public function getConnection(): Connection
    {
        $mock = Double::for(Connection::class)->strict();
        $grammar = new Grammar($mock);
        $mock->allows('getQueryGrammar')->returns($grammar);
        $processor = new Processor;
        $mock->allows('getPostProcessor')->returns($processor);
        $mock->allows('getWritableName')->returns('name');
        $mock->allows('query')->resolves(function () use ($mock, $grammar, $processor): BaseBuilder {
            return new BaseBuilder($mock, $grammar, $processor);
        });

        return $mock;
    }
}

class KeyTypeModelStub extends ModelStub
{
    protected string $keyType = 'string';
}

class WithWhereHasStub extends Model
{
    public function foo()
    {
        return $this->hasMany(ModelStub::class);
    }
}

class WithoutRelationStub extends Model
{
    public array $with = ['foo'];

    protected array $guarded = [];

    public function getEagerLoads()
    {
        return $this->eagerLoads;
    }
}

class ModelWithoutTableStub extends Model
{
}

class BootingTestStub extends Model
{
    public static function unboot()
    {
        unset(static::$booted[static::class], static::$bootedCallbacks[static::class]);
    }

    public static function isBooted()
    {
        return array_key_exists(static::class, static::$booted);
    }
}

class AppendsStub extends Model
{
    protected array $appends = ['is_admin', 'camelCased', 'StudlyCased'];

    public function getIsAdminAttribute()
    {
        return 'admin';
    }

    public function getCamelCasedAttribute()
    {
        return 'camelCased';
    }

    public function getStudlyCasedAttribute()
    {
        return 'StudlyCased';
    }
}

class AppendsWithExistingAttributeStub extends Model
{
    protected array $guarded = [];

    protected array $appends = ['price'];

    /**
     * Get the price attribute.
     */
    protected function price(): Attribute
    {
        return Attribute::get(fn (mixed $value): mixed => $value);
    }
}

class EnumCastWithAccessorsStub extends Model
{
    protected array $casts = [
        'legacy_status' => StringStatus::class,
        'status' => StringStatus::class,
    ];

    public function getLegacyStatusAttribute(string $value): string
    {
        return StringStatus::from($value)->name;
    }

    protected function status(): Attribute
    {
        return Attribute::get(fn (string $value): string => StringStatus::from($value)->name);
    }
}

class AppendsCamelCaseAttributeStub extends Model
{
    protected array $appends = ['fullName'];

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => 'Taylor Otwell');
    }
}

class GetMutatorsStub extends Model
{
    public static function resetMutatorCache()
    {
        static::$mutatorCache = [];
    }

    public function getFirstNameAttribute()
    {
    }

    public function getMiddleNameAttribute()
    {
    }

    public function getLastNameAttribute()
    {
    }

    public function doNotgetFirstInvalidAttribute()
    {
    }

    public function doNotGetSecondInvalidAttribute()
    {
    }

    public function doNotgetThirdInvalidAttributeEither()
    {
    }

    public function doNotGetFourthInvalidAttributeEither()
    {
    }
}

class CastingStub extends Model
{
    protected array $casts = [
        'floatAttribute' => 'float',
        'boolAttribute' => 'bool',
        'objectAttribute' => 'object',
        'jsonAttribute' => 'json',
        'jsonAttributeWithUnicode' => 'json:unicode',
        'dateAttribute' => 'date',
        'timestampAttribute' => 'timestamp',
        'ascollectionAttribute' => AsCollection::class,
        'asCustomCollectionAsArrayAttribute' => [AsCollection::class, CustomCollection::class],
        'asEncryptedCollectionAttribute' => AsEncryptedCollection::class,
        'asEnumCollectionAttribute' => AsEnumCollection::class . ':' . StringStatus::class,
        'asEnumArrayObjectAttribute' => AsEnumArrayObject::class . ':' . StringStatus::class,
        'duplicatedAttribute' => 'string',
    ];

    protected function casts(): array
    {
        return [
            'intAttribute' => 'int',
            'stringAttribute' => 'string',
            'booleanAttribute' => 'boolean',
            'arrayAttribute' => 'array',
            'collectionAttribute' => 'collection',
            'datetimeAttribute' => 'datetime',
            'asarrayobjectAttribute' => AsArrayObject::class,
            'asStringableAttribute' => AsStringable::class,
            'asHtmlStringAttribute' => AsHtmlString::class,
            'asUriAttribute' => AsUri::class,
            'asFluentAttribute' => AsFluent::class,
            'asCustomCollectionAttribute' => AsCollection::using(CustomCollection::class),
            'asEncryptedArrayObjectAttribute' => AsEncryptedArrayObject::class,
            'asEncryptedCustomCollectionAttribute' => AsEncryptedCollection::using(CustomCollection::class),
            'asEncryptedCustomCollectionAsArrayAttribute' => [AsEncryptedCollection::class, CustomCollection::class],
            'asCustomEnumCollectionAttribute' => AsEnumCollection::of(StringStatus::class),
            'asCustomEnumArrayObjectAttribute' => AsEnumArrayObject::of(StringStatus::class),
            'singleElementInArrayAttribute' => [AsCollection::class],
            'duplicatedAttribute' => 'int',
            'asToObjectCast' => TestCast::class,
            'castStringableObject' => new StringableCastBuilder,
        ];
    }

    public function jsonAttributeValue()
    {
        return $this->attributes['jsonAttribute'];
    }

    public function jsonAttributeWithUnicodeValue()
    {
        return $this->attributes['jsonAttributeWithUnicode'];
    }

    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}

class LegacySettingsMutationModel extends Model
{
    /**
     * Update the existing settings and record their author.
     */
    public function setSettingsAttribute(array $value): void
    {
        $this->settings['theme'] = $value['theme'];
        $this->attributes['settings_updated_by'] = 7;
    }
}

class AttributeSettingsMutationModel extends Model
{
    /**
     * Update the existing settings and record their author.
     */
    protected function settings(): Attribute
    {
        return Attribute::set(function (array $value): array {
            $this->settings['theme'] = $value['theme'];
            $this->attributes['settings_updated_by'] = 7;

            return [];
        });
    }
}

class PartialAddressCast implements CastsAttributes
{
    /**
     * Return the address from its backing columns.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): Address
    {
        return new Address($attributes['address_line_one'], $attributes['address_line_two']);
    }

    /**
     * Return only the address columns changed by this write.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return array_diff_assoc([
            'address_line_one' => $value->lineOne,
            'address_line_two' => $value->lineTwo,
        ], $attributes);
    }
}

class AuditedSettingsCast implements CastsAttributes
{
    /**
     * Return the stored settings.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): Fluent
    {
        return new Fluent(json_decode($value, true));
    }

    /**
     * Store the settings and update their indexed theme.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string|false
    {
        $model->settings_theme = $value->theme;

        return json_encode($value);
    }
}

class MergingSettingsCast implements CastsInboundAttributes
{
    /**
     * Merge incoming settings with the model's current settings.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string|false
    {
        return json_encode(array_replace($model->{$key}->toArray(), $value));
    }
}

class EnumCastingStub extends Model
{
    protected array $casts = ['enumAttribute' => StringStatus::class];
}

class DynamicHiddenStub extends Model
{
    protected ?string $table = 'stub';

    protected array $guarded = [];

    public function getHidden(): array
    {
        return ['age', 'id'];
    }
}

class VisibleStub extends Model
{
    protected ?string $table = 'stub';

    protected array $visible = ['foo'];
}

class HiddenStub extends Model
{
    protected ?string $table = 'stub';

    protected array $hidden = ['foo'];
}

class DynamicVisibleStub extends Model
{
    protected ?string $table = 'stub';

    protected array $guarded = [];

    public function getVisible(): array
    {
        return ['name', 'id'];
    }
}

class NonIncrementingStub extends Model
{
    protected ?string $table = 'stub';

    protected array $guarded = [];

    public bool $incrementing = false;
}

class NoConnectionModelStub extends ModelStub
{
}

class DifferentConnectionModelStub extends ModelStub
{
    public UnitEnum|string|null $connection = 'different_connection';
}

class PrimaryUuidModelStub extends ModelStub
{
    use HasUuids;

    public bool $incrementing = false;

    protected string $keyType = 'string';

    public function getKeyName(): string
    {
        return 'uuid';
    }
}

class NonPrimaryUuidModelStub extends ModelStub
{
    use HasUuids;

    public function getKeyName(): string
    {
        return 'id';
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}

class PrimaryUlidModelStub extends ModelStub
{
    use HasUlids;

    public bool $incrementing = false;

    protected string $keyType = 'string';

    public function getKeyName(): string
    {
        return 'ulid';
    }
}

class NonPrimaryUlidModelStub extends ModelStub
{
    use HasUlids;

    public function getKeyName(): string
    {
        return 'id';
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }
}

#[ObservedBy(TestObserverStub::class)]
class ModelWithObserveAttributeStub extends ModelStub
{
}

class ModelCountingInstancesStub extends Model
{
    public static int $instances = 0;

    public function __construct(array $attributes = [])
    {
        ++static::$instances;

        parent::__construct($attributes);
    }
}

#[ObservedBy([TestObserverStub::class])]
class ModelWithObserveAttributeUsingArrayStub extends ModelStub
{
}

#[ObservedBy([TestObserverStub::class])]
class ModelWithObserveAttributeGrandparentStub extends ModelStub
{
}

#[ObservedBy([TestAnotherObserverStub::class])]
class ModelWithObserveAttributeParentStub extends ModelWithObserveAttributeGrandparentStub
{
}

#[ObservedBy([TestThirdObserverStub::class])]
class ModelWithObserveAttributeGrandchildStub extends ModelWithObserveAttributeParentStub
{
}

class SavingEventStub
{
}

class EventObjectStub extends Model
{
    protected array $dispatchesEvents = [
        'saving' => SavingEventStub::class,
    ];
}

class ModelWithoutTimestamps extends Model
{
    protected ?string $table = 'stub';

    public bool $timestamps = false;
}

class ModelWithUpdatedAtNull extends Model
{
    protected ?string $table = 'stub';

    public const ?string UPDATED_AT = null;
}

class UnsavedModel extends Model
{
    protected array $casts = ['name' => Uppercase::class];
}

class Uppercase implements CastsInboundAttributes
{
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_string($value) ? strtoupper($value) : $value;
    }
}

class CustomCollection extends BaseCollection
{
}

class ModelWithPrimitiveCasts extends Model
{
    public array $fillable = ['id'];

    public array $casts = [
        'backed_enum' => CastableBackedEnum::class,
        'items' => AsCollection::class,
        'inbound' => Uppercase::class,
        'address' => Address::class,
    ];

    public array $attributes = [
        'address_line_one' => null,
        'address_line_two' => null,
    ];

    public static function makePrimitiveCastsArray(): array
    {
        $toReturn = [];

        foreach (static::$primitiveCastTypes as $index => $primitiveCastType) {
            // The list contains normalized markers, while decimal declarations require a scale.
            $toReturn['primitive_cast_' . $index] = $primitiveCastType === 'decimal'
                ? 'decimal:2'
                : $primitiveCastType;
        }

        return $toReturn;
    }

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->mergeCasts(self::makePrimitiveCastsArray());
    }

    public function getThisIsFineAttribute($value)
    {
        return 'ok';
    }

    public function thisIsAlsoFine(): Attribute
    {
        return Attribute::get(fn () => 'ok');
    }

    public function addressInCaps(): Attribute
    {
        return Attribute::get(
            function () {
                $value = $this->getAttributes()['address_line_one'] ?? null;

                return is_string($value) ? strtoupper($value) : $value;
            }
        )->shouldCache();
    }
}

enum CastableBackedEnum: string
{
    case Value1 = 'value1';
}

class Address implements Castable
{
    public function __construct(
        public ?string $lineOne = null,
        public ?string $lineTwo = null
    ) {
    }

    public static function castUsing(array $arguments): CastsAttributes
    {
        return new class implements CastsAttributes {
            public function get(Model $model, string $key, mixed $value, array $attributes): Address
            {
                return new Address(
                    $attributes['address_line_one'],
                    $attributes['address_line_two']
                );
            }

            public function set(Model $model, string $key, mixed $value, array $attributes): array
            {
                return [
                    'address_line_one' => $value->lineOne ?? null,
                    'address_line_two' => $value->lineTwo ?? null,
                ];
            }
        };
    }
}

class RecursiveRelationshipsStub extends Model
{
    public int $saves = 0;

    public array $fillable = ['id', 'parent_id'];

    protected static WeakMap $recursionDetectionCache;

    public function getQueueableRelations(): array
    {
        try {
            $this->stepIn();

            return parent::getQueueableRelations();
        } finally {
            $this->stepOut();
        }
    }

    public function push(): void
    {
        try {
            $this->stepIn();

            parent::push();
        } finally {
            $this->stepOut();
        }
    }

    public function save(bool $touch = true): void
    {
        ++$this->saves;
    }

    public function relationsToArray(): array
    {
        try {
            $this->stepIn();

            return parent::relationsToArray();
        } finally {
            $this->stepOut();
        }
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id');
    }

    public function self(): BelongsTo
    {
        return $this->belongsTo(static::class, 'id');
    }

    protected static function getRecursionDetectionCache()
    {
        return static::$recursionDetectionCache ??= new WeakMap;
    }

    protected function getRecursionDepth(): int
    {
        $cache = static::getRecursionDetectionCache();

        return $cache->offsetExists($this) ? $cache->offsetGet($this) : 0;
    }

    protected function stepIn(): void
    {
        $depth = $this->getRecursionDepth();

        if ($depth > 1) {
            throw new RuntimeException('Recursion detected');
        }
        static::getRecursionDetectionCache()->offsetSet($this, $depth + 1);
    }

    protected function stepOut(): void
    {
        $cache = static::getRecursionDetectionCache();
        if ($depth = $this->getRecursionDepth()) {
            $cache->offsetSet($this, $depth - 1);
        } else {
            $cache->offsetUnset($this);
        }
    }
}

class ModelWithMutators extends Model
{
    public array $attributes = [
        'first_name' => null,
        'last_name' => null,
        'address_line_one' => null,
        'address_line_two' => null,
    ];

    protected function fullName(): Attribute
    {
        return Attribute::make(
            set: function (string $fullName) {
                [$firstName, $lastName] = explode(' ', $fullName);

                return [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ];
            }
        );
    }

    public function setFullAddressAttribute($fullAddress)
    {
        [$addressLineOne, $addressLineTwo] = explode(', ', $fullAddress);

        $this->attributes['address_line_one'] = $addressLineOne;
        $this->attributes['address_line_two'] = $addressLineTwo;
    }
}

#[CollectedBy(collectionClass: CustomEloquentCollection::class)]
class ModelWithCollectedByAttribute extends Model
{
}

#[CollectedBy(CustomEloquentCollection::class)]
class ModelWithPositionalCollectedByAttribute extends Model
{
}

class ModelChildWithCollectedByAttribute extends ModelWithCollectedByAttribute
{
}

abstract class ModelAbstractWithCollectedByAttribute extends ModelWithCollectedByAttribute
{
}

class ModelConcreteChildOfAbstractWithCollectedByAttribute extends ModelAbstractWithCollectedByAttribute
{
}

abstract class ModelAbstractParent extends Model
{
}

class ModelConcreteChild extends ModelAbstractParent
{
}

#[CollectedBy(collectionClass: CustomChildEloquentCollection::class)]
class ModelChildWithCollectedByAttributeOverride extends ModelWithCollectedByAttribute
{
}

#[CollectedBy]
class ModelWithMalformedCollectedByAttribute extends Model
{
}

class CustomEloquentCollection extends Collection
{
}

class CustomChildEloquentCollection extends Collection
{
}

class ModelWithUseFactoryAttributeFactory extends Factory
{
    public function definition(): array
    {
        return [];
    }
}

#[UseFactory(ModelWithUseFactoryAttributeFactory::class)]
class ModelWithUseFactoryAttribute extends Model
{
    use HasFactory;
}

trait TraitBootingCallbackTestStub
{
    public static function bootTraitBootingCallbackTestStub()
    {
        static::whenBooted(fn () => static::$bootHasFinished = true);
    }
}

class BootingCallbackTestStub extends Model
{
    use TraitBootingCallbackTestStub;

    public static bool $bootHasFinished = false;

    public static function unboot()
    {
        unset(static::$booted[static::class], static::$bootedCallbacks[static::class]);

        static::$bootHasFinished = false;
    }
}

class ChildBootingCallbackTestStub extends BootingCallbackTestStub
{
    public static bool $bootHasFinished = false;
}

class StringableCastBuilder implements NativeStringable
{
    public $cast = 'int';

    public function __toString()
    {
        return $this->cast;
    }
}

class GetCastsBootingStub extends Model
{
    protected array $guarded = [];

    protected function casts(): array
    {
        return ['foo' => 'integer'];
    }
}

class GetCastsSoftDeletingBootingStub extends Model
{
    use SoftDeletes;

    protected array $guarded = [];
}

class CastCacheInvalidClassStub extends Model
{
    protected array $guarded = [];

    protected array $casts = ['foo' => '\This\Class\Does\Not\Exist'];
}

enum ConnectionName
{
    case Foo;
    case Bar;
}

enum ConnectionNameBacked: string
{
    case Foo = 'Foo';
    case Bar = 'Bar';
}

enum IntegerBackedConnectionName: int
{
    case Zero = 0;
}

abstract class ModelPrivateStateParentStub extends Model
{
    private string $state = 'parent';

    /**
     * Change the parent's private state.
     */
    public function changeParentState(string $state): void
    {
        $this->state = $state;
    }

    /**
     * Get the parent's private state.
     */
    public function parentState(): string
    {
        return $this->state;
    }
}

class ModelPrivateStateStub extends ModelPrivateStateParentStub
{
    public string $hookedLabel = 'label' {
        get => throw new LogicException('Serialization ran a get hook.');
        set => $value;
    }

    private string $state = 'child';

    private string $hookedState = 'hooked' {
        get => throw new LogicException('Serialization ran a get hook.');
        set => $value;
    }

    private string $virtual {
        get => 'virtual';
    }

    /**
     * Change the private state.
     */
    public function changeState(string $state): void
    {
        $this->state = $state;
    }

    /**
     * Change the private hooked state.
     */
    public function changeHookedState(string $state): void
    {
        $this->hookedState = $state;
    }

    /**
     * Get the private state.
     */
    public function state(): string
    {
        return $this->state;
    }
}

class ModelFilteredSleepStub extends Model
{
    protected string $transientToken = 'default';

    /**
     * Change the transient token.
     */
    public function changeTransientToken(string $token): void
    {
        $this->transientToken = $token;
    }

    /**
     * Get the transient token.
     */
    public function transientToken(): string
    {
        return $this->transientToken;
    }

    /**
     * Leave the transient token out of serialization.
     */
    public function __sleep(): array
    {
        return array_values(array_diff(parent::__sleep(), ['transientToken']));
    }
}

class GuardedDistinctColumnTestModel extends Model
{
    protected array $guarded = ['user_name'];
}

class GuardedAttributeTestModel extends Model
{
    protected array $guarded = ['is_admin', 'role'];

    public array $attributes = [
        'is_admin' => false,
        'role' => null,
        'name' => null,
    ];

    /**
     * Set the admin flag.
     */
    public function setIsAdminAttribute(mixed $value): void
    {
        $this->attributes['is_admin'] = (bool) $value;
    }

    /**
     * Get the role attribute.
     */
    protected function role(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => ['role' => (string) $value]
        );
    }
}

class AttributeLookupTestModel extends Model
{
    protected array $guarded = ['id'];

    /**
     * Get the display name.
     */
    public function getDisplayNameAttribute(?string $value): string
    {
        return strtoupper((string) $value);
    }

    /**
     * Set the display name.
     */
    public function setDisplayNameAttribute(string $value): void
    {
        $this->attributes['display_name'] = $value;
    }

    /**
     * Get or set the nickname.
     */
    protected function nickname(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => strtoupper((string) $value),
            set: fn (string $value) => ['nickname' => $value],
        );
    }
}

class AttributeLookupHookTestModel extends Model
{
    public array $calledSetters = [];

    /**
     * Determine if a set mutator exists for an attribute.
     */
    public function hasSetMutator(string $key): bool
    {
        return $key === 'display_name' || parent::hasSetMutator($key);
    }

    /**
     * Determine if a "Attribute" return type marked mutator exists for an attribute.
     */
    public function hasAttributeMutator(string $key): bool
    {
        return $key === 'label' || parent::hasAttributeMutator($key);
    }

    /**
     * Get the title.
     */
    public function getTitleAttribute(): string
    {
        return 'title';
    }

    /**
     * Get all of the attribute mutator methods.
     */
    protected static function getMutatorMethods(mixed $class): array
    {
        return [];
    }

    /**
     * Get the URL.
     */
    public function getURLAttribute(): string
    {
        return 'https://hypervel.org';
    }

    /**
     * Get the accented name.
     */
    protected function élève(): Attribute
    {
        return Attribute::get(fn () => 'élève');
    }

    /**
     * Get the label without declaring the return type.
     */
    protected function label() // @phpstan-ignore missingType.return (An untyped accessor is found only through the overridden hasAttributeMutator().)
    {
        return Attribute::get(fn () => 'labelled');
    }

    /**
     * Record setters resolved dynamically.
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (str_starts_with($method, 'set') && str_ends_with($method, 'Attribute')) {
            $this->calledSetters[] = $method;

            return null;
        }

        return parent::__call($method, $parameters);
    }
}

class YieldingGuardTestModel extends Model
{
    protected array $guarded = ['id'];

    /**
     * Let another coroutine run before checking the key's setters.
     */
    protected function isGuardableColumn(string $key): bool
    {
        usleep(1000);

        return $this->hasSetMutator($key) || $this->hasAttributeSetMutator($key);
    }
}

class ChildCoroutineGuardTestModel extends Model
{
    protected array $guarded = ['id'];

    /**
     * Look up a name in a child coroutine that copies the guard check's context, then reject the key.
     */
    protected function isGuardableColumn(string $key): bool
    {
        parallel([static fn () => (new static)->hasGetMutator('email')], copyContext: true);

        return false;
    }
}
