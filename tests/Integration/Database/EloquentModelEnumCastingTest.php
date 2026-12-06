<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Database\Eloquent\Casts\AsEnumArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEnumCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Database\Fixtures\Enums\ArrayableStatus;
use Hypervel\Tests\Database\Fixtures\Enums\IntegerStatus;
use Hypervel\Tests\Database\Fixtures\Enums\StringStatus;
use ValueError;

use function is_string;
use function json_encode;
use function sprintf;
use function str_replace;
use function var_export;

class EloquentModelEnumCastingTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('enum_casts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('string_status')->nullable();
            $table->json('string_status_collection')->nullable();
            $table->json('string_status_array')->nullable();
            $table->integer('integer_status')->nullable();
            $table->string('integer_status_string')->nullable();
            $table->json('integer_status_collection')->nullable();
            $table->json('integer_status_array')->nullable();
            $table->string('arrayable_status')->nullable();
        });

        Schema::create('unique_enum_casts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('string_status')->unique();
        });
    }

    public function testEnumsAreCastable(): void
    {
        DB::table('enum_casts')->insert([
            'string_status' => 'pending',
            'string_status_collection' => json_encode(['pending', 'done']),
            'string_status_array' => json_encode(['pending', 'done']),
            'integer_status' => 1,
            'integer_status_string' => null,
            'integer_status_collection' => json_encode([1, 2]),
            'integer_status_array' => json_encode([1, 2]),
            'arrayable_status' => 'pending',
        ]);

        $model = EloquentModelEnumCastingTestModel::first();

        $this->assertEquals(StringStatus::Pending, $model->string_status);
        $this->assertEquals([StringStatus::Pending, StringStatus::Done], $model->string_status_collection->all());
        $this->assertEquals([StringStatus::Pending, StringStatus::Done], $model->string_status_array->toArray());
        $this->assertEquals(IntegerStatus::Pending, $model->integer_status);
        $this->assertEquals([IntegerStatus::Pending, IntegerStatus::Done], $model->integer_status_collection->all());
        $this->assertEquals([IntegerStatus::Pending, IntegerStatus::Done], $model->integer_status_array->toArray());
        $this->assertEquals(ArrayableStatus::pending, $model->arrayable_status);
    }

    public function testIntegerBackedEnumsAreCastableFromDatabaseStrings(): void
    {
        DB::table('enum_casts')->insert([
            'integer_status_string' => '1',
            'integer_status_collection' => json_encode(['1', '2']),
            'integer_status_array' => json_encode(['1', '2']),
        ]);

        $model = EloquentModelEnumCastingTestModel::first();

        $this->assertSame(IntegerStatus::Pending, $model->integer_status_string);
        $this->assertSame(
            [IntegerStatus::Pending, IntegerStatus::Done],
            $model->integer_status_collection->all(),
        );
        $this->assertSame(
            [IntegerStatus::Pending, IntegerStatus::Done],
            $model->integer_status_array->toArray(),
        );
    }

    public function testEnumsReturnNullWhenNull(): void
    {
        DB::table('enum_casts')->insert([
            'string_status' => null,
            'string_status_collection' => null,
            'string_status_array' => null,
            'integer_status' => null,
            'integer_status_collection' => null,
            'integer_status_array' => null,
            'arrayable_status' => null,
        ]);

        $model = EloquentModelEnumCastingTestModel::first();

        $this->assertEquals(null, $model->string_status);
        $this->assertEquals(null, $model->string_status_collection);
        $this->assertEquals(null, $model->string_status_array);
        $this->assertEquals(null, $model->integer_status);
        $this->assertEquals(null, $model->integer_status_collection);
        $this->assertEquals(null, $model->integer_status_array);
        $this->assertEquals(null, $model->arrayable_status);
    }

    public function testEnumsAreCastableToArray(): void
    {
        $model = new EloquentModelEnumCastingTestModel([
            'string_status' => StringStatus::Pending,
            'string_status_collection' => [StringStatus::Pending, StringStatus::Done],
            'string_status_array' => [StringStatus::Pending, StringStatus::Done],
            'integer_status' => IntegerStatus::Pending,
            'integer_status_collection' => [IntegerStatus::Pending, IntegerStatus::Done],
            'integer_status_array' => [IntegerStatus::Pending, IntegerStatus::Done],
            'arrayable_status' => ArrayableStatus::pending,
        ]);

        $this->assertEquals([
            'string_status' => 'pending',
            'string_status_collection' => ['pending', 'done'],
            'string_status_array' => ['pending', 'done'],
            'integer_status' => 1,
            'integer_status_collection' => [1, 2],
            'integer_status_array' => [1, 2],
            'arrayable_status' => [
                'name' => 'pending',
                'value' => 'pending',
                'description' => 'pending status description',
            ],
        ], $model->toArray());
    }

    public function testEnumsAreCastableToArrayWhenNull(): void
    {
        $model = new EloquentModelEnumCastingTestModel([
            'string_status' => null,
            'string_status_collection' => null,
            'string_status_array' => null,
            'integer_status' => null,
            'integer_status_collection' => null,
            'integer_status_array' => null,
            'arrayable_status' => null,
        ]);

        $this->assertEquals([
            'string_status' => null,
            'string_status_collection' => null,
            'string_status_array' => null,
            'integer_status' => null,
            'integer_status_collection' => null,
            'integer_status_array' => null,
            'arrayable_status' => null,
        ], $model->toArray());
    }

    public function testEnumsAreConvertedOnSave(): void
    {
        $model = new EloquentModelEnumCastingTestModel([
            'string_status' => StringStatus::Pending,
            'string_status_collection' => [StringStatus::Pending, StringStatus::Done],
            'string_status_array' => [StringStatus::Pending, StringStatus::Done],
            'integer_status' => IntegerStatus::Pending,
            'integer_status_collection' => [IntegerStatus::Pending, IntegerStatus::Done],
            'integer_status_array' => [IntegerStatus::Pending, IntegerStatus::Done],
            'arrayable_status' => ArrayableStatus::pending,
        ]);

        $model->save();

        $this->assertEquals([
            'id' => $model->id,
            'string_status' => 'pending',
            'string_status_collection' => json_encode(['pending', 'done']),
            'string_status_array' => json_encode(['pending', 'done']),
            'integer_status' => 1,
            'integer_status_string' => null,
            'integer_status_collection' => json_encode([1, 2]),
            'integer_status_array' => json_encode([1, 2]),
            'arrayable_status' => 'pending',
        ], collect(DB::table('enum_casts')->where('id', $model->id)->first())->map(function ($value) {
            return is_string($value) ? str_replace(', ', ',', $value) : $value;
        })->all());
    }

    public function testEnumsAreNotConvertedOnSaveWhenAlreadyCorrect(): void
    {
        $model = new EloquentModelEnumCastingTestModel([
            'string_status' => 'pending',
            'string_status_collection' => ['pending', 'done'],
            'string_status_array' => ['pending', 'done'],
            'integer_status' => 1,
            'integer_status_collection' => [1, 2],
            'integer_status_array' => [1, 2],
            'arrayable_status' => 'pending',
        ]);

        $model->save();

        $this->assertEquals([
            'id' => $model->id,
            'string_status' => 'pending',
            'string_status_collection' => json_encode(['pending', 'done']),
            'string_status_array' => json_encode(['pending', 'done']),
            'integer_status' => 1,
            'integer_status_string' => null,
            'integer_status_collection' => json_encode([1, 2]),
            'integer_status_array' => json_encode([1, 2]),
            'arrayable_status' => 'pending',
        ], collect(DB::table('enum_casts')->where('id', $model->id)->first())->map(function ($value) {
            return is_string($value) ? str_replace(', ', ',', $value) : $value;
        })->all());
    }

    public function testEnumsAcceptNullOnSave(): void
    {
        $model = new EloquentModelEnumCastingTestModel([
            'string_status' => null,
            'string_status_collection' => null,
            'string_status_array' => null,
            'integer_status' => null,
            'integer_status_string' => null,
            'integer_status_collection' => null,
            'integer_status_array' => null,
            'arrayable_status' => null,
        ]);

        $model->save();

        $this->assertEquals((object) [
            'id' => $model->id,
            'string_status' => null,
            'string_status_collection' => null,
            'string_status_array' => null,
            'integer_status' => null,
            'integer_status_string' => null,
            'integer_status_collection' => null,
            'integer_status_array' => null,
            'arrayable_status' => null,
        ], DB::table('enum_casts')->where('id', $model->id)->first());
    }

    public function testEnumsAcceptBackedValueOnSave(): void
    {
        $model = new EloquentModelEnumCastingTestModel([
            'string_status' => 'pending',
            'integer_status' => 1,
            'arrayable_status' => 'pending',
        ]);

        $model->save();

        $model = EloquentModelEnumCastingTestModel::first();

        $this->assertEquals(StringStatus::Pending, $model->string_status);
        $this->assertEquals(IntegerStatus::Pending, $model->integer_status);
        $this->assertEquals(ArrayableStatus::pending, $model->arrayable_status);
    }

    public function testFirstOrNew(): void
    {
        DB::table('enum_casts')->insert([
            'string_status' => 'pending',
            'integer_status' => 1,
            'arrayable_status' => 'pending',
        ]);

        $model = EloquentModelEnumCastingTestModel::firstOrNew([
            'string_status' => StringStatus::Pending,
        ]);

        $model2 = EloquentModelEnumCastingTestModel::firstOrNew([
            'string_status' => StringStatus::Done,
        ]);

        $this->assertTrue($model->exists);
        $this->assertFalse($model2->exists);

        $model2->save();

        $this->assertEquals(StringStatus::Done, $model2->string_status);
    }

    public function testFirstOrCreate(): void
    {
        DB::table('enum_casts')->insert([
            'string_status' => 'pending',
            'integer_status' => 1,
        ]);

        $model = EloquentModelEnumCastingTestModel::firstOrCreate([
            'string_status' => StringStatus::Pending,
        ]);

        $model2 = EloquentModelEnumCastingTestModel::firstOrCreate([
            'string_status' => StringStatus::Done,
        ]);

        $this->assertEquals(StringStatus::Pending, $model->string_status);
        $this->assertEquals(StringStatus::Done, $model2->string_status);
    }

    public function testAttributeCastToAnEnumCanNotBeSetToAnotherEnum(): void
    {
        $model = new EloquentModelEnumCastingTestModel;

        $this->expectException(ValueError::class);
        $this->expectExceptionMessageIs(
            sprintf('Value [%s] is not of the expected enum type [%s].', var_export(ArrayableStatus::pending, true), StringStatus::class)
        );

        $model->string_status = ArrayableStatus::pending;
    }

    public function testAttributeCastToAnEnumCanNotBeSetToAValueNotDefinedOnTheEnum(): void
    {
        $model = new EloquentModelEnumCastingTestModel;

        $this->expectException(ValueError::class);
        $this->expectExceptionMessageIs(
            sprintf('"unexpected_value" is not a valid backing value for enum %s', StringStatus::class)
        );

        $model->string_status = 'unexpected_value';
    }

    public function testAnAttributeWithoutACastCanBeSetToAnEnum(): void
    {
        $model = new EloquentModelEnumCastingTestModel;

        $model->non_enum_status = StringStatus::Pending;

        $this->assertEquals(StringStatus::Pending, $model->non_enum_status);
    }

    public function testCreateOrFirst(): void
    {
        $model1 = EloquentModelEnumCastingUniqueTestModel::createOrFirst([
            'string_status' => StringStatus::Pending,
        ]);

        $model2 = EloquentModelEnumCastingUniqueTestModel::createOrFirst([
            'string_status' => StringStatus::Pending,
        ]);

        $model3 = EloquentModelEnumCastingUniqueTestModel::createOrFirst([
            'string_status' => StringStatus::Done,
        ]);

        $this->assertEquals(StringStatus::Pending, $model1->string_status);
        $this->assertEquals(StringStatus::Pending, $model2->string_status);
        $this->assertTrue($model1->is($model2));
        $this->assertEquals(StringStatus::Done, $model3->string_status);
    }
}

class EloquentModelEnumCastingTestModel extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    protected ?string $table = 'enum_casts';

    public array $casts = [
        'string_status' => StringStatus::class,
        'string_status_collection' => AsEnumCollection::class . ':' . StringStatus::class,
        'string_status_array' => AsEnumArrayObject::class . ':' . StringStatus::class,
        'integer_status' => IntegerStatus::class,
        'integer_status_string' => IntegerStatus::class,
        'integer_status_collection' => AsEnumCollection::class . ':' . IntegerStatus::class,
        'integer_status_array' => AsEnumArrayObject::class . ':' . IntegerStatus::class,
        'arrayable_status' => ArrayableStatus::class,
    ];
}

class EloquentModelEnumCastingUniqueTestModel extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    protected ?string $table = 'unique_enum_casts';

    public array $casts = [
        'string_status' => StringStatus::class,
    ];
}
