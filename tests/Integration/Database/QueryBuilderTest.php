<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Pagination\LengthAwarePaginator;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\QueryException;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testing\Assert as PHPUnit;
use PDO;
use PDOException;
use RuntimeException;

use function array_filter;
use function array_first;
use function array_keys;
use function array_values;
use function json_encode;
use function str_contains;
use function substr;

class QueryBuilderTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title');
            $table->text('content');
            $table->timestamp('created_at');
        });

        DB::table('posts')->insert([
            ['title' => 'Foo Post', 'content' => 'Lorem Ipsum.', 'created_at' => new CarbonImmutable('2017-11-12 13:14:15')],
            ['title' => 'Bar Post', 'content' => 'Lorem Ipsum.', 'created_at' => new CarbonImmutable('2018-01-02 03:04:05')],
        ]);
    }

    public function testFloatDefaultsAndArithmeticPreservePrecision(): void
    {
        Schema::create('precise_balances', function (Blueprint $table): void {
            $table->id();
            $table->double('balance')->default(1.234567890123456);
        });
        $identifier = DB::table('precise_balances')->insertGetId([]);
        $account = DB::table('precise_balances')->where('id', $identifier);

        $this->assertSame(1.000000000000001, (float) $account->value(new Expression(1.000000000000001)));
        $this->assertSame(1.234567890123456, (float) $account->value('balance'));

        $account->update(['balance' => 0]);
        $account->increment('balance', 1.234567890123456);
        $this->assertSame(1.234567890123456, (float) $account->value('balance'));

        $account->decrement('balance', 1.234567890123456);
        $this->assertSame(0.0, (float) $account->value('balance'));
    }

    public function testJsonBooleanMembershipPreservesTypesAndNullSemantics(): void
    {
        Schema::create('json_membership', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->jsonb('payload')->nullable();
        });

        $rows = [];

        foreach ([true, false, 1, 0, 'true', 'false', '1', '0', 'x', null, ['other' => 1], [true]] as $index => $value) {
            $rows[] = ['id' => $index + 1, 'payload' => json_encode(['flag' => $value], JSON_THROW_ON_ERROR)];
        }

        $rows[] = ['id' => 13, 'payload' => '{}'];
        $rows[] = ['id' => 14, 'payload' => null];
        DB::table('json_membership')->insert($rows);

        $query = DB::table('json_membership')->orderBy('id');

        $this->assertSame($this->driver === 'sqlite' ? [1, 3] : [1], (clone $query)->whereIn('payload->flag', [true])->pluck('id')->all());
        $this->assertSame($this->driver === 'sqlite' ? [2, 4] : [2], (clone $query)->whereIn('payload->flag', [false])->pluck('id')->all());
        $this->assertSame($this->driver === 'sqlite' ? [1, 3, 9] : [1, 9], (clone $query)->whereIn('payload->flag', [true, 'x'])->pluck('id')->all());

        $this->assertSame(
            $this->driver === 'sqlite' ? [2, 4, 5, 6, 7, 8, 9, 11, 12] : [2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
            (clone $query)->whereNotIn('payload->flag', [true])->pluck('id')->all(),
        );

        // Ordinary IN retains each driver's scalar extraction behavior for JSON null, objects and arrays.
        $this->assertSame(
            match ($this->driver) {
                'sqlite' => [2, 4, 5, 6, 7, 8, 11, 12],
                'mariadb', 'pgsql' => [2, 3, 4, 5, 6, 7, 8, 11, 12],
                default => [2, 3, 4, 5, 6, 7, 8, 10, 11, 12],
            },
            (clone $query)->whereNotIn('payload->flag', [true, 'x'])->pluck('id')->all(),
        );
    }

    public function testIncrement(): void
    {
        Schema::create('accounting', function (Blueprint $table) {
            $table->increments('id');
            $table->float('wallet_1');
            $table->float('wallet_2');
            $table->integer('user_id');
            $table->string('name');
        });

        DB::table('accounting')->insert([
            [
                'wallet_1' => 100,
                'wallet_2' => 200,
                'user_id' => 1,
                'name' => 'Taylor',
            ],
            [
                'wallet_1' => 15,
                'wallet_2' => 300,
                'user_id' => 2,
                'name' => 'Otwell',
            ],
        ]);
        $connection = DB::table('accounting')->getConnection();
        $connection->enableQueryLog();

        DB::table('accounting')->where('user_id', 2)->incrementEach([
            'wallet_1' => 10,
            'wallet_2' => -20,
        ], ['name' => 'foo']);

        $queryLogs = $connection->getQueryLog();
        $this->assertCount(1, $queryLogs);

        $rows = DB::table('accounting')->get();

        $this->assertCount(2, $rows);
        // other rows are not affected.
        $this->assertEquals([
            'id' => 1,
            'wallet_1' => 100,
            'wallet_2' => 200,
            'user_id' => 1,
            'name' => 'Taylor',
        ], (array) $rows[0]);

        $this->assertEquals([
            'id' => 2,
            'wallet_1' => 15 + 10,
            'wallet_2' => 300 - 20,
            'user_id' => 2,
            'name' => 'foo',
        ], (array) $rows[1]);

        // without the second argument.
        $affectedRowsCount = DB::table('accounting')->where('user_id', 2)->incrementEach([
            'wallet_1' => 20,
            'wallet_2' => 20,
        ]);

        $this->assertEquals(1, $affectedRowsCount);

        $rows = DB::table('accounting')->get();

        $this->assertEquals([
            'id' => 2,
            'wallet_1' => 15 + (10 + 20),
            'wallet_2' => 300 + (-20 + 20),
            'user_id' => 2,
            'name' => 'foo',
        ], (array) $rows[1]);

        // Test Can affect multiple rows at once.
        $affectedRowsCount = DB::table('accounting')->incrementEach([
            'wallet_1' => 31.5,
            'wallet_2' => '-32.5',
        ]);

        $this->assertEquals(2, $affectedRowsCount);

        $rows = DB::table('accounting')->get();
        $this->assertEquals([
            'id' => 1,
            'wallet_1' => 100 + 31.5,
            'wallet_2' => 200 - 32.5,
            'user_id' => 1,
            'name' => 'Taylor',
        ], (array) $rows[0]);

        $this->assertEquals([
            'id' => 2,
            'wallet_1' => 15 + (10 + 20 + 31.5),
            'wallet_2' => 300 + (-20 + 20 - 32.5),
            'user_id' => 2,
            'name' => 'foo',
        ], (array) $rows[1]);

        // In case of a conflict, the second argument wins and sets a fixed value:
        $affectedRowsCount = DB::table('accounting')->incrementEach([
            'wallet_1' => 3000,
        ], ['wallet_1' => 1.5]);

        $this->assertEquals(2, $affectedRowsCount);

        $rows = DB::table('accounting')->get();

        $this->assertSame(1.5, (float) $rows[0]->wallet_1);
        $this->assertSame(1.5, (float) $rows[1]->wallet_1);

        // Decrement accepts integer, float, and numeric-string amounts.
        $affectedRowsCount = DB::table('accounting')->decrementEach([
            'wallet_1' => 1,
            'wallet_2' => 0.5,
            'user_id' => '1',
        ]);

        $this->assertEquals(2, $affectedRowsCount);

        $rows = DB::table('accounting')->get();

        $this->assertEquals([
            'id' => 1,
            'wallet_1' => 0.5,
            'wallet_2' => 167,
            'user_id' => 0,
            'name' => 'Taylor',
        ], (array) $rows[0]);

        $this->assertEquals([
            'id' => 2,
            'wallet_1' => 0.5,
            'wallet_2' => 267,
            'user_id' => 1,
            'name' => 'foo',
        ], (array) $rows[1]);

        Schema::drop('accounting');
    }

    public function testSole(): void
    {
        $expected = ['id' => '1', 'title' => 'Foo Post'];

        $this->assertEquals($expected, (array) DB::table('posts')->where('title', 'Foo Post')->select('id', 'title')->sole());
    }

    public function testSoleWithParameters(): void
    {
        $expected = ['id' => '1'];

        $this->assertEquals($expected, (array) DB::table('posts')->where('title', 'Foo Post')->sole('id'));
        $this->assertEquals($expected, (array) DB::table('posts')->where('title', 'Foo Post')->sole(['id']));

        $expected = ['id' => '1', 'title' => 'Foo Post'];
        $this->assertEquals($expected, (array) DB::table('posts')->where('title', 'Foo Post')->sole(['id', 'title']));
    }

    public function testSoleFailsForMultipleRecords(): void
    {
        DB::table('posts')->insert([
            ['title' => 'Foo Post', 'content' => 'Lorem Ipsum.', 'created_at' => new CarbonImmutable('2017-11-12 13:14:15')],
        ]);

        $this->expectExceptionObject(new MultipleRecordsFoundException(2));

        DB::table('posts')->where('title', 'Foo Post')->sole();
    }

    public function testSoleFailsIfNoRecords(): void
    {
        $this->expectException(RecordsNotFoundException::class);

        DB::table('posts')->where('title', 'Baz Post')->sole();
    }

    public function testSelect(): void
    {
        $expected = ['id' => '1', 'title' => 'Foo Post'];

        $this->assertEquals($expected, (array) DB::table('posts')->select('id', 'title')->first());
        $this->assertEquals($expected, (array) DB::table('posts')->select(['id', 'title'])->first());

        $this->assertCount(4, (array) DB::table('posts')->select()->first());
    }

    public function testSelectReplacesExistingSelects(): void
    {
        $this->assertEquals(
            ['id' => '1', 'title' => 'Foo Post'],
            (array) DB::table('posts')->select('content')->select(['id', 'title'])->first()
        );
    }

    public function testSelectWithSubQuery(): void
    {
        $this->assertEquals(
            ['id' => '1', 'title' => 'Foo Post', 'foo' => 'Lorem Ipsum.'],
            (array) DB::table('posts')->select(['id', 'title', 'foo' => function ($query) {
                $query->select('content');
            }])->first()
        );
    }

    public function testAddSelect(): void
    {
        $expected = ['id' => '1', 'title' => 'Foo Post', 'content' => 'Lorem Ipsum.'];

        $this->assertEquals($expected, (array) DB::table('posts')->select('id')->addSelect('title', 'content')->first());
        $this->assertEquals($expected, (array) DB::table('posts')->select('id')->addSelect(['title', 'content'])->first());
        $this->assertEquals($expected, (array) DB::table('posts')->addSelect(['id', 'title', 'content'])->first());

        $this->assertCount(4, (array) DB::table('posts')->addSelect([])->first());
        $this->assertEquals(['id' => '1'], (array) DB::table('posts')->select('id')->addSelect([])->first());
    }

    public function testAddSelectWithSubQuery(): void
    {
        $this->assertEquals(
            ['id' => '1', 'title' => 'Foo Post', 'foo' => 'Lorem Ipsum.'],
            (array) DB::table('posts')->addSelect(['id', 'title', 'foo' => function ($query) {
                $query->select('content');
            }])->first()
        );
    }

    public function testFromWithAlias(): void
    {
        $this->assertCount(2, DB::table('posts', 'alias')->select('alias.*')->get());
    }

    #[DefineEnvironment('definePrefixedEnvironment')]
    public function testDeleteByIdWithTableAlias(): void
    {
        $this->assertSame(1, DB::table('posts', 'target')->delete(1));
        $this->assertSame(['Bar Post'], DB::table('posts')->pluck('title')->all());
    }

    #[DefineEnvironment('definePrefixedEnvironment')]
    public function testAliasedSourcesPreserveTheirColumnsWhenAddingSelections(): void
    {
        $expected = DB::table('posts')->orderBy('id')->get()->all();

        foreach ([DB::table('posts', 'source'), DB::table('posts AS source'), DB::table('posts', '0')] as $query) {
            $rows = $query->addSelect(['bonus' => DB::query()->selectRaw('42')])->orderBy('id')->get();

            $this->assertCount(2, $rows);
            foreach ($rows as $index => $row) {
                $this->assertEquals([...((array) $expected[$index]), 'bonus' => 42], (array) $row);
            }
        }

        $query = DB::query()->fromSub(DB::table('posts')->select('id')->where('id', '>', 0), 'source');

        $this->assertEquals([
            (object) ['id' => 1, 'bonus' => 42],
            (object) ['id' => 2, 'bonus' => 42],
        ], (clone $query)->addSelect(['bonus' => DB::query()->selectRaw('42')])->orderBy('id')->get()->all());

        $this->assertEquals([
            (object) ['id' => 1, 'bonus' => 7],
            (object) ['id' => 2, 'bonus' => 7],
        ], $query->addSelect(['bonus' => DB::query()->selectRaw('?', [7])])->orderBy('id')->get()->all());
    }

    #[DefineEnvironment('definePrefixedEnvironment')]
    public function testGroupedSubqueryPaginationPreservesItsSourceAndBindings(): void
    {
        $query = DB::query()
            ->fromSub(DB::table('posts')->select('id')->where('id', '>', 0), 'source')
            ->join('posts as joined', 'joined.id', '=', 'source.id')
            ->groupBy('source.id');

        $this->assertSame(2, $query->getCountForPagination());
        $this->assertNull($query->columns);
        $this->assertSame([0], $query->getBindings());
    }

    public function testFromWithSubQuery(): void
    {
        $this->assertSame(
            'Fake Post',
            DB::table(function ($query) {
                $query->selectRaw("'Fake Post' as title");
            }, 'posts')->first()->title
        );

        $this->assertSame(
            'Fake Post',
            DB::table(function ($query) {
                $query->selectRaw("'Fake Post' as title");
            })->first()->title
        );
    }

    public function testWhereValueSubQuery(): void
    {
        $subQuery = function ($query) {
            $query->selectRaw("'Sub query value'");
        };

        $this->assertTrue(DB::table('posts')->where($subQuery, 'Sub query value')->exists());
        $this->assertFalse(DB::table('posts')->where($subQuery, 'Does not match')->exists());
        $this->assertTrue(DB::table('posts')->where($subQuery, '!=', 'Does not match')->exists());
    }

    public function testWhereValueSubQueryBuilder(): void
    {
        $subQuery = DB::table('posts')->selectRaw("'Sub query value'")->limit(1);

        $this->assertTrue(DB::table('posts')->where($subQuery, 'Sub query value')->exists());
        $this->assertFalse(DB::table('posts')->where($subQuery, 'Does not match')->exists());
        $this->assertTrue(DB::table('posts')->where($subQuery, '!=', 'Does not match')->exists());

        $this->assertTrue(DB::table('posts')->where(DB::raw('\'Sub query value\''), $subQuery)->exists());
        $this->assertFalse(DB::table('posts')->where(DB::raw('\'Does not match\''), $subQuery)->exists());
        $this->assertTrue(DB::table('posts')->where(DB::raw('\'Does not match\''), '!=', $subQuery)->exists());
    }

    public function testWhereNot(): void
    {
        $results = DB::table('posts')->whereNot(function ($query) {
            $query->where('title', 'Foo Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Bar Post', $results[0]->title);
    }

    public function testWhereNotInputStringParameter(): void
    {
        $results = DB::table('posts')->whereNot('title', 'Foo Post')->get();

        $this->assertCount(1, $results);
        $this->assertSame('Bar Post', $results[0]->title);

        DB::table('posts')->insert([
            ['title' => 'Baz Post', 'content' => 'Lorem Ipsum.', 'created_at' => new CarbonImmutable('2017-11-12 13:14:15')],
        ]);

        $results = DB::table('posts')->whereNot('title', 'Foo Post')->whereNot('title', 'Bar Post')->get();
        $this->assertSame('Baz Post', $results[0]->title);
    }

    public function testOrWhereNot(): void
    {
        $results = DB::table('posts')->where('id', 1)->orWhereNot(function ($query) {
            $query->where('title', 'Foo Post');
        })->get();

        $this->assertCount(2, $results);
    }

    public function testWhereDate(): void
    {
        $this->assertSame(1, DB::table('posts')->whereDate('created_at', '2018-01-02')->count());
        $this->assertSame(1, DB::table('posts')->whereDate('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    public function testWhereDateWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->whereDate('created_at', '? OR 1=1', '2018-01-02');

        PHPUnit::assertArraySubset([
            [
                'column' => 'created_at',
                'type' => 'Date',
                'operator' => '=',
                'value' => '? OR 1=1',
                'boolean' => 'and',
            ],
        ], $sql->wheres);

        // Unlike Laravel, the query is compared instead of run: MySQL 8.0.16+ rejects the
        // malformed date once emulated prepares inline it, where native prepares match no rows.
        $this->assertSame(DB::table('posts')->whereDate('created_at', '=', '? OR 1=1')->toSql(), $sql->toSql());
        $this->assertSame(['? OR 1=1'], $sql->getBindings());
    }

    public function testOrWhereDate(): void
    {
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereDate('created_at', '2018-01-02')->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereDate('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    public function testOrWhereDateWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->where('id', 1)->orWhereDate('created_at', '? OR 1=1', '2018-01-02');

        PHPUnit::assertArraySubset([
            [
                'column' => 'id',
                'type' => 'Basic',
                'value' => 1,
                'boolean' => 'and',
            ],
            [
                'column' => 'created_at',
                'type' => 'Date',
                'operator' => '=',
                'value' => '? OR 1=1',
                'boolean' => 'or',
            ],
        ], $sql->wheres);

        $this->assertSame(DB::table('posts')->where('id', 1)->orWhereDate('created_at', '=', '? OR 1=1')->toSql(), $sql->toSql());
        $this->assertSame([1, '? OR 1=1'], $sql->getBindings());
    }

    public function testWhereDay(): void
    {
        $this->assertSame(1, DB::table('posts')->whereDay('created_at', '02')->count());
        $this->assertSame(1, DB::table('posts')->whereDay('created_at', 2)->count());
        $this->assertSame(1, DB::table('posts')->whereDay('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    public function testWhereDayWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->whereDay('created_at', '? OR 1=1', '02');

        PHPUnit::assertArraySubset([
            [
                'column' => 'created_at',
                'type' => 'Day',
                'value' => '00',
                'boolean' => 'and',
            ],
        ], $sql->wheres);

        $this->assertSame(0, $sql->count());
    }

    public function testOrWhereDay(): void
    {
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereDay('created_at', '02')->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereDay('created_at', 2)->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereDay('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    public function testOrWhereDayWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->where('id', 1)->orWhereDay('created_at', '? OR 1=1', '02');

        PHPUnit::assertArraySubset([
            [
                'column' => 'id',
                'type' => 'Basic',
                'value' => 1,
                'boolean' => 'and',
            ],
            [
                'column' => 'created_at',
                'type' => 'Day',
                'value' => '00',
                'boolean' => 'or',
            ],
        ], $sql->wheres);

        $this->assertSame(1, $sql->count());
    }

    public function testWhereMonth(): void
    {
        $this->assertSame(1, DB::table('posts')->whereMonth('created_at', '01')->count());
        $this->assertSame(1, DB::table('posts')->whereMonth('created_at', 1)->count());
        $this->assertSame(1, DB::table('posts')->whereMonth('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    public function testWhereMonthWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->whereMonth('created_at', '? OR 1=1', '01');

        PHPUnit::assertArraySubset([
            [
                'column' => 'created_at',
                'type' => 'Month',
                'value' => '00',
                'boolean' => 'and',
            ],
        ], $sql->wheres);

        $this->assertSame(0, $sql->count());
    }

    public function testOrWhereMonth(): void
    {
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereMonth('created_at', '01')->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereMonth('created_at', 1)->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereMonth('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    public function testOrWhereMonthWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->where('id', 1)->orWhereMonth('created_at', '? OR 1=1', '01');

        PHPUnit::assertArraySubset([
            [
                'column' => 'id',
                'type' => 'Basic',
                'value' => 1,
                'boolean' => 'and',
            ],
            [
                'column' => 'created_at',
                'type' => 'Month',
                'value' => '00',
                'boolean' => 'or',
            ],
        ], $sql->wheres);

        $this->assertSame(1, $sql->count());
    }

    public function testWhereYear(): void
    {
        $this->assertSame(1, DB::table('posts')->whereYear('created_at', '2018')->count());
        $this->assertSame(1, DB::table('posts')->whereYear('created_at', 2018)->count());
        $this->assertSame(1, DB::table('posts')->whereYear('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    #[DefineEnvironment('defineEnvironmentWouldThrowsPDOException')]
    public function testWhereYearWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->whereYear('created_at', '? OR 1=1', '2018');

        PHPUnit::assertArraySubset([
            [
                'column' => 'created_at',
                'type' => 'Year',
                'value' => '? OR 1=1',
                'boolean' => 'and',
            ],
        ], $sql->wheres);

        $this->assertSame(0, $sql->count());
    }

    public function testOrWhereYear(): void
    {
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereYear('created_at', '2018')->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereYear('created_at', 2018)->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereYear('created_at', new CarbonImmutable('2018-01-02'))->count());
    }

    #[DefineEnvironment('defineEnvironmentWouldThrowsPDOException')]
    public function testOrWhereYearWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->where('id', 1)->orWhereYear('created_at', '? OR 1=1', '2018');

        PHPUnit::assertArraySubset([
            [
                'column' => 'id',
                'type' => 'Basic',
                'value' => 1,
                'boolean' => 'and',
            ],
            [
                'column' => 'created_at',
                'type' => 'Year',
                'value' => '? OR 1=1',
                'boolean' => 'or',
            ],
        ], $sql->wheres);

        $this->assertSame(1, $sql->count());
    }

    public function testWhereTime(): void
    {
        $this->assertSame(1, DB::table('posts')->whereTime('created_at', '03:04:05')->count());
        $this->assertSame(1, DB::table('posts')->whereTime('created_at', new CarbonImmutable('2018-01-02 03:04:05'))->count());
    }

    #[DefineEnvironment('defineEnvironmentWouldThrowsPDOException')]
    public function testWhereTimeWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->whereTime('created_at', '? OR 1=1', '03:04:05');

        PHPUnit::assertArraySubset([
            [
                'column' => 'created_at',
                'type' => 'Time',
                'value' => '? OR 1=1',
                'boolean' => 'and',
            ],
        ], $sql->wheres);

        $this->assertSame(0, $sql->count());
    }

    public function testOrWhereTime(): void
    {
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereTime('created_at', '03:04:05')->count());
        $this->assertSame(2, DB::table('posts')->where('id', 1)->orWhereTime('created_at', new CarbonImmutable('2018-01-02 03:04:05'))->count());
    }

    #[DefineEnvironment('defineEnvironmentWouldThrowsPDOException')]
    public function testOrWhereTimeWithInvalidOperator(): void
    {
        $sql = DB::table('posts')->where('id', 1)->orWhereTime('created_at', '? OR 1=1', '03:04:05');

        PHPUnit::assertArraySubset([
            [
                'column' => 'id',
                'type' => 'Basic',
                'value' => 1,
                'boolean' => 'and',
            ],
            [
                'column' => 'created_at',
                'type' => 'Time',
                'value' => '? OR 1=1',
                'boolean' => 'or',
            ],
        ], $sql->wheres);

        $this->assertSame(1, $sql->count());
    }

    public function testWhereNested(): void
    {
        $results = DB::table('posts')->where('content', 'Lorem Ipsum.')->whereNested(function ($query) {
            $query->where('title', 'Foo Post')
                ->orWhere('title', 'Bar Post');
        })->count();
        $this->assertSame(2, $results);
    }

    public function testPaginateWithSpecificColumns(): void
    {
        $result = DB::table('posts')->paginate(5, ['title', 'content']);

        $this->assertInstanceOf(LengthAwarePaginator::class, $result);
        $this->assertEquals($result->items(), [
            (object) ['title' => 'Foo Post', 'content' => 'Lorem Ipsum.'],
            (object) ['title' => 'Bar Post', 'content' => 'Lorem Ipsum.'],
        ]);
    }

    public function testGetCountForPaginationWithGroupedUnionAndLimit(): void
    {
        $query = DB::table('posts')->select('title')->groupBy('title')
            ->unionAll(DB::table('posts')->select('title')->where('title', 'Foo Post'))
            ->limit(1);

        $this->assertSame(3, $query->getCountForPagination());
    }

    public function testChunkMap(): void
    {
        DB::enableQueryLog();

        $results = DB::table('posts')->orderBy('id')->chunkMap(function ($post) {
            return $post->title;
        }, 1);

        $this->assertCount(2, $results);
        $this->assertSame('Foo Post', $results[0]);
        $this->assertSame('Bar Post', $results[1]);
        $this->assertCount(3, DB::getQueryLog());
    }

    public function testScalarExpressionsUseTheReturnedFieldName(): void
    {
        foreach ([new Expression(0), new Expression(1.5), new Expression('id + 1'), new Expression('id + 1 as total')] as $expression) {
            $query = DB::table('posts')->where('id', 1);
            $expected = array_first((array) (clone $query)->first([$expression]));

            $this->assertSame($expected, (clone $query)->value($expression));
            $this->assertSame($expected, (clone $query)->soleValue($expression));
            $this->assertSame([1 => $expected], (clone $query)->pluck($expression, 'id')->all());
        }
    }

    public function testPluck(): void
    {
        // Test SELECT override, since pluck will take the first column.
        $this->assertSame([
            'Foo Post',
            'Bar Post',
        ], DB::table('posts')->select(['content', 'id', 'title'])->pluck('title')->toArray());

        // Test without SELECT override.
        $this->assertSame([
            'Foo Post',
            'Bar Post',
        ], DB::table('posts')->pluck('title')->toArray());

        // Test specific key.
        $this->assertSame([
            1 => 'Foo Post',
            2 => 'Bar Post',
        ], DB::table('posts')->pluck('title', 'id')->toArray());

        $results = DB::table('posts')->pluck('title', 'created_at');

        // Test timestamps (truncates RDBMS differences).
        $this->assertSame([
            '2017-11-12 13:14:15',
            '2018-01-02 03:04:05',
        ], $results->keys()->map(fn ($v) => substr($v, 0, 19))->toArray());
        $this->assertSame([
            'Foo Post',
            'Bar Post',
        ], $results->values()->toArray());

        // Test duplicate keys (a match will override a previous match).
        $this->assertSame([
            'Lorem Ipsum.' => 'Bar Post',
        ], DB::table('posts')->pluck('title', 'content')->toArray());

        // Test custom select query before calling pluck.
        $result = DB::table('posts')
            ->selectSub(DB::table('posts')->selectRaw('COUNT(*)'), 'total_posts_count')
            ->pluck('total_posts_count')
            ->toArray();
        // Cast for database compatibility.
        $this->assertSame(2, (int) $result[0]);
        $this->assertSame(2, (int) $result[1]);
    }

    public function testFetchUsing(): void
    {
        // Fetch column as a list.
        $this->assertSame([
            'Foo Post',
            'Bar Post',
        ], DB::table('posts')->select(['title'])->fetchUsing(PDO::FETCH_COLUMN)->get()->toArray());

        // Fetch the second column as a list (zero-indexed).
        $this->assertSame([
            'Lorem Ipsum.',
            'Lorem Ipsum.',
        ], DB::table('posts')->select(['title', 'content'])->fetchUsing(PDO::FETCH_COLUMN, 1)->get()->toArray());

        // Fetch two columns as key value pairs.
        $this->assertSame([
            1 => 'Foo Post',
            2 => 'Bar Post',
        ], DB::table('posts')->select(['id', 'title'])->fetchUsing(PDO::FETCH_KEY_PAIR)->get()->toArray());

        // Fetch data as associative array with custom key.
        $result = DB::table('posts')->select(['id', 'title'])->fetchUsing(PDO::FETCH_UNIQUE)->get()->toArray();
        // Note: results are keyed by their post id here.
        $this->assertSame('Foo Post', $result[1]->title);
        $this->assertSame('Bar Post', $result[2]->title);

        // Use a cursor.
        $this->assertSame([
            'Foo Post',
            'Bar Post',
        ], DB::table('posts')->select(['title'])->fetchUsing(PDO::FETCH_COLUMN)->cursor()->collect()->toArray());

        $cursorPaginator = DB::table('posts')
            ->orderBy('id')
            ->fetchUsing(PDO::FETCH_ASSOC)
            ->cursorPaginate(1, ['id', 'title']);
        $this->assertSame([['id' => 1, 'title' => 'Foo Post']], $cursorPaginator->items());
        $this->assertSame(1, (int) $cursorPaginator->nextCursor()?->parameter('id'));

        // Test the default 'object' fetch mode.
        $result = DB::table('posts')->select(['title'])->fetchUsing(PDO::FETCH_OBJ)->get()->toArray();
        $result2 = DB::table('posts')->select(['title'])->fetchUsing()->get()->toArray();
        $this->assertSame('Foo Post', $result[0]->title);
        $this->assertSame('Bar Post', $result[1]->title);
        $this->assertSame('Foo Post', $result2[0]->title);
        $this->assertSame('Bar Post', $result2[1]->title);
    }

    public function testFetchUsingPreservesFalseyRowsAcrossGetAndCursor(): void
    {
        Schema::create('fetch_values', function (Blueprint $table) {
            $table->increments('id');
            $table->string('value')->nullable();
        });

        DB::table('fetch_values')->insert([
            ['value' => null],
            ['value' => ''],
            ['value' => '0'],
            ['value' => 'later'],
        ]);

        $query = DB::table('fetch_values')
            ->select(['id', 'value'])
            ->orderBy('id')
            ->fetchUsing(PDO::FETCH_COLUMN, 1);

        $this->assertSame([null, '', '0', 'later'], $query->get()->all());
        $this->assertSame([null, '', '0', 'later'], $query->cursor()->all());
        $this->assertSame([null, '', '0', 'later'], DB::table('fetch_values')->orderBy('id')->pluck('value')->all());
        $this->assertSame('later', DB::table('fetch_values')->select('value')->fetchUsing(PDO::FETCH_COLUMN)->find(4));

        $fallbackCalled = false;
        $nullQuery = DB::table('fetch_values')->select('value')->fetchUsing(PDO::FETCH_COLUMN);

        $this->assertNull($nullQuery->clone()->where('id', 1)->firstOrFail());
        $this->assertNull($nullQuery->clone()->findOr(1, function () use (&$fallbackCalled) {
            $fallbackCalled = true;

            return 'fallback';
        }));
        $this->assertFalse($fallbackCalled);
    }

    public function testShapeOwningTerminalsIgnoreCustomFetchModes(): void
    {
        $this->assertTrue(DB::table('posts')->fetchUsing(PDO::FETCH_COLUMN)->exists());
        $this->assertSame(2, DB::table('posts')->fetchUsing(PDO::FETCH_COLUMN)->count());
        $this->assertSame(['Foo Post', 'Bar Post'], DB::table('posts')->fetchUsing(PDO::FETCH_COLUMN)->pluck('title')->all());
        $this->assertSame('Foo Post,Bar Post', DB::table('posts')->fetchUsing(PDO::FETCH_COLUMN)->implode('title', ','));
        $this->assertSame('Foo Post', DB::table('posts')->orderBy('id')->fetchUsing(PDO::FETCH_COLUMN)->value('title'));
        $this->assertSame(2, (int) DB::table('posts')->fetchUsing(PDO::FETCH_COLUMN)->rawValue('count(*)'));
        $this->assertSame('Foo Post', DB::table('posts')->where('id', 1)->fetchUsing(PDO::FETCH_COLUMN)->soleValue('title'));

        $paginator = DB::table('posts')->orderBy('id')->fetchUsing(PDO::FETCH_COLUMN)->paginate(1, ['title']);
        $this->assertSame(2, $paginator->total());
        $this->assertSame(['Foo Post'], $paginator->items());

        $groupedPaginator = DB::table('posts')
            ->select('content')
            ->groupBy('content')
            ->orderBy('content')
            ->fetchUsing(PDO::FETCH_COLUMN)
            ->paginate(1, ['content']);
        $this->assertSame(1, $groupedPaginator->total());

        $query = DB::table('posts')->select('title')->orderBy('id')->fetchUsing(PDO::FETCH_COLUMN);
        $this->assertTrue($query->exists());
        $this->assertSame(['Foo Post', 'Bar Post'], $query->get()->all());
    }

    public function testShapeOwningTerminalPreservesBeforeQueryCallbackOwnership(): void
    {
        $callbackCalls = 0;
        $query = DB::table('posts')->orderBy('id')->beforeQuery(function ($query) use (&$callbackCalls) {
            ++$callbackCalls;
            $this->assertSame(['title'], $query->columns);
            $query->select(['id', 'title']);
            $query->fetchUsing(PDO::FETCH_COLUMN);
        });

        $this->assertSame(['Foo Post', 'Bar Post'], $query->pluck('title')->all());
        $this->assertSame(1, $callbackCalls);
        $this->assertSame(['Foo Post', 'Bar Post'], $query->select('title')->get()->all());
        $this->assertSame(1, $callbackCalls);
    }

    public function testFetchUsingSupportsGroupLimitsAndIdIteration(): void
    {
        $groupLimited = DB::table('posts')
            ->select(['id', 'title', 'content'])
            ->orderBy('id')
            ->groupLimit(1, 'content')
            ->fetchUsing(PDO::FETCH_ASSOC)
            ->first();

        $this->assertIsArray($groupLimited);
        $this->assertSame(
            [],
            array_values(array_filter(
                array_keys($groupLimited),
                fn (string $key) => str_contains($key, 'hypervel_')
            ))
        );

        $this->assertSame(
            [1, 2],
            DB::table('posts')
                ->select(['id', 'title'])
                ->fetchUsing(PDO::FETCH_ASSOC)
                ->lazyById(1)
                ->pluck('id')
                ->all()
        );

        $eachPositions = [];
        DB::table('posts')
            ->selectRaw('title as fetch_key, id, content')
            ->orderBy('id')
            ->fetchUsing(PDO::FETCH_UNIQUE)
            ->each(function (mixed $post, int $position) use (&$eachPositions): void {
                $eachPositions[] = $position;
            }, 2);
        $this->assertSame([0, 1], $eachPositions);

        $eachByIdPositions = [];
        DB::table('posts')
            ->selectRaw('title as fetch_key, id, content')
            ->fetchUsing(PDO::FETCH_UNIQUE)
            ->eachById(function (mixed $post, int $position) use (&$eachByIdPositions): void {
                $eachByIdPositions[] = $position;
            }, 1);
        $this->assertSame([0, 1], $eachByIdPositions);
    }

    public function testFailedSelectRestoresOriginalColumns(): void
    {
        $query = DB::table('posts')->beforeQuery(function (): never {
            throw new RuntimeException('Query failed.');
        });

        try {
            $query->pluck('title');
            $this->fail('Expected the query callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Query failed.', $exception->getMessage());
        }

        $this->assertNull($query->columns);

        $query = DB::table('missing_posts')->fetchUsing(PDO::FETCH_ASSOC);

        try {
            $query->pluck('title');
            $this->fail('Expected the select to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('missing_posts', $exception->getSql());
        }

        $this->assertNull($query->columns);
        $this->assertSame(
            [['title' => 'Foo Post'], ['title' => 'Bar Post']],
            $query->from('posts')->select('title')->orderBy('id')->get()->all()
        );
    }

    /**
     * Configure a table prefix before the connection and schema are created.
     */
    protected function definePrefixedEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $connection = $config->string('database.default');
        $config->set("database.connections.{$connection}.prefix", 'app_');
    }

    /**
     * Expect invalid date operators to fail on PostgreSQL.
     */
    protected function defineEnvironmentWouldThrowsPDOException(ApplicationContract $app): void
    {
        $this->afterApplicationCreated(function () {
            if ($this->driver === 'pgsql') {
                $this->expectException(PDOException::class);
            }
        });
    }
}
