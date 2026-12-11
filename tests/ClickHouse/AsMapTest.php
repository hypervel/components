<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Eloquent\Casts\AsMap;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use TypeError;

use function array_reverse;
use function json_encode;

class AsMapTest extends TestCase
{
    public function testAssignmentConvertsArraysAndRetainsNativeMapsForStorage(): void
    {
        $model = new MapCastModel(['labels' => ['region' => 'eu']]);

        $this->assertInstanceOf(MapValue::class, $model->labels);
        $this->assertSame('eu', $model->labels['region']);
        $this->assertSame($model->labels, $model->getAttributes()['labels']);

        $map = MapValue::fromPairs([['region', 'eu'], ['region', 'us']], Type::map(Type::string(), Type::string()));
        $model->labels = $map;

        $this->assertSame($map, $model->labels);
        $this->assertSame($map, $model->getAttributes()['labels']);
        $this->assertSame([['region', 'eu'], ['region', 'us']], $model->labels->pairs());
    }

    public function testHydrationRetainsNativeMetadataWithoutMarkingTheAttributeDirty(): void
    {
        $map = MapValue::fromPairs([['region', 'eu']], Type::map(Type::string(), Type::string()));
        $model = (new MapCastModel)->setRawAttributes(['labels' => $map], true);

        $this->assertSame($map, $model->labels);
        $this->assertFalse($model->isDirty('labels'));

        $model->labels = ['region' => 'eu'];

        $this->assertFalse($model->isDirty('labels'));
        $model->labels = ['region' => 'us'];
        $this->assertTrue($model->isDirty('labels'));
    }

    public function testDirtyTrackingUsesOrderedPairsAndStrictNestedValues(): void
    {
        $model = new MapCastModel(['labels' => MapValue::fromPairs([
            ['a', (object) ['count' => 1, 'nested' => MapValue::fromArray(['b' => 2])]],
            ['a', null],
        ])]);
        $model->syncOriginal();
        $equivalent = MapValue::fromPairs([
            ['a', (object) ['nested' => MapValue::fromArray(['b' => 2]), 'count' => 1]],
            ['a', null],
        ]);
        $equivalent->get('a');
        $model->labels = $equivalent;

        $this->assertFalse($model->isDirty('labels'));

        $model->labels = MapValue::fromPairs(array_reverse($equivalent->pairs()));
        $this->assertTrue($model->isDirty('labels'));

        $model->labels = MapValue::fromPairs([
            ['a', (object) ['count' => '1', 'nested' => MapValue::fromArray(['b' => 2])]],
            ['a', null],
        ]);
        $this->assertTrue($model->isDirty('labels'));

        $model->labels = MapValue::fromPairs([$equivalent->pairs()[0]]);
        $this->assertTrue($model->isDirty('labels'));
    }

    public function testNullAndEmptyMapsRemainDistinct(): void
    {
        $model = new MapCastModel;
        $this->assertNull($model->labels);

        $model->labels = null;
        $model->syncOriginal();
        $this->assertNull($model->labels);
        $this->assertSame(['labels' => null], $model->toArray());
        $this->assertFalse($model->isDirty());

        $model->labels = [];
        $this->assertSame([], $model->labels->pairs());
        $this->assertTrue($model->isDirty('labels'));
        $model->syncOriginal();
        $model->labels = MapValue::fromArray([]);
        $this->assertFalse($model->isDirty('labels'));

        $model->labels = null;
        $this->assertTrue($model->isDirty('labels'));
    }

    public function testSerializationUsesTheMapProjectionWithoutChangingRawAttributes(): void
    {
        $map = MapValue::fromPairs([['region', null], ['region', 'eu']]);
        $model = new MapCastModel(['labels' => $map]);

        $this->assertSame(['labels' => ['region' => null]], $model->toArray());
        $this->assertSame('{"labels":{"region":null}}', $model->toJson());
        $this->assertSame($map, $model->getAttributes()['labels']);

        $pairs = [[[1, 2], 'first'], [[1, 2], 'second']];
        $model->labels = MapValue::fromPairs($pairs);

        $this->assertSame(['labels' => $pairs], $model->toArray());
        $this->assertSame(json_encode(['labels' => $pairs], JSON_THROW_ON_ERROR), $model->toJson());
        $this->assertSame($pairs, $model->getAttributes()['labels']->pairs());
    }

    public function testRawArrayDefaultsCompareWithTheirCastValue(): void
    {
        $model = (new MapCastModel)->setRawAttributes(['labels' => ['region' => 'eu']], true);

        $this->assertSame('eu', $model->labels['region']);
        $this->assertFalse($model->isDirty('labels'));
    }

    #[TestWith(['{"region":"eu"}'])]
    #[TestWith([42])]
    public function testUnsupportedStorageValuesFailWithoutJsonCoercion(mixed $value): void
    {
        $this->expectException(TypeError::class);

        new MapCastModel(['labels' => $value]);
    }
}

class MapCastModel extends Model
{
    public bool $incrementing = false;

    public bool $timestamps = false;

    protected array $guarded = [];

    protected array $casts = ['labels' => AsMap::class];
}
