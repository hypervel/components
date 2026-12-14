<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\MassPrunable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Events\ModelsPruned;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use LogicException;

use function range;

class EloquentMassPrunableTest extends DatabaseTestCase
{
    /**
     * Create the pruning tables.
     */
    protected function afterRefreshingDatabase(): void
    {
        collect([
            'mass_prunable_test_models',
            'mass_prunable_soft_delete_test_models',
            'mass_prunable_test_model_missing_prunable_methods',
        ])->each(function ($table) {
            Schema::create($table, function (Blueprint $table) {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->softDeletes();
                $table->boolean('pruned')->default(false);
                $table->timestamps();
            });
        });
    }

    public function testPrunableMethodMustBeImplemented(): void
    {
        $this->expectExceptionObject(new LogicException('Please implement'));

        MassPrunableTestModelMissingPrunableMethod::create()->pruneAll();
    }

    public function testPrunesRecords(): void
    {
        Event::fake();

        collect(range(1, 5000))->map(function ($id) {
            return ['name' => 'foo'];
        })->chunk(200)->each(function ($chunk) {
            MassPrunableTestModel::insert($chunk->all());
        });

        $count = (new MassPrunableTestModel)->pruneAll();

        $this->assertEquals(1500, $count);
        Event::assertDispatchedTimes(ModelsPruned::class, 2);
        $this->assertEquals(3500, MassPrunableTestModel::count());
    }

    public function testPassiveObserverDoesNotCausePrunedEventToDispatch(): void
    {
        MassPrunableTestModel::insert(['name' => 'foo']);
        $observedEvents = [];
        $this->app->make(Dispatcher::class)->observe(
            ModelsPruned::class,
            static function (ModelsPruned $event) use (&$observedEvents): void {
                $observedEvents[] = $event;
            }
        );

        $count = (new MassPrunableTestModel)->pruneAll();

        $this->assertSame(1, $count);
        $this->assertSame([], $observedEvents);
    }

    public function testPrunesSoftDeletedRecords(): void
    {
        Event::fake();

        collect(range(1, 5000))->map(function ($id) {
            return ['deleted_at' => now()];
        })->chunk(200)->each(function ($chunk) {
            MassPrunableSoftDeleteTestModel::insert($chunk->all());
        });

        $count = (new MassPrunableSoftDeleteTestModel)->pruneAll();

        $this->assertEquals(3000, $count);
        Event::assertDispatchedTimes(ModelsPruned::class, 3);
        $this->assertEquals(0, MassPrunableSoftDeleteTestModel::count());
        $this->assertEquals(2000, MassPrunableSoftDeleteTestModel::withTrashed()->count());
    }

    public function testJoinedForceDeletesKeepBothSidesOfAnOrWithinTheBatch(): void
    {
        $table = 'mass_prunable_soft_delete_test_models';
        if ($this->driver === 'sqlite') {
            Schema::drop($table);
            DB::statement("create table {$table} (id integer primary key, name text, deleted_at datetime) without rowid");
        }

        foreach (['old', 'old', 'stale', 'keep'] as $index => $name) {
            DB::table($table)->insert(['id' => $index + 1, 'name' => $name, 'deleted_at' => now()]);
        }
        MassPrunableTestModel::insert([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]]);

        $model = (new class extends MassPrunableSoftDeleteTestModel {
            public function prunable(): Builder
            {
                return $this->newQuery()->identifiedBy('id')
                    ->join('mass_prunable_test_models as owners', 'owners.id', '=', $this->qualifyColumn('id'))
                    ->where($this->qualifyColumn('name'), 'old')
                    ->orWhere($this->qualifyColumn('name'), 'stale')
                    ->orderByDesc($this->qualifyColumn('id'))->limit(1);
            }
        })->setTable($table);

        Event::fake([ModelsPruned::class]);
        $this->assertSame(3, $model->pruneAll());
        Event::assertDispatchedTimes(ModelsPruned::class, 3);
        $this->assertSame(['keep'], DB::table($table)->pluck('name')->all());
    }

    public function testJoinedGlobalScopeIsAppliedToEachBatch(): void
    {
        MassPrunableTestModel::insert([
            ['id' => 1, 'pruned' => true],
            ['id' => 2, 'pruned' => true],
            ['id' => 3, 'pruned' => false],
            ['id' => 4, 'pruned' => true],
        ]);
        MassPrunableSoftDeleteTestModel::insert([['id' => 1], ['id' => 2], ['id' => 3]]);

        $model = (new class extends MassPrunableTestModel {
            public function prunable(): Builder
            {
                return $this->newQuery()->where($this->qualifyColumn('pruned'), true)->limit(1)
                    ->withGlobalScope('owners', fn (Builder $query) => $query->join('mass_prunable_soft_delete_test_models as owners', 'owners.id', '=', $this->qualifyColumn('id')));
            }
        })->setTable('mass_prunable_test_models');

        Event::fake([ModelsPruned::class]);
        $this->assertSame(2, $model->pruneAll());
        Event::assertDispatchedTimes(ModelsPruned::class, 2);
        $this->assertEquals([3, 4], MassPrunableTestModel::orderBy('id')->pluck('id')->all());
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testJoinedPruningRequiresAnIdentifierForAKeylessModel(): void
    {
        $model = (new class extends MassPrunableTestModel {
            public function prunable(): Builder
            {
                return $this->newQuery()->join('mass_prunable_soft_delete_test_models as owners', 'owners.id', '=', $this->qualifyColumn('id'));
            }
        })->setTable('mass_prunable_test_models')->setKeyName(null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Call identifiedBy() in prunable()');

        $model->pruneAll();
    }

    public function testPrunesActiveAndSoftDeletedRecords(): void
    {
        Event::fake();

        MassPrunableSoftDeleteTestModel::insert([
            ['deleted_at' => null],
            ['deleted_at' => now()],
        ]);

        $count = (new MassPrunableSoftDeleteTestModel)->pruneAll();

        $this->assertEquals(2, $count);
        $this->assertEquals(0, MassPrunableSoftDeleteTestModel::withTrashed()->count());

        Event::assertDispatched(ModelsPruned::class, 1);
    }
}

class MassPrunableTestModel extends Model
{
    use MassPrunable;

    /**
     * Get the prunable model query.
     */
    public function prunable(): Builder
    {
        return $this->where('id', '<=', 1500);
    }
}

class MassPrunableSoftDeleteTestModel extends Model
{
    use MassPrunable;
    use SoftDeletes;

    /**
     * Get the prunable model query.
     */
    public function prunable(): Builder
    {
        return $this->where('id', '<=', 3000);
    }
}

class MassPrunableTestModelMissingPrunableMethod extends Model
{
    use MassPrunable;
}
