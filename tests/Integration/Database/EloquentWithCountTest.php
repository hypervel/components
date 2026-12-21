<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentWithCountTest;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

class EloquentWithCountTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('one', function (Blueprint $table) {
            $table->increments('id');
        });

        Schema::create('two', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('one_id');
        });

        Schema::create('three', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('two_id');
        });

        Schema::create('four', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('one_id');
        });
    }

    public function testItBasic(): void
    {
        $one = Model1::create();
        $two = $one->twos()->Create();
        $two->threes()->Create();

        $results = Model1::withCount([
            'twos' => function ($query) {
                $query->where('id', '>=', 1);
            },
        ]);

        $this->assertEquals([
            ['id' => 1, 'twos_count' => 1],
        ], $results->get()->toArray());
    }

    public function testNumericRelationshipsAndPositionalCountConstraints(): void
    {
        Model1::resolveRelationUsing('0', static fn (Model1 $model) => $model->twos());
        Model1::resolveRelationUsing('123', static fn (Model1 $model) => $model->twos());
        Model1::create()->twos()->create();
        $exclude = static fn (Builder $query) => $query->whereKey(-1);

        $one = Model1::withCount('123', $exclude)->withExists('0')->firstOrFail();
        $this->assertSame('0', (string) $one->getAttribute('123_count'));
        $this->assertTrue($one->getAttribute('0_exists'));

        $one->loadCount('123', null);
        $this->assertSame('1', (string) $one->getAttribute('123_count'));

        $models = Model1::all()->loadCount('twos', '123');
        $this->assertSame('1', (string) $models->first()->getAttribute('123_count'));
        $models->loadCount('twos', $exclude);
        $this->assertSame('0', (string) $models->first()->getAttribute('twos_count'));
    }

    public function testWithCountPreservesASubquerySourceAndItsBindings(): void
    {
        $one = Model1::create();
        Model1::create();
        $one->twos()->create();

        $results = Model1::query()
            ->fromSub(Model1::query()->whereKey($one->id), 'one')
            ->withCount('twos')
            ->get();

        $this->assertEquals([
            ['id' => $one->id, 'twos_count' => 1],
        ], $results->toArray());
    }

    public function testGlobalScopes(): void
    {
        $one = Model1::create();
        $one->fours()->create();

        $result = Model1::withCount('fours')->first();
        $this->assertEquals(0, $result->fours_count);

        $result = Model1::withCount('allFours')->first();
        $this->assertEquals(1, $result->all_fours_count);
    }

    public function testWithExists(): void
    {
        Model1::create()->twos()->create();
        Model1::create();

        $this->assertSame([true, false], Model1::withExists('twos')->orderBy('id')->pluck('twos_exists')->all());
        $this->assertSame([true, false], Model1::orderBy('id')->get()->loadExists('twos')->pluck('twos_exists')->all());
    }

    public function testSortingScopes(): void
    {
        $one = Model1::create();
        $one->twos()->create();

        $query = Model1::withCount('twos')->getQuery();

        $this->assertNull($query->orders);
        $this->assertSame([], $query->getRawBindings()['order']);
    }
}

class Model1 extends Model
{
    public ?string $table = 'one';

    public bool $timestamps = false;

    protected array $guarded = [];

    public function twos()
    {
        return $this->hasMany(Model2::class, 'one_id');
    }

    public function fours()
    {
        return $this->hasMany(Model4::class, 'one_id');
    }

    public function allFours()
    {
        return $this->fours()->withoutGlobalScopes();
    }
}

class Model2 extends Model
{
    public ?string $table = 'two';

    public bool $timestamps = false;

    protected array $guarded = [];

    protected array $withCount = ['threes'];

    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope('app', function ($builder) {
            $builder->latest();
        });
    }

    public function threes()
    {
        return $this->hasMany(Model3::class, 'two_id');
    }
}

class Model3 extends Model
{
    public ?string $table = 'three';

    public bool $timestamps = false;

    protected array $guarded = [];

    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope('app', function ($builder) {
            $builder->where('id', '>', 0);
        });
    }
}

class Model4 extends Model
{
    public ?string $table = 'four';

    public bool $timestamps = false;

    protected array $guarded = [];

    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope('app', function ($builder) {
            $builder->where('id', '>', 1);
        });
    }
}
