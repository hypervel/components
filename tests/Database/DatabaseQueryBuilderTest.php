<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use BadMethodCallException;
use Closure;
use DateInterval;
use DatePeriod;
use DateTime;
use ErrorException;
use Generator;
use Hypervel\Contracts\Database\Query\ConditionExpression;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Grammar as BaseGrammar;
use Hypervel\Database\MariaDbConnection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression as Raw;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\MariaDbGrammar;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\Grammars\PostgresGrammar;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Database\Query\Processors\MySqlProcessor;
use Hypervel\Database\Query\Processors\PostgresProcessor;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\RecordNotFoundException;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Pagination\AbstractPaginator as Paginator;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\InvalidCursorException;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;
use Hypervel\Tests\Database\Fixtures\Enums\Bar;
use Hypervel\Tests\Database\Fixtures\Enums\IntegerStatus;
use Hypervel\Tests\Database\Fixtures\Enums\NonBackedStatus;
use Hypervel\Tests\Database\Fixtures\Enums\StringStatus;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use SortDirection;
use stdClass;
use Stringable as BaseStringable;
use TypeError;
use UnexpectedValueException;

use function array_column;
use function count;
use function error_reporting;
use function in_array;
use function is_int;
use function json_encode;
use function restore_error_handler;
use function set_error_handler;
use function substr_count;

class DatabaseQueryBuilderTest extends TestCase
{
    use VerifiesDoubles;

    public function testBasicSelect(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users');
        $this->assertSame('select * from "users"', $builder->toSql());
    }

    public function testFlushStateClearsMacros(): void
    {
        try {
            Builder::macro('stateTest', fn () => 'state');

            $this->assertTrue(Builder::hasMacro('stateTest'));

            Builder::flushState();

            $this->assertFalse(Builder::hasMacro('stateTest'));
        } finally {
            Builder::flushState();
        }
    }

    public function testBasicSelectWithGetColumns(): void
    {
        $builder = $this->getBuilder();
        $queries = [];
        $builder->getProcessor()->expects('processSelect')->times(3);
        $builder->getConnection()->expects('select')->times(3)->resolves(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            return [];
        });

        $builder->from('users')->get();
        $this->assertNull($builder->columns);

        $builder->from('users')->get(['foo', 'bar']);
        $this->assertNull($builder->columns);

        $builder->from('users')->get('baz');
        $this->assertNull($builder->columns);

        $this->assertSame('select * from "users"', $builder->toSql());
        $this->assertNull($builder->columns);

        $this->assertSame([
            'select * from "users"',
            'select "foo", "bar" from "users"',
            'select "baz" from "users"',
        ], $queries);
    }

    public function testBasicSelectUseWritePdo(): void
    {
        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->getConnection()->expects('select')
            ->with('select * from `users`', [], false, []);
        $builder->useWritePdo()->select('*')->from('users')->get();

        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->getConnection()->expects('select')
            ->with('select * from `users`', [], true, []);
        $builder->select('*')->from('users')->get();
    }

    public function testBasicTableWrappingProtectsQuotationMarks(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('some"table');
        $this->assertSame('select * from "some""table"', $builder->toSql());
    }

    public function testAliasWrappingAsWholeConstant(): void
    {
        $builder = $this->getBuilder();
        $builder->select('x.y as foo.bar')->from('baz');
        $this->assertSame('select "x"."y" as "foo.bar" from "baz"', $builder->toSql());
    }

    public function testAliasWrappingWithSpacesInDatabaseName(): void
    {
        $builder = $this->getBuilder();
        $builder->select('w x.y.z as foo.bar')->from('baz');
        $this->assertSame('select "w x"."y"."z" as "foo.bar" from "baz"', $builder->toSql());
    }

    public function testAddingSelects(): void
    {
        $builder = $this->getBuilder();
        $builder->select('foo')->addSelect('bar')->addSelect(['baz', 'boom'])->addSelect('bar')->from('users');
        $this->assertSame('select "foo", "bar", "baz", "boom" from "users"', $builder->toSql());
    }

    public function testBasicSelectWithPrefix(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->select('*')->from('users');
        $this->assertSame('select * from "prefix_users"', $builder->toSql());
    }

    public function testDefaultSelectionUsesTheLogicalSourceAlias(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->from('users', '0')->addSelect(['bonus' => $this->getBuilder()->selectRaw('42')]);

        $this->assertSame('select "prefix_0".*, (select 42) as "bonus" from "prefix_users" as "prefix_0"', $builder->toSql());

        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->from('users AS people')->addSelect(['bonus' => $this->getBuilder()->selectRaw('42')]);

        $this->assertSame('select "prefix_people".*, (select 42) as "bonus" from "prefix_users" as "prefix_people"', $builder->toSql());
    }

    public function testReplacingTheSourceResetsItsDefaultSelectionAlias(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_')->fromSub($this->getBuilder()->selectRaw('? as id', [1]), 'old');

        $plain = (clone $builder)->from('users')->addSelect(['bonus' => $this->getBuilder()->selectRaw('42')]);
        $this->assertSame('select "prefix_users".*, (select 42) as "bonus" from "prefix_users"', $plain->toSql());
        $this->assertSame([], $plain->getBindings());

        $subquery = (clone $builder)->fromSub('select 2 as id', 'new')->addSelect(['bonus' => $this->getBuilder()->selectRaw('42')]);
        $this->assertSame('select "prefix_new".*, (select 42) as "bonus" from (select 2 as id) as "prefix_new"', $subquery->toSql());
        $this->assertSame([], $subquery->getBindings());

        $raw = $this->getBuilder()->from('users')->addBinding(2, 'from')->fromRaw('(select ? as id) as source');
        $this->assertSame([2], $raw->getBindings());

        $this->expectException(InvalidArgumentException::class);

        $builder->fromRaw('users')->addSelect(['bonus' => $this->getBuilder()->selectRaw('42')]);
    }

    public function testContractExpressionsAreAcceptedAsQuerySources(): void
    {
        $expression = new class implements ExpressionContract {
            public function getValue(BaseGrammar $grammar): string
            {
                return $grammar->wrapTable('users');
            }
        };

        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->fromRaw($expression);
        $this->assertSame('select * from "prefix_users"', $builder->toSql());
        $this->assertSame($expression, $builder->from);

        $builder->from($expression, 'people')->addSelect(['bonus' => $this->getBuilder()->selectRaw('42')]);
        $this->assertSame('select "prefix_people".*, (select 42) as "bonus" from "prefix_users" as "prefix_people"', $builder->toSql());

        $builder->from($expression);
        $this->assertSame($expression, $builder->from);
    }

    public function testNumericExpressionsRemainSqlAndColumnsAreText(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->select([new Raw(0), new Raw(1.5), 'name'])
            ->where(new Raw(1), 1)->orWhere(new Raw(1.5), 1.5);

        $this->assertSame('select 0, 1.5, "name" from "users" where 1 = ? or 1.5 = ?', $builder->toSql());
        $this->assertSame([1, 1.5], $builder->getBindings());
        $this->assertSame(['0', '1.5', 'name'], $builder->getColumns());
    }

    public function testNumericExpressionsInPredicatesAndOrdersCompileAsSql(): void
    {
        $condition = new class(1) extends Raw implements ConditionExpression {};
        $query = $this->getMySqlBuilder()->from('users')
            ->whereRaw(new Raw(1))->where($condition)
            ->whereJsonLength('roles', new Raw(2))
            ->groupBy('id')->having($condition)->orderByRaw(new Raw(1));

        $this->assertSame('select * from `users` where 1 and 1 and json_length(`roles`) = 2 group by `id` having 1 order by 1', $query->toSql());
    }

    public function testColumnAndJoinShortcutsAcceptContractExpressions(): void
    {
        $expression = new class implements ExpressionContract {
            public function getValue(BaseGrammar $grammar): string
            {
                return $grammar->wrap('users.id');
            }
        };

        $builder = $this->getBuilder()->from('users')
            ->whereColumn('id', $expression)->orWhereColumn('id', '=', $expression)
            ->leftJoin('contacts', 'contacts.user_id', $expression)
            ->rightJoin('accounts', $expression, '=', 'accounts.user_id')
            ->join('profiles', function (JoinClause $join) use ($expression): void {
                $join->on('profiles.user_id', $expression)->orOn('profiles.owner_id', $expression);
            });

        $this->assertSame(
            'select * from "users" left join "contacts" on "contacts"."user_id" = "users"."id" right join "accounts" on "users"."id" = "accounts"."user_id" inner join "profiles" on "profiles"."user_id" = "users"."id" or "profiles"."owner_id" = "users"."id" where "id" = "users"."id" or "id" = "users"."id"',
            $builder->toSql(),
        );
        $this->assertSame([], $builder->getBindings());
    }

    public function testBasicSelectDistinct(): void
    {
        $builder = $this->getBuilder();
        $builder->distinct()->select('foo', 'bar')->from('users');
        $this->assertSame('select distinct "foo", "bar" from "users"', $builder->toSql());
    }

    public function testBasicSelectDistinctOnColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->distinct('foo')->select('foo', 'bar')->from('users');
        $this->assertSame('select distinct "foo", "bar" from "users"', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->distinct('foo')->select('foo', 'bar')->from('users');
        $this->assertSame('select distinct on ("foo") "foo", "bar" from "users"', $builder->toSql());
    }

    public function testBasicAlias(): void
    {
        $builder = $this->getBuilder();
        $builder->select('foo as bar')->from('users');
        $this->assertSame('select "foo" as "bar" from "users"', $builder->toSql());
    }

    public function testAliasWithPrefix(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->select('*')->from('users as people');
        $this->assertSame('select * from "prefix_users" as "prefix_people"', $builder->toSql());
    }

    public function testJoinAliasesWithPrefix(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->select('*')->from('services')->join('translations AS t', 't.item_id', '=', 'services.id');
        $this->assertSame('select * from "prefix_services" inner join "prefix_translations" as "prefix_t" on "prefix_t"."item_id" = "prefix_services"."id"', $builder->toSql());
    }

    public function testBasicTableWrapping(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('public.users');
        $this->assertSame('select * from "public"."users"', $builder->toSql());
    }

    public function testWhenCallback(): void
    {
        $callback = function ($query, $condition) {
            $this->assertTrue($condition);

            $query->where('id', '=', 1);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->when(true, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->when(false, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
    }

    public function testWhenCallbackWithReturn(): void
    {
        $callback = function ($query, $condition) {
            $this->assertTrue($condition);

            return $query->where('id', '=', 1);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->when(true, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->when(false, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
    }

    public function testWhenCallbackWithDefault(): void
    {
        $callback = function ($query, $condition) {
            $this->assertSame('truthy', $condition);

            $query->where('id', '=', 1);
        };

        $default = function ($query, $condition) {
            $this->assertEquals(0, $condition);

            $query->where('id', '=', 2);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->when('truthy', $callback, $default)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->when(0, $callback, $default)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 'foo'], $builder->getBindings());
    }

    public function testUnlessCallback(): void
    {
        $callback = function ($query, $condition) {
            $this->assertFalse($condition);

            $query->where('id', '=', 1);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->unless(false, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->unless(true, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
    }

    public function testUnlessCallbackWithReturn(): void
    {
        $callback = function ($query, $condition) {
            $this->assertFalse($condition);

            return $query->where('id', '=', 1);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->unless(false, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->unless(true, $callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
    }

    public function testUnlessCallbackWithDefault(): void
    {
        $callback = function ($query, $condition) {
            $this->assertEquals(0, $condition);

            $query->where('id', '=', 1);
        };

        $default = function ($query, $condition) {
            $this->assertSame('truthy', $condition);

            $query->where('id', '=', 2);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->unless(0, $callback, $default)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->unless('truthy', $callback, $default)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 'foo'], $builder->getBindings());
    }

    public function testTapCallback(): void
    {
        $callback = function ($query) {
            return $query->where('id', '=', 1);
        };

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->tap($callback)->where('email', 'foo');
        $this->assertSame('select * from "users" where "id" = ? and "email" = ?', $builder->toSql());
    }

    public function testPipeCallback(): void
    {
        $query = $this->getBuilder();

        $result = $query->pipe(fn (Builder $query) => 5);
        $this->assertSame(5, $result);

        $result = $query->pipe(fn (Builder $query) => null);
        $this->assertSame($query, $result);

        $result = $query->pipe(function (Builder $query) {
        });
        $this->assertSame($query, $result);

        $this->assertCount(0, $query->wheres);
        $result = $query->pipe(fn (Builder $query) => $query->where('foo', 'bar'));
        $this->assertSame($query, $result);
        $this->assertCount(1, $query->wheres);
    }

    public function testBasicWheres(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $this->assertSame('select * from "users" where "id" = ?', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testBasicWhereNot(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot('name', 'foo')->whereNot('name', '<>', 'bar');
        $this->assertSame('select * from "users" where not "name" = ? and not "name" <> ?', $builder->toSql());
        $this->assertEquals(['foo', 'bar'], $builder->getBindings());
    }

    public function testPlainWheresMatchWheresThatTakeEveryCheck(): void
    {
        $calls = [
            ['id', 1], ['id', '=', 1], ['name', 'taylor'], ['price', 1.5], ['id', '=', 1, 'or'],
            ['likes', '>', 3], ['likes', '<=', 3.5], ['likes', '<', 3], ['likes', '>=', 3],
            ['name', '!=', 'a'], ['name', '<>', 'a'], ['name', 'like', '%a%'], ['name', 'not like', 'a'],
            ['name', 'ilike', 'a'], ['name', 'not ilike', 'a'], ['meta->lang', 'en'],
            // A value that reads as an operator is still a value when no operator is given.
            ['name', '='], ['name', 'like'],
            // None of these is a plain comparison.
            ['id', null], ['id', '=', null], ['id', '!=', null], ['flag', true], ['meta->flag', true],
            ['name', 'LIKE', 'a'], ['id', '&', 1], ['id', '<=>', 1], ['status', IntegerStatus::Done],
            ['id', [1, 2]], ['id', 'a', 'b'],
        ];

        foreach ($calls as $arguments) {
            $builder = $this->getBuilder();

            // Builder and JoinClause add a plain comparison directly; a subclass of either takes every check.
            $pairs = [
                [$builder, new class($builder->connection, $builder->grammar, $builder->processor) extends Builder {}],
                [new JoinClause($builder, 'inner', 'contacts'), new class($builder, 'inner', 'contacts') extends JoinClause {}],
            ];

            foreach ($pairs as [$plain, $checked]) {
                $plain->where(...$arguments);
                $checked->where(...$arguments);

                // The bindings are compared by type; a JSON boolean's expression is a new object per builder.
                $this->assertEquals($checked->wheres, $plain->wheres, json_encode($arguments));
                $this->assertSame($checked->getRawBindings(), $plain->getRawBindings(), json_encode($arguments));
            }
        }
    }

    public function testWhereKeepsItsChecksForABuilderSubclass(): void
    {
        $base = $this->getBuilder();
        $builder = new class($base->connection, $base->grammar, $base->processor) extends Builder {
            public int $flattened = 0;

            protected function flattenValue(mixed $value): mixed
            {
                ++$this->flattened;

                return parent::flattenValue($value);
            }
        };

        $builder->where('id', '=', 1);

        $this->assertSame(1, $builder->flattened);
        $this->assertSame([1], $builder->getBindings());
    }

    public function testBindingsAreCastTheSameWithAndWithoutTheCastMethod(): void
    {
        $values = [1, 'a', 1.5, null, true, new Raw('now()'), IntegerStatus::Done, StringStatus::Draft, NonBackedStatus::pending];
        $builder = $this->getBuilder();

        // Builder and JoinClause cast in place; a subclass of either calls castBinding() for every value.
        $pairs = [
            [$builder, new class($builder->connection, $builder->grammar, $builder->processor) extends Builder {}],
            [new JoinClause($builder, 'inner', 'contacts'), new class($builder, 'inner', 'contacts') extends JoinClause {}],
        ];

        foreach ($pairs as [$plain, $checked]) {
            $this->assertSame([1, 'a', 1.5, null, true, 2, 'draft', 'pending'], $plain->cleanBindings($values));
            $this->assertSame($checked->cleanBindings($values), $plain->cleanBindings($values));
            $this->assertSame($checked->addBinding($values)->getRawBindings(), $plain->addBinding($values)->getRawBindings());
        }
    }

    public function testBindingsGoThroughTheCastMethodOfABuilderSubclass(): void
    {
        $base = $this->getPostgresBuilder();
        $builder = new class($base->connection, $base->grammar, $base->processor) extends Builder {
            /**
             * The lists given to cleanBindings().
             *
             * @var list<array<mixed>>
             */
            public array $cleaned = [];

            public function cleanBindings(array $bindings): array
            {
                $this->cleaned[] = $bindings;

                return parent::cleanBindings($bindings);
            }

            public function castBinding(mixed $value): mixed
            {
                return is_int($value) ? $value * 10 : parent::castBinding($value);
            }
        };

        $this->assertSame([10, 'a'], $builder->cleanBindings([1, 'a']));
        $this->assertSame([20, 30], $builder->addBinding([2, 3])->getRawBindings()['where']);

        $builder->getConnection()->expects('insert')->with('insert into "users" ("id") values (?)', [40])->returns(true);
        $this->assertTrue($builder->from('users')->insert(['id' => 4]));

        // An upsert hands its record values and its bound update values to cleanBindings() as one list.
        $builder->cleaned = [];
        $builder->getConnection()->expects('affectingStatement')
            ->with('insert into "users" ("id") values (?) on conflict ("id") do update set "votes" = ?', [50, 60])
            ->returns(1);
        $this->assertSame(1, $builder->from('users')->upsert(['id' => 5], 'id', ['votes' => 6]));
        $this->assertSame([[5, 6]], $builder->cleaned);
    }

    public function testWheresWithArrayValue(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', [12]);
        $this->assertSame('select * from "users" where "id" = ?', $builder->toSql());
        $this->assertEquals([0 => 12], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', [12, 30]);
        $this->assertSame('select * from "users" where "id" = ?', $builder->toSql());
        $this->assertEquals([0 => 12], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '!=', [12, 30]);
        $this->assertSame('select * from "users" where "id" != ?', $builder->toSql());
        $this->assertEquals([0 => 12], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '<>', [12, 30]);
        $this->assertSame('select * from "users" where "id" <> ?', $builder->toSql());
        $this->assertEquals([0 => 12], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', [[12, 30]]);
        $this->assertSame('select * from "users" where "id" = ?', $builder->toSql());
        $this->assertEquals([0 => 12], $builder->getBindings());
    }

    public function testMySqlWrappingProtectsQuotationMarks(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->From('some`table');
        $this->assertSame('select * from `some``table`', $builder->toSql());
    }

    public function testDateBasedWheresAcceptsTwoArguments(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', 1);
        $this->assertSame('select * from `users` where date(`created_at`) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', 1);
        $this->assertSame('select * from `users` where day(`created_at`) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', 1);
        $this->assertSame('select * from `users` where month(`created_at`) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', 1);
        $this->assertSame('select * from `users` where year(`created_at`) = ?', $builder->toSql());
    }

    public function testDateBasedOrWheresAcceptsTwoArguments(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereDate('created_at', 1);
        $this->assertSame('select * from `users` where `id` = ? or date(`created_at`) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereDay('created_at', 1);
        $this->assertSame('select * from `users` where `id` = ? or day(`created_at`) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereMonth('created_at', 1);
        $this->assertSame('select * from `users` where `id` = ? or month(`created_at`) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereYear('created_at', 1);
        $this->assertSame('select * from `users` where `id` = ? or year(`created_at`) = ?', $builder->toSql());
    }

    public function testDateBasedWheresExpressionIsNotBound(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', new Raw('NOW()'))->where('admin', true);
        $this->assertEquals([true], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', new Raw('NOW()'));
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', new Raw('NOW()'));
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', new Raw('NOW()'));
        $this->assertSame([], $builder->getBindings());
    }

    public function testWhereDateMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', '=', '2015-12-21');
        $this->assertSame('select * from `users` where date(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => '2015-12-21'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', '=', new Raw('NOW()'));
        $this->assertSame('select * from `users` where date(`created_at`) = NOW()', $builder->toSql());
    }

    public function testWhereDayMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', '=', 1);
        $this->assertSame('select * from `users` where day(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testOrWhereDayMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', '=', 1)->orWhereDay('created_at', '=', 2);
        $this->assertSame('select * from `users` where day(`created_at`) = ? or day(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testOrWhereDayPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', '=', 1)->orWhereDay('created_at', '=', 2);
        $this->assertSame('select * from "users" where extract(day from "created_at") = ? or extract(day from "created_at") = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testWhereMonthMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', '=', 5);
        $this->assertSame('select * from `users` where month(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 5], $builder->getBindings());
    }

    public function testOrWhereMonthMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', '=', 5)->orWhereMonth('created_at', '=', 6);
        $this->assertSame('select * from `users` where month(`created_at`) = ? or month(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 5, 1 => 6], $builder->getBindings());
    }

    public function testOrWhereMonthPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', '=', 5)->orWhereMonth('created_at', '=', 6);
        $this->assertSame('select * from "users" where extract(month from "created_at") = ? or extract(month from "created_at") = ?', $builder->toSql());
        $this->assertEquals([0 => 5, 1 => 6], $builder->getBindings());
    }

    public function testWhereYearMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', '=', 2014);
        $this->assertSame('select * from `users` where year(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 2014], $builder->getBindings());
    }

    public function testOrWhereYearMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', '=', 2014)->orWhereYear('created_at', '=', 2015);
        $this->assertSame('select * from `users` where year(`created_at`) = ? or year(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 2014, 1 => 2015], $builder->getBindings());
    }

    public function testOrWhereYearPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', '=', 2014)->orWhereYear('created_at', '=', 2015);
        $this->assertSame('select * from "users" where extract(year from "created_at") = ? or extract(year from "created_at") = ?', $builder->toSql());
        $this->assertEquals([0 => 2014, 1 => 2015], $builder->getBindings());
    }

    public function testWhereTimeMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '>=', '22:00');
        $this->assertSame('select * from `users` where time(`created_at`) >= ?', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());
    }

    public function testWhereTimeOperatorOptionalMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '22:00');
        $this->assertSame('select * from `users` where time(`created_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());
    }

    public function testWhereTimeOperatorOptionalPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '22:00');
        $this->assertSame('select * from "users" where "created_at"::time = ?', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());
    }

    public function testOrWhereTimeMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '<=', '10:00')->orWhereTime('created_at', '>=', '22:00');
        $this->assertSame('select * from `users` where time(`created_at`) <= ? or time(`created_at`) >= ?', $builder->toSql());
        $this->assertEquals([0 => '10:00', 1 => '22:00'], $builder->getBindings());
    }

    public function testOrWhereTimePostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '<=', '10:00')->orWhereTime('created_at', '>=', '22:00');
        $this->assertSame('select * from "users" where "created_at"::time <= ? or "created_at"::time >= ?', $builder->toSql());
        $this->assertEquals([0 => '10:00', 1 => '22:00'], $builder->getBindings());
    }

    public function testWhereDatePostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', '=', '2015-12-21');
        $this->assertSame('select * from "users" where "created_at"::date = ?', $builder->toSql());
        $this->assertEquals([0 => '2015-12-21'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', new Raw('NOW()'));
        $this->assertSame('select * from "users" where "created_at"::date = NOW()', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDate('result->created_at', new Raw('NOW()'));
        $this->assertSame('select * from "users" where ("result"->>\'created_at\')::date = NOW()', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDate(new Raw('COALESCE(created_at, updated_at)'), new Raw('NOW()'));
        $this->assertSame('select * from "users" where COALESCE(created_at, updated_at)::date = NOW()', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDate(Str::of('result->created_at'), new Raw('NOW()'));
        $this->assertSame('select * from "users" where ("result"->>\'created_at\')::date = NOW()', $builder->toSql());
    }

    public function testWhereDayPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', '=', 1);
        $this->assertSame('select * from "users" where extract(day from "created_at") = ?', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testWhereMonthPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', '=', 5);
        $this->assertSame('select * from "users" where extract(month from "created_at") = ?', $builder->toSql());
        $this->assertEquals([0 => 5], $builder->getBindings());
    }

    public function testWhereYearPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', '=', 2014);
        $this->assertSame('select * from "users" where extract(year from "created_at") = ?', $builder->toSql());
        $this->assertEquals([0 => 2014], $builder->getBindings());
    }

    public function testWhereTimePostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '>=', '22:00');
        $this->assertSame('select * from "users" where "created_at"::time >= ?', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereTime('result->created_at', '>=', '22:00');
        $this->assertSame('select * from "users" where ("result"->>\'created_at\')::time >= ?', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereTime(new Raw('COALESCE(created_at, updated_at)'), '>=', '22:00');
        $this->assertSame('select * from "users" where COALESCE(created_at, updated_at)::time >= ?', $builder->toSql());
        $this->assertSame(['22:00'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereTime(Str::of('result->created_at'), '>=', '22:00');
        $this->assertSame('select * from "users" where ("result"->>\'created_at\')::time >= ?', $builder->toSql());
        $this->assertSame(['22:00'], $builder->getBindings());
    }

    public function testDateBasedWheresAcceptStringableColumns(): void
    {
        $column = new class implements BaseStringable {
            /**
             * Get the column name.
             */
            public function __toString(): string
            {
                return 'created_at';
            }
        };

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users');

        // Eloquent forwards these calls from a strict-typed file, so even non-strict callers pass the object through unconverted.
        (new EloquentBuilder($builder))
            ->whereDay($column, 1)
            ->orWhereMonth($column, 5)
            ->orWhereYear($column, 2014);

        $this->assertSame(
            'select * from "users" where extract(day from "created_at") = ? or extract(month from "created_at") = ? or extract(year from "created_at") = ?',
            $builder->toSql()
        );
        $this->assertSame(['01', '05', 2014], $builder->getBindings());
    }

    public function testDateBasedWhereKeepsExpressionsThatAreAlsoStringable(): void
    {
        $column = new class implements ExpressionContract, BaseStringable {
            /**
             * Get the value of the expression.
             */
            public function getValue(BaseGrammar $grammar): string
            {
                return 'COALESCE(created_at, updated_at)';
            }

            /**
             * Get the string form the query must not use.
             */
            public function __toString(): string
            {
                return 'created_at';
            }
        };

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereDate($column, new Raw('NOW()'));

        $this->assertSame('select * from "users" where COALESCE(created_at, updated_at)::date = NOW()', $builder->toSql());
    }

    public function testWherePast(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 23:45:06.123456');

        $testDate = CarbonImmutable::create('2022-04-20 23:45:06.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->wherePast('published_at');
        $this->assertSame('select * from "posts" where "published_at" < ?', $builder->toSql());
        $this->assertEquals([0 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWherePast('published_at');
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" < ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate], $builder->getBindings());
    }

    public function testWherePastUsesArray(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $testDate = CarbonImmutable::create('2022-04-20 12:34:56.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->wherePast(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "published_at" < ? and "held_at" < ?', $builder->toSql());
        $this->assertEquals([0 => $testDate, 1 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWherePast(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" < ? or "held_at" < ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate, 2 => $testDate], $builder->getBindings());
    }

    public function testWhereTodayMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereToday('published_at');
        $this->assertSame('select * from `posts` where date(`published_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereToday('published_at');
        $this->assertSame('select * from `posts` where `id` = ? or date(`published_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => '2022-04-20'], $builder->getBindings());
    }

    public function testPassingArrayToWhereTodayMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereToday(['published_at', 'held_at']);
        $this->assertSame('select * from `posts` where date(`published_at`) = ? and date(`held_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20', 1 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereToday(['published_at', 'held_at']);
        $this->assertSame('select * from `posts` where `id` = ? or date(`published_at`) = ? or date(`held_at`) = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => '2022-04-20', 2 => '2022-04-20'], $builder->getBindings());
    }

    public function testWhereFuture(): void
    {
        CarbonImmutable::setTestNow('2022-04-22 21:01:23.123456');

        $testDate = CarbonImmutable::create('2022-04-22 21:01:23.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->whereFuture('published_at');
        $this->assertSame('select * from "posts" where "published_at" > ?', $builder->toSql());
        $this->assertEquals([0 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereFuture('published_at');
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" > ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate], $builder->getBindings());
    }

    public function testPassingArrayToWhereFuture(): void
    {
        CarbonImmutable::setTestNow('2022-04-22 01:23:45.123456');

        $testDate = CarbonImmutable::create('2022-04-22 01:23:45.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->whereFuture(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "published_at" > ? and "held_at" > ?', $builder->toSql());
        $this->assertEquals([0 => $testDate, 1 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereFuture(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" > ? or "held_at" > ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate, 2 => $testDate], $builder->getBindings());
    }

    public function testWhereNowOrPast(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 23:45:06.123456');

        $testDate = CarbonImmutable::create('2022-04-20 23:45:06.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->whereNowOrPast('published_at');
        $this->assertSame('select * from "posts" where "published_at" <= ?', $builder->toSql());
        $this->assertEquals([0 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereNowOrPast('published_at');
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" <= ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate], $builder->getBindings());
    }

    public function testWhereNowOrPastUsesArray(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $testDate = CarbonImmutable::create('2022-04-20 12:34:56.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->whereNowOrPast(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "published_at" <= ? and "held_at" <= ?', $builder->toSql());
        $this->assertEquals([0 => $testDate, 1 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereNowOrPast(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" <= ? or "held_at" <= ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate, 2 => $testDate], $builder->getBindings());
    }

    public function testWhereNowOrFuture(): void
    {
        CarbonImmutable::setTestNow('2022-04-22 21:01:23.123456');

        $testDate = CarbonImmutable::create('2022-04-22 21:01:23.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->whereNowOrFuture('published_at');
        $this->assertSame('select * from "posts" where "published_at" >= ?', $builder->toSql());
        $this->assertEquals([0 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereNowOrFuture('published_at');
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" >= ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate], $builder->getBindings());
    }

    public function testWhereNowOrFutureUsesArray(): void
    {
        CarbonImmutable::setTestNow('2022-04-22 01:23:45.123456');

        $testDate = CarbonImmutable::create('2022-04-22 01:23:45.123456');

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->whereNowOrFuture(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "published_at" >= ? and "held_at" >= ?', $builder->toSql());
        $this->assertEquals([0 => $testDate, 1 => $testDate], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereNowOrFuture(['published_at', 'held_at']);
        $this->assertSame('select * from "posts" where "id" = ? or "published_at" >= ? or "held_at" >= ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => $testDate, 2 => $testDate], $builder->getBindings());
    }

    public function testWhereBeforeTodayMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereBeforeToday('published_at');
        $this->assertSame('select * from `posts` where date(`published_at`) < ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereBeforeToday('published_at');
        $this->assertSame('select * from `posts` where `id` = ? or date(`published_at`) < ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => '2022-04-20'], $builder->getBindings());
    }

    public function testWhereTodayOrBeforeMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereTodayOrBefore('published_at');
        $this->assertSame('select * from `posts` where date(`published_at`) <= ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereTodayOrBefore('published_at');
        $this->assertSame('select * from `posts` where `id` = ? or date(`published_at`) <= ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => '2022-04-20'], $builder->getBindings());
    }

    public function testWhereAfterTodayMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereAfterToday('published_at');
        $this->assertSame('select * from `posts` where date(`published_at`) > ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereAfterToday('published_at');
        $this->assertSame('select * from `posts` where `id` = ? or date(`published_at`) > ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => '2022-04-20'], $builder->getBindings());
    }

    public function testWhereTodayOrAfterMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereTodayOrAfter('published_at');
        $this->assertSame('select * from `posts` where date(`published_at`) >= ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->where('id', '=', 1)->orWhereTodayOrAfter('published_at');
        $this->assertSame('select * from `posts` where `id` = ? or date(`published_at`) >= ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => '2022-04-20'], $builder->getBindings());
    }

    public function testPassingArrayToTodayRelativeWhereMySQL(): void
    {
        CarbonImmutable::setTestNow('2022-04-20 12:34:56.123456');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereBeforeToday(['published_at', 'held_at']);
        $this->assertSame('select * from `posts` where date(`published_at`) < ? and date(`held_at`) < ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20', 1 => '2022-04-20'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('posts')->whereTodayOrAfter(['published_at', 'held_at']);
        $this->assertSame('select * from `posts` where date(`published_at`) >= ? and date(`held_at`) >= ?', $builder->toSql());
        $this->assertEquals([0 => '2022-04-20', 1 => '2022-04-20'], $builder->getBindings());
    }

    public function testWhereBinaryClauseMariaDb(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->select('*')->from('users')->whereBinary('name', 'john');
        $this->assertSame('select * from `users` where `name` = cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => 'john'], $builder->getBindings());

        $builder = $this->getMariaDbBuilder();
        $builder->select('*')->from('users')->whereNotBinary('name', 'john');
        $this->assertSame('select * from `users` where `name` != cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => 'john'], $builder->getBindings());
    }

    public function testWhereBinaryClauseMysql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereBinary('name', 'john');
        $this->assertSame('select * from `users` where `name` = cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => 'john'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNotBinary('name', 'john');
        $this->assertSame('select * from `users` where `name` != cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => 'john'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBinary('name', 'john');
        $this->assertSame('select * from `users` where `id` = ? or `name` = cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'john'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBinary('name', 'john');
        $this->assertSame('select * from `users` where `id` = ? or `name` != cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'john'], $builder->getBindings());
    }

    public function testWhereBinaryClausePostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereBinary('name', 'john');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('This database engine does not support binary comparison operations.');

        $builder->toSql();
    }

    public function testWhereBinaryClauseSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereBinary('name', 'john');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('This database engine does not support binary comparison operations.');

        $builder->toSql();
    }

    public function testWhereLikePostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', 'like', '1');
        $this->assertSame('select * from "users" where "id"::text like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', 'LIKE', '1');
        $this->assertSame('select * from "users" where "id"::text LIKE ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', 'ilike', '1');
        $this->assertSame('select * from "users" where "id"::text ilike ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', 'not like', '1');
        $this->assertSame('select * from "users" where "id"::text not like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', 'not ilike', '1');
        $this->assertSame('select * from "users" where "id"::text not ilike ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());
    }

    public function testWhereLikeClausePostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1');
        $this->assertSame('select * from "users" where "id"::text ilike ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1', false);
        $this->assertSame('select * from "users" where "id"::text ilike ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1', true);
        $this->assertSame('select * from "users" where "id"::text like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1');
        $this->assertSame('select * from "users" where "id"::text not ilike ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1', false);
        $this->assertSame('select * from "users" where "id"::text not ilike ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1', true);
        $this->assertSame('select * from "users" where "id"::text not like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());
    }

    public function testWhereLikeClauseMysql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1');
        $this->assertSame('select * from `users` where `id` like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1', false);
        $this->assertSame('select * from `users` where `id` like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1', true);
        $this->assertSame('select * from `users` where `id` like cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1');
        $this->assertSame('select * from `users` where `id` not like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1', false);
        $this->assertSame('select * from `users` where `id` not like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1', true);
        $this->assertSame('select * from `users` where `id` not like cast(? as binary)', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());
    }

    public function testWhereLikeClauseSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1');
        $this->assertSame('select * from "users" where "id" like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereLike('id', '1', true);
        $this->assertSame('select * from "users" where "id" glob ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereLike('description', 'Hell* _orld?%', true);
        $this->assertSame('select * from "users" where "description" glob ?', $builder->toSql());
        $this->assertEquals([0 => 'Hell[*] ?orld[?]*'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereNotLike('id', '1');
        $this->assertSame('select * from "users" where "id" not like ?', $builder->toSql());
        $this->assertEquals([0 => '1'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereNotLike('description', 'Hell* _orld?%', true);
        $this->assertSame('select * from "users" where "description" not glob ?', $builder->toSql());
        $this->assertEquals([0 => 'Hell[*] ?orld[?]*'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereLike('name', 'John%', true)->whereNotLike('name', '%Doe%', true);
        $this->assertSame('select * from "users" where "name" glob ? and "name" not glob ?', $builder->toSql());
        $this->assertEquals([0 => 'John*', 1 => '*Doe*'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereLike('name', 'John%')->orWhereLike('name', 'Jane%', true);
        $this->assertSame('select * from "users" where "name" like ? or "name" glob ?', $builder->toSql());
        $this->assertEquals([0 => 'John%', 1 => 'Jane*'], $builder->getBindings());
    }

    public function testWhereDateSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', '=', '2015-12-21');
        $this->assertSame('select * from "users" where strftime(\'%Y-%m-%d\', "created_at") = cast(? as text)', $builder->toSql());
        $this->assertEquals([0 => '2015-12-21'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereDate('created_at', new Raw('NOW()'));
        $this->assertSame('select * from "users" where strftime(\'%Y-%m-%d\', "created_at") = cast(NOW() as text)', $builder->toSql());
    }

    public function testWhereDaySqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereDay('created_at', '=', 1);
        $this->assertSame('select * from "users" where strftime(\'%d\', "created_at") = cast(? as text)', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testWhereMonthSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereMonth('created_at', '=', 5);
        $this->assertSame('select * from "users" where strftime(\'%m\', "created_at") = cast(? as text)', $builder->toSql());
        $this->assertEquals([0 => 5], $builder->getBindings());
    }

    public function testWhereYearSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereYear('created_at', '=', 2014);
        $this->assertSame('select * from "users" where strftime(\'%Y\', "created_at") = cast(? as text)', $builder->toSql());
        $this->assertEquals([0 => 2014], $builder->getBindings());
    }

    public function testWhereTimeSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '>=', '22:00');
        $this->assertSame('select * from "users" where strftime(\'%H:%M:%S\', "created_at") >= cast(? as text)', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());
    }

    public function testWhereTimeOperatorOptionalSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereTime('created_at', '22:00');
        $this->assertSame('select * from "users" where strftime(\'%H:%M:%S\', "created_at") = cast(? as text)', $builder->toSql());
        $this->assertEquals([0 => '22:00'], $builder->getBindings());
    }

    public function testWhereNullSafeEquals(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNullSafeEquals('foo', 'bar');
        $this->assertSame('select * from "users" where "foo" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNullSafeEquals('foo', 'bar')->whereNullSafeEquals('baz', 'qux');
        $this->assertSame('select * from "users" where "foo" is not distinct from ? and "baz" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar', 'qux'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNullSafeEquals('foo', 'bar')->whereNullSafeEquals('baz', null);

        $this->assertSame('select * from "users" where "foo" is not distinct from ? and "baz" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar', null], $builder->getBindings());
    }

    public function testOrWhereNullSafeEquals(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', 'bar')->orWhereNullSafeEquals('baz', 'qux');
        $this->assertSame('select * from "users" where "foo" = ? or "baz" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar', 'qux'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', 'bar')->orWhereNullSafeEquals('baz', new Raw('qux'));

        $this->assertSame('select * from "users" where "foo" = ? or "baz" is not distinct from qux', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsViaNullSafeOperator(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', '<=>', 'bar');
        $this->assertSame('select * from "users" where "foo" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithNullViaOperator(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', '<=>', null);
        $this->assertSame('select * from "users" where "foo" is null', $builder->toSql());
    }

    public function testWhereNullSafeEqualsMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNullSafeEquals('foo', 'bar');
        $this->assertSame('select * from `users` where `foo` <=> ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('foo', '<=>', 'bar');
        $this->assertSame('select * from `users` where `foo` <=> ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsSQLite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereNullSafeEquals('foo', 'bar');
        $this->assertSame('select * from "users" where "foo" is ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('foo', '<=>', 'bar');
        $this->assertSame('select * from "users" where "foo" is ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereNullSafeEquals('foo', 'bar');
        $this->assertSame('select * from "users" where "foo" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('foo', '<=>', 'bar');
        $this->assertSame('select * from "users" where "foo" is not distinct from ?', $builder->toSql());
        $this->assertSame(['bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithJsonBooleansMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->where('id', 1)->whereNullSafeEquals('options->enabled', true)->orWhereNullSafeEquals('options->archived', false);
        $this->assertSame('select * from `users` where `id` = ? and json_extract(`options`, \'$."enabled"\') <=> true or json_extract(`options`, \'$."archived"\') <=> false', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->from('users')->where('id', 1)->where('options->enabled', '<=>', true)->orWhere('options->archived', '<=>', false);
        $this->assertSame('select * from `users` where `id` = ? and json_extract(`options`, \'$."enabled"\') <=> true or json_extract(`options`, \'$."archived"\') <=> false', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithJsonBooleansSQLite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->from('users')->where('id', 1)->whereNullSafeEquals('options->enabled', true)->orWhereNullSafeEquals('options->archived', false);
        $this->assertSame('select * from "users" where "id" = ? and json_extract("options", \'$."enabled"\') is 1 or json_extract("options", \'$."archived"\') is 0', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->from('users')->where('id', 1)->where('options->enabled', '<=>', true)->orWhere('options->archived', '<=>', false);
        $this->assertSame('select * from "users" where "id" = ? and json_extract("options", \'$."enabled"\') is 1 or json_extract("options", \'$."archived"\') is 0', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithJsonBooleansPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->where('id', 1)->whereNullSafeEquals('options->enabled', true)->orWhereNullSafeEquals('options->archived', false);
        $this->assertSame('select * from "users" where "id" = ? and ("options"->\'enabled\')::jsonb is not distinct from \'true\'::jsonb or ("options"->\'archived\')::jsonb is not distinct from \'false\'::jsonb', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->from('users')->where('id', 1)->where('options->enabled', '<=>', true)->orWhere('options->archived', '<=>', false);
        $this->assertSame('select * from "users" where "id" = ? and ("options"->\'enabled\')::jsonb is not distinct from \'true\'::jsonb or ("options"->\'archived\')::jsonb is not distinct from \'false\'::jsonb', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithSubqueryMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->where('id', 1)->orWhere('foo', '<=>', fn (Builder $query) => $query->selectRaw('?', ['bar']));

        $this->assertSame('select * from `users` where `id` = ? or `foo` <=> (select ?)', $builder->toSql());
        $this->assertSame([1, 'bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithSubquerySQLite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->from('users')->where('id', 1)->orWhere('foo', '<=>', fn (Builder $query) => $query->selectRaw('?', ['bar']));

        $this->assertSame('select * from "users" where "id" = ? or "foo" is (select ?)', $builder->toSql());
        $this->assertSame([1, 'bar'], $builder->getBindings());
    }

    public function testWhereNullSafeEqualsWithSubqueryPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->where('id', 1)->orWhere('foo', '<=>', fn (Builder $query) => $query->selectRaw('?', ['bar']));

        $this->assertSame('select * from "users" where "id" = ? or "foo" is not distinct from (select ?)', $builder->toSql());
        $this->assertSame([1, 'bar'], $builder->getBindings());
    }

    public function testWhereColumnNullSafeEqualsMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereColumn('first_name', '<=>', 'last_name');
        $this->assertSame('select * from `users` where `first_name` <=> `last_name`', $builder->toSql());
    }

    public function testWhereColumnNullSafeEqualsSQLite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereColumn('first_name', '<=>', 'last_name');
        $this->assertSame('select * from "users" where "first_name" is "last_name"', $builder->toSql());
    }

    public function testWhereColumnNullSafeEqualsPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereColumn('updated_at', '<=>', 'created_at');
        $this->assertSame('select * from "users" where "id" = ? or "updated_at" is not distinct from "created_at"', $builder->toSql());
        $this->assertSame([1], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->join('contacts', 'users.email', '<=>', 'contacts.email');
        $this->assertSame('select * from "users" inner join "contacts" on "users"."email" is not distinct from "contacts"."email"', $builder->toSql());
    }

    public function testWhereBetweens(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', [1, 2]);
        $this->assertSame('select * from "users" where "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', [[1, 2, 3]]);
        $this->assertSame('select * from "users" where "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', [[1], [2, 3]]);
        $this->assertSame('select * from "users" where "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotBetween('id', [1, 2]);
        $this->assertSame('select * from "users" where "id" not between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where "id" between 1 and 2', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', [new Raw(1), 2, 3]);
        $this->assertSame('select * from "users" where "id" between 1 and ?', $builder->toSql());
        $this->assertSame([2], $builder->getBindings());

        $builder = $this->getBuilder();
        $period = today()->toPeriod(now()->addDay()->startOfDay());
        $builder->select('*')->from('users')->whereBetween('created_at', $period);
        $this->assertSame('select * from "users" where "created_at" between ? and ?', $builder->toSql());
        $this->assertEquals([today(), now()->addDay()->startOfDay()], $builder->getBindings());

        // custom long carbon period date
        $builder = $this->getBuilder();
        $period = today()->toPeriod(now()->addMonth()->startOfDay());
        $builder->select('*')->from('users')->whereBetween('created_at', $period);
        $this->assertSame('select * from "users" where "created_at" between ? and ?', $builder->toSql());
        $this->assertEquals([today(), now()->addMonth()->startOfDay()], $builder->getBindings());

        $start = today();

        $builder = $this->getBuilder();
        $period = new DatePeriod($start, new DateInterval('P1D'), $start->addDays(5));
        $builder->select('*')->from('users')->whereBetween('created_at', $period);
        $this->assertSame('select * from "users" where "created_at" between ? and ?', $builder->toSql());
        $this->assertEquals([$start, $start->addDays(5)], $builder->getBindings());

        $builder = $this->getBuilder();
        $period = new DatePeriod($start, new DateInterval('P1D'), 5);
        $builder->select('*')->from('users')->whereBetween('created_at', $period);
        $this->assertSame('select * from "users" where "created_at" between ? and ?', $builder->toSql());
        $this->assertEquals([$start, $start->addDays(5)], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', collect([1, 2]));
        $this->assertSame('select * from "users" where "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween('id', LazyCollection::make([1, 2]));
        $this->assertSame('select * from "users" where "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $subqueryBuilder = $this->getBuilder();
        $subqueryBuilder->select('id')->from('posts')->where('status', 'published')->orderByDesc('created_at')->limit(1);
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetween($subqueryBuilder, collect([1, 2]));
        $this->assertSame('select * from "users" where (select "id" from "posts" where "status" = ? order by "created_at" desc limit 1) between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 'published', 1 => 1, 2 => 2], $builder->getBindings());
    }

    public function testOrWhereBetween(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBetween('id', [3, 5]);
        $this->assertSame('select * from "users" where "id" = ? or "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 5], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBetween('id', [[3, 4, 5]]);
        $this->assertSame('select * from "users" where "id" = ? or "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 4], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBetween('id', [[3, 5]]);
        $this->assertSame('select * from "users" where "id" = ? or "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 5], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBetween('id', [[4], [6, 8]]);
        $this->assertSame('select * from "users" where "id" = ? or "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 4, 2 => 6], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBetween('id', collect([3, 4]));
        $this->assertSame('select * from "users" where "id" = ? or "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 4], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereBetween('id', [new Raw(3), new Raw(4)]);
        $this->assertSame('select * from "users" where "id" = ? or "id" between 3 and 4', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testOrWhereNotBetween(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBetween('id', [3, 5]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 5], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBetween('id', [[3, 4, 5]]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 4], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBetween('id', [[3, 5]]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 5], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBetween('id', [[4], [6, 8]]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 4, 2 => 6], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBetween('id', collect([3, 4]));
        $this->assertSame('select * from "users" where "id" = ? or "id" not between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 3, 2 => 4], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotBetween('id', [new Raw(3), new Raw(4)]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between 3 and 4', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testWhereBetweenColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetweenColumns('id', ['users.created_at', 'users.updated_at']);
        $this->assertSame('select * from "users" where "id" between "users"."created_at" and "users"."updated_at"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotBetweenColumns('id', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetweenColumns('id', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where "id" between 1 and 2', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $subqueryBuilder = $this->getBuilder();
        $subqueryBuilder->select('created_at')->from('posts')->where('status', 'published')->orderByDesc('created_at')->limit(1);
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereBetweenColumns($subqueryBuilder, ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where (select "created_at" from "posts" where "status" = ? order by "created_at" desc limit 1) between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 'published'], $builder->getBindings());
    }

    public function testOrWhereBetweenColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereBetweenColumns('id', ['users.created_at', 'users.updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or "id" between "users"."created_at" and "users"."updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereBetweenColumns('id', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or "id" between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereBetweenColumns('id', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where "id" = ? or "id" between 1 and 2', $builder->toSql());
        $this->assertEquals([0 => 2], $builder->getBindings());
    }

    public function testOrWhereNotBetweenColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereNotBetweenColumns('id', ['users.created_at', 'users.updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between "users"."created_at" and "users"."updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereNotBetweenColumns('id', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereNotBetweenColumns('id', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not between 1 and 2', $builder->toSql());
        $this->assertEquals([0 => 2], $builder->getBindings());
    }

    public function testWhereValueBetween(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where ? between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where ? between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueBetween('2020-01-01 19:30:00', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where ? between 1 and 2', $builder->toSql());
        $this->assertEquals([0 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueBetween(new Raw(1), ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where 1 between "created_at" and "updated_at"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testOrWhereValueBetween(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or ? between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or ? between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueBetween('2020-01-01 19:30:00', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where "id" = ? or ? between 1 and 2', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueBetween(new Raw(1), ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or 1 between "created_at" and "updated_at"', $builder->toSql());
        $this->assertSame([0 => 2], $builder->getBindings());
    }

    public function testWhereValueNotBetween(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueNotBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where ? not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueNotBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where ? not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueNotBetween('2020-01-01 19:30:00', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where ? not between 1 and 2', $builder->toSql());
        $this->assertEquals([0 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereValueNotBetween(new Raw(1), ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where 1 not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testOrWhereValueNotBetween(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueNotBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or ? not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueNotBetween('2020-01-01 19:30:00', ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or ? not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueNotBetween('2020-01-01 19:30:00', [new Raw(1), new Raw(2)]);
        $this->assertSame('select * from "users" where "id" = ? or ? not between 1 and 2', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => '2020-01-01 19:30:00'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 2)->orWhereValueNotBetween(new Raw(1), ['created_at', 'updated_at']);
        $this->assertSame('select * from "users" where "id" = ? or 1 not between "created_at" and "updated_at"', $builder->toSql());
        $this->assertSame([0 => 2], $builder->getBindings());
    }

    public function testBasicOrWheres(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhere('email', '=', 'foo');
        $this->assertSame('select * from "users" where "id" = ? or "email" = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'foo'], $builder->getBindings());
    }

    public function testBasicOrWhereNot(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orWhereNot('name', 'foo')->orWhereNot('name', '<>', 'bar');
        $this->assertSame('select * from "users" where not "name" = ? or not "name" <> ?', $builder->toSql());
        $this->assertEquals(['foo', 'bar'], $builder->getBindings());
    }

    public function testRawWheres(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereRaw('id = ? or email = ?', [1, 'foo']);
        $this->assertSame('select * from "users" where id = ? or email = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'foo'], $builder->getBindings());
    }

    public function testRawOrWheres(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereRaw('email = ?', ['foo']);
        $this->assertSame('select * from "users" where "id" = ? or email = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'foo'], $builder->getBindings());
    }

    public function testRawWhereAndOrderExpressionsKeepTheirBindings(): void
    {
        $query = $this->getBuilder()->from('users')->where('id', 1)
            ->orWhereRaw(new Raw('email = ?'), ['foo'])
            ->orderByRaw(new Raw('field(status, ?, ?)'), ['active', 'pending']);

        $this->assertSame('select * from "users" where "id" = ? or email = ? order by field(status, ?, ?)', $query->toSql());
        $this->assertSame([1, 'foo', 'active', 'pending'], $query->getBindings());
    }

    public function testBasicWhereIns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', [1, 2, 3]);
        $this->assertSame('select * from "users" where "id" in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2, 2 => 3], $builder->getBindings());

        // associative arrays as values:
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', [
            'issue' => 45582,
            'id' => 2,
            3,
        ]);
        $this->assertSame('select * from "users" where "id" in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([0 => 45582, 1 => 2, 2 => 3], $builder->getBindings());

        // can accept some nested arrays as values.
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', [
            ['issue' => 45582],
            ['id' => 2],
            [3],
        ]);
        $this->assertSame('select * from "users" where "id" in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([0 => 45582, 1 => 2, 2 => 3], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereIn('id', [1, 2, 3]);
        $this->assertSame('select * from "users" where "id" = ? or "id" in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 1, 2 => 2, 3 => 3], $builder->getBindings());
    }

    public function testBasicWhereInsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', [
            [
                'a' => 1,
                'b' => 1,
            ],
            ['c' => 2],
            [3],
        ]);
    }

    public function testBasicWhereNotIns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotIn('id', [1, 2, 3]);
        $this->assertSame('select * from "users" where "id" not in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2, 2 => 3], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotIn('id', [1, 2, 3]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 1, 2 => 2, 3 => 3], $builder->getBindings());
    }

    public function testRawWhereIns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', [new Raw(1)]);
        $this->assertSame('select * from "users" where "id" in (1)', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereIn('id', [new Raw(1)]);
        $this->assertSame('select * from "users" where "id" = ? or "id" in (1)', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testEmptyWhereIns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', []);
        $this->assertSame('select * from "users" where 0 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereIn('id', []);
        $this->assertSame('select * from "users" where "id" = ? or 0 = 1', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testEmptyWhereNotIns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotIn('id', []);
        $this->assertSame('select * from "users" where 1 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNotIn('id', []);
        $this->assertSame('select * from "users" where "id" = ? or 1 = 1', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testWhereIntegerInRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerInRaw('id', [
            '1a', 2, Bar::Foo,
        ]);
        $this->assertSame('select * from "users" where "id" in (1, 2, 5)', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerInRaw('id', [
            ['id' => '1a'],
            ['id' => 2],
            ['any' => '3'],
            ['id' => Bar::Foo],
        ]);
        $this->assertSame('select * from "users" where "id" in (1, 2, 3, 5)', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerInRaw('id', [1, null]);
        $this->assertSame('select * from "users" where "id" in (1)', $builder->toSql());
    }

    public function testWhereIntegerInRawKeepsEachValueAtItsPositionAmongAllValues(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->whereIntegerInRaw('id', [1, null, '3', Bar::Foo]);
        $this->assertSame([0 => 1, 2 => 3, 3 => 5], $builder->wheres[0]['values']);

        $builder = $this->getBuilder();
        $builder->from('users')->whereIntegerInRaw('id', [1, [], [[null], ['3']], new Collection([Bar::Foo])]);
        $this->assertSame([0 => 1, 2 => 3, 3 => 5], $builder->wheres[0]['values']);
    }

    public function testIntegerListsUseStringableValuesAndPreserveFloatTruncation(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->whereIntegerInRaw('id', [Str::of('2'), [Str::of('3')], 1.9999999999999998]);

        $this->assertSame('select * from "users" where "id" in (2, 3, 1)', $builder->toSql());
    }

    public function testWhereInRejectsNestedValues(): void
    {
        $invalid = [
            [[1, 2], [3]],
            [[[1, 2]]],
            [new Collection([1, 2])],
            [[[1, 2]], []],
            [[], [[1, new Raw('2')]]],
            [[]],
        ];

        foreach ($invalid as $values) {
            try {
                $this->getBuilder()->from('users')->whereIn('id', $values);
                $this->fail('Nested values were accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Nested arrays may not be passed to whereIn method.', $exception->getMessage());
            }
        }
    }

    public function testWhereInUnwrapsSingletonNestedExpressionAndLazyCollectionOnce(): void
    {
        $builder = $this->getBuilder()->select('*')->from('users')->whereIn('id', [[new Raw('1')], 2]);
        $this->assertSame('select * from "users" where "id" in (1, ?)', $builder->toSql());
        $this->assertSame([2], $builder->getBindings());

        $traversals = 0;
        $lazy = LazyCollection::make(static function () use (&$traversals): Generator {
            if (++$traversals === 1) {
                yield 7;
            }
        });

        $builder = $this->getBuilder()->select('*')->from('users')->whereIn('id', [[$lazy]]);
        $this->assertSame('select * from "users" where "id" in (?)', $builder->toSql());
        $this->assertSame([7], $builder->getBindings());
        $this->assertSame(1, $traversals);
    }

    public function testOrWhereIntegerInRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereIntegerInRaw('id', ['1a', 2]);
        $this->assertSame('select * from "users" where "id" = ? or "id" in (1, 2)', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testWhereIntegerNotInRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerNotInRaw('id', ['1a', 2]);
        $this->assertSame('select * from "users" where "id" not in (1, 2)', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerNotInRaw('id', [1, null]);
        $this->assertSame('select * from "users" where "id" not in (1)', $builder->toSql());
    }

    public function testOrWhereIntegerNotInRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereIntegerNotInRaw('id', ['1a', 2]);
        $this->assertSame('select * from "users" where "id" = ? or "id" not in (1, 2)', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testEmptyWhereIntegerInRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerInRaw('id', []);
        $this->assertSame('select * from "users" where 0 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testEmptyWhereIntegerNotInRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIntegerNotInRaw('id', []);
        $this->assertSame('select * from "users" where 1 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testBasicWhereColumn(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn('first_name', 'last_name')->orWhereColumn('first_name', 'middle_name');
        $this->assertSame('select * from "users" where "first_name" = "last_name" or "first_name" = "middle_name"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn('updated_at', '>', 'created_at');
        $this->assertSame('select * from "users" where "updated_at" > "created_at"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testArrayWhereColumn(): void
    {
        $conditions = [
            ['first_name', 'last_name'],
            ['updated_at', '>', 'created_at'],
        ];

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn($conditions);
        $this->assertSame('select * from "users" where ("first_name" = "last_name" and "updated_at" > "created_at")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testWhereFulltextMySql(): void
    {
        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World');
        $this->assertSame('select * from `users` where match (`body`) against (? in natural language mode)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['expanded' => true]);
        $this->assertSame('select * from `users` where match (`body`) against (? in natural language mode with query expansion)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', '+Hello -World', ['mode' => 'boolean']);
        $this->assertSame('select * from `users` where match (`body`) against (? in boolean mode)', $builder->toSql());
        $this->assertEquals(['+Hello -World'], $builder->getBindings());

        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', '+Hello -World', ['mode' => 'boolean', 'expanded' => true]);
        $this->assertSame('select * from `users` where match (`body`) against (? in boolean mode)', $builder->toSql());
        $this->assertEquals(['+Hello -World'], $builder->getBindings());

        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText(['body', 'title'], 'Car,Plane');
        $this->assertSame('select * from `users` where match (`body`, `title`) against (? in natural language mode)', $builder->toSql());
        $this->assertEquals(['Car,Plane'], $builder->getBindings());
    }

    public function testWhereFulltextPostgres(): void
    {
        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World');
        $this->assertSame('select * from "users" where (to_tsvector(\'english\', "body")) @@ plainto_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['language' => 'simple']);
        $this->assertSame('select * from "users" where (to_tsvector(\'simple\', "body")) @@ plainto_tsquery(\'simple\', ?)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['language' => 'greek']);
        $this->assertSame('select * from "users" where (to_tsvector(\'greek\', "body")) @@ plainto_tsquery(\'greek\', ?)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['mode' => 'plain']);
        $this->assertSame('select * from "users" where (to_tsvector(\'english\', "body")) @@ plainto_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['mode' => 'phrase']);
        $this->assertSame('select * from "users" where (to_tsvector(\'english\', "body")) @@ phraseto_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', '+Hello -World', ['mode' => 'websearch']);
        $this->assertSame('select * from "users" where (to_tsvector(\'english\', "body")) @@ websearch_to_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertEquals(['+Hello -World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['language' => 'simple', 'mode' => 'plain']);
        $this->assertSame('select * from "users" where (to_tsvector(\'simple\', "body")) @@ plainto_tsquery(\'simple\', ?)', $builder->toSql());
        $this->assertEquals(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText(['body', 'title'], 'Car Plane');
        $this->assertSame('select * from "users" where (coalesce(to_tsvector(\'english\', "body"), \'\'::tsvector) || coalesce(to_tsvector(\'english\', "title"), \'\'::tsvector)) @@ plainto_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertEquals(['Car Plane'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText(['body', 'title'], 'Air | Plan:* -Car', ['mode' => 'raw']);
        $this->assertSame('select * from "users" where (coalesce(to_tsvector(\'english\', "body"), \'\'::tsvector) || coalesce(to_tsvector(\'english\', "title"), \'\'::tsvector)) @@ to_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertEquals(['Air | Plan:* -Car'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('search_vector', 'Hello World', ['vector' => true]);
        $this->assertSame('select * from "users" where ("search_vector") @@ plainto_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertSame(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('search_vector_nl', 'Hello World', ['vector' => true, 'language' => 'dutch']);
        $this->assertSame('select * from "users" where ("search_vector_nl") @@ plainto_tsquery(\'dutch\', ?)', $builder->toSql());
        $this->assertSame(['Hello World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText('search_vector', '+Hello -World', ['vector' => true, 'mode' => 'websearch']);
        $this->assertSame('select * from "users" where ("search_vector") @@ websearch_to_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertSame(['+Hello -World'], $builder->getBindings());

        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->select('*')->from('users')->whereFullText(['tsv_title', 'tsv_body'], 'Car Plane', ['vector' => true]);
        $this->assertSame('select * from "users" where (coalesce("tsv_title", \'\'::tsvector) || coalesce("tsv_body", \'\'::tsvector)) @@ plainto_tsquery(\'english\', ?)', $builder->toSql());
        $this->assertSame(['Car Plane'], $builder->getBindings());
    }

    public function testWhereFulltextPostgresOnlyUsesLanguagesShippedByTheServer(): void
    {
        foreach (['17.6' => [], '18.1' => ['estonian'], '19.0' => ['esperanto', 'estonian', 'polish']] as $version => $shipped) {
            foreach (['esperanto', 'estonian', 'polish'] as $language) {
                $builder = $this->getPostgresBuilderWithProcessor();
                $builder->getConnection()->expects('reconnectIfMissingConnection');
                $builder->getConnection()->expects('getServerVersion')->returns($version);
                $builder->select('*')->from('users')->whereFullText('body', 'Hello World', ['language' => $language]);
                $expected = in_array($language, $shipped, true) ? $language : 'english';
                $this->assertSame('select * from "users" where (to_tsvector(\'' . $expected . '\', "body")) @@ plainto_tsquery(\'' . $expected . '\', ?)', $builder->toSql());
            }
        }
    }

    public function testWhereAll(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAll(['last_name', 'email'], '%Otwell%');
        $this->assertSame('select * from "users" where ("last_name" = ? and "email" = ?)', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAll(['last_name', 'email'], 'not like', '%Otwell%');
        $this->assertSame('select * from "users" where ("last_name" not like ? and "email" not like ?)', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAll([
            fn (Builder $query) => $query->where('last_name', 'like', '%Otwell%'),
            fn (Builder $query) => $query->where('email', 'like', '%Otwell%'),
        ]);
        $this->assertSame('select * from "users" where (("last_name" like ?) and ("email" like ?))', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());
    }

    public function testOrWhereAll(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereAll(['last_name', 'email'], 'like', '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? or ("last_name" like ? and "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->whereAll(['last_name', 'email'], 'like', '%Otwell%', 'or');
        $this->assertSame('select * from "users" where "first_name" like ? or ("last_name" like ? and "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereAll(['last_name', 'email'], '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? or ("last_name" = ? and "email" = ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereAll([
            fn (Builder $query) => $query->where('last_name', 'like', '%Otwell%'),
            fn (Builder $query) => $query->where('email', 'like', '%Otwell%'),
        ]);
        $this->assertSame('select * from "users" where "first_name" like ? or (("last_name" like ?) and ("email" like ?))', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());
    }

    public function testWhereAny(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAny(['last_name', 'email'], 'like', '%Otwell%');
        $this->assertSame('select * from "users" where ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAny(['last_name', 'email'], '%Otwell%');
        $this->assertSame('select * from "users" where ("last_name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAny([
            fn (Builder $query) => $query->where('last_name', 'like', '%Otwell%'),
            fn (Builder $query) => $query->where('email', 'like', '%Otwell%'),
        ]);
        $this->assertSame('select * from "users" where (("last_name" like ?) or ("email" like ?))', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());
    }

    public function testOrWhereAny(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereAny(['last_name', 'email'], 'like', '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? or ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->whereAny(['last_name', 'email'], 'like', '%Otwell%', 'or');
        $this->assertSame('select * from "users" where "first_name" like ? or ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereAny(['last_name', 'email'], '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? or ("last_name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereAny([
            fn (Builder $query) => $query->where('last_name', 'like', '%Otwell%'),
            fn (Builder $query) => $query->where('email', 'like', '%Otwell%'),
        ]);
        $this->assertSame('select * from "users" where "first_name" like ? or (("last_name" like ?) or ("email" like ?))', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());
    }

    public function testWhereNone(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone(['last_name', 'email'], 'like', '%Otwell%');
        $this->assertSame('select * from "users" where not ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone(['last_name', 'email'], 'Otwell');
        $this->assertSame('select * from "users" where not ("last_name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals(['Otwell', 'Otwell'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->whereNone(['last_name', 'email'], 'like', '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? and not ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone([
            fn (Builder $query) => $query->where('last_name', 'like', '%Otwell%'),
            fn (Builder $query) => $query->where('email', 'like', '%Otwell%'),
        ]);
        $this->assertSame('select * from "users" where not (("last_name" like ?) or ("email" like ?))', $builder->toSql());
        $this->assertEquals(['%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone(['last_name'], '<>', null);
        $this->assertSame('select * from "users" where not ("last_name" is not null)', $builder->toSql());
        $this->assertEquals([], $builder->getBindings());
    }

    public function testOrWhereNone(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereNone(['last_name', 'email'], 'like', '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? or not ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->whereNone(['last_name', 'email'], 'like', '%Otwell%', 'or');
        $this->assertSame('select * from "users" where "first_name" like ? or not ("last_name" like ? or "email" like ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereNone(['last_name', 'email'], '%Otwell%');
        $this->assertSame('select * from "users" where "first_name" like ? or not ("last_name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('first_name', 'like', '%Taylor%')->orWhereNone([
            fn (Builder $query) => $query->where('last_name', 'like', '%Otwell%'),
            fn (Builder $query) => $query->where('email', 'like', '%Otwell%'),
        ]);
        $this->assertSame('select * from "users" where "first_name" like ? or not (("last_name" like ?) or ("email" like ?))', $builder->toSql());
        $this->assertEquals(['%Taylor%', '%Otwell%', '%Otwell%'], $builder->getBindings());
    }

    public function testUnions(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->union($this->getBuilder()->select('*')->from('users')->where('id', '=', 2));
        $this->assertSame('(select * from "users" where "id" = ?) union (select * from "users" where "id" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->union($this->getMySqlBuilder()->select('*')->from('users')->where('id', '=', 2));
        $this->assertSame('(select * from `users` where `id` = ?) union (select * from `users` where `id` = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getMysqlBuilder();
        $expectedSql = '(select `a` from `t1` where `a` = ? and `b` = ?) union (select `a` from `t2` where `a` = ? and `b` = ?) order by `a` asc limit 10';
        $union = $this->getMysqlBuilder()->select('a')->from('t2')->where('a', 11)->where('b', 2);
        $builder->select('a')->from('t1')->where('a', 10)->where('b', 1)->union($union)->orderBy('a')->limit(10);
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals([0 => 10, 1 => 1, 2 => 11, 3 => 2], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $expectedSql = '(select "name" from "users" where "id" = ?) union (select "name" from "users" where "id" = ?)';
        $builder->select('name')->from('users')->where('id', '=', 1);
        $builder->union($this->getPostgresBuilder()->select('name')->from('users')->where('id', '=', 2));
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $expectedSql = 'select * from (select "name" from "users" where "id" = ?) union select * from (select "name" from "users" where "id" = ?)';
        $builder->select('name')->from('users')->where('id', '=', 1);
        $builder->union($this->getSQLiteBuilder()->select('name')->from('users')->where('id', '=', 2));
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $eloquentBuilder = new EloquentBuilder($this->getBuilder());
        $builder->select('*')->from('users')->where('id', '=', 1)->union($eloquentBuilder->select('*')->from('users')->where('id', '=', 2));
        $this->assertSame('(select * from "users" where "id" = ?) union (select * from "users" where "id" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testUnionAlls(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->unionAll($this->getBuilder()->select('*')->from('users')->where('id', '=', 2));
        $this->assertSame('(select * from "users" where "id" = ?) union all (select * from "users" where "id" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $expectedSql = '(select * from "users" where "id" = ?) union all (select * from "users" where "id" = ?)';
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->unionAll($this->getBuilder()->select('*')->from('users')->where('id', '=', 2));
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $eloquentBuilder = new EloquentBuilder($this->getBuilder());
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->unionAll($eloquentBuilder->select('*')->from('users')->where('id', '=', 2));
        $this->assertSame('(select * from "users" where "id" = ?) union all (select * from "users" where "id" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testMultipleUnions(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->union($this->getBuilder()->select('*')->from('users')->where('id', '=', 2));
        $builder->union($this->getBuilder()->select('*')->from('users')->where('id', '=', 3));
        $this->assertSame('(select * from "users" where "id" = ?) union (select * from "users" where "id" = ?) union (select * from "users" where "id" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2, 2 => 3], $builder->getBindings());
    }

    public function testMultipleUnionAlls(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->unionAll($this->getBuilder()->select('*')->from('users')->where('id', '=', 2));
        $builder->unionAll($this->getBuilder()->select('*')->from('users')->where('id', '=', 3));
        $this->assertSame('(select * from "users" where "id" = ?) union all (select * from "users" where "id" = ?) union all (select * from "users" where "id" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2, 2 => 3], $builder->getBindings());
    }

    public function testUnionOrderBys(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->union($this->getBuilder()->select('*')->from('users')->where('id', '=', 2));
        $builder->orderBy('id', 'desc');
        $this->assertSame('(select * from "users" where "id" = ?) union (select * from "users" where "id" = ?) order by "id" desc', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testUnionLimitsAndOffsets(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users');
        $builder->union($this->getBuilder()->select('*')->from('dogs'));
        $builder->offset(5)->limit(10);
        $this->assertSame('(select * from "users") union (select * from "dogs") limit 10 offset 5', $builder->toSql());

        $expectedSql = '(select * from "users") union (select * from "dogs") limit 10 offset 5';
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users');
        $builder->union($this->getBuilder()->select('*')->from('dogs'));
        $builder->offset(5)->limit(10);
        $this->assertEquals($expectedSql, $builder->toSql());

        $expectedSql = '(select * from "users" limit 11) union (select * from "dogs" limit 22) limit 10 offset 5';
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->limit(11);
        $builder->union($this->getBuilder()->select('*')->from('dogs')->limit(22));
        $builder->offset(5)->limit(10);
        $this->assertEquals($expectedSql, $builder->toSql());
    }

    public function testUnionWithJoin(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users');
        $builder->union($this->getBuilder()->select('*')->from('dogs')->join('breeds', function ($join) {
            $join->on('dogs.breed_id', '=', 'breeds.id')
                ->where('breeds.is_native', '=', 1);
        }));
        $this->assertSame('(select * from "users") union (select * from "dogs" inner join "breeds" on "dogs"."breed_id" = "breeds"."id" and "breeds"."is_native" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testMySqlUnionOrderBys(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1);
        $builder->union($this->getMySqlBuilder()->select('*')->from('users')->where('id', '=', 2));
        $builder->orderBy('id', 'desc');
        $this->assertSame('(select * from `users` where `id` = ?) union (select * from `users` where `id` = ?) order by `id` desc', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testMySqlUnionLimitsAndOffsets(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users');
        $builder->union($this->getMySqlBuilder()->select('*')->from('dogs'));
        $builder->offset(5)->limit(10);
        $this->assertSame('(select * from `users`) union (select * from `dogs`) limit 10 offset 5', $builder->toSql());
    }

    public function testUnionAggregate(): void
    {
        $expected = 'select count(*) as `aggregate` from ((select * from `posts`) union (select * from `videos`)) as `temp_table`';
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('select')->with($expected, [], true, []);
        $builder->getProcessor()->expects('processSelect');
        $builder->from('posts')->union($this->getMySqlBuilder()->from('videos'))->count();

        $expected = 'select count(*) as `aggregate` from ((select `id` from `posts`) union (select `id` from `videos`)) as `temp_table`';
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('select')->with($expected, [], true, []);
        $builder->getProcessor()->expects('processSelect');
        $builder->from('posts')->select('id')->union($this->getMySqlBuilder()->from('videos')->select('id'))->count();

        $expected = 'select count(*) as "aggregate" from ((select * from "posts") union (select * from "videos")) as "temp_table"';
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('select')->with($expected, [], true, []);
        $builder->getProcessor()->expects('processSelect');
        $builder->from('posts')->union($this->getPostgresBuilder()->from('videos'))->count();

        $expected = 'select count(*) as "aggregate" from (select * from (select * from "posts") union select * from (select * from "videos")) as "temp_table"';
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('select')->with($expected, [], true, []);
        $builder->getProcessor()->expects('processSelect');
        $builder->from('posts')->union($this->getSQLiteBuilder()->from('videos'))->count();
    }

    public function testFailedUnionCompilationRestoresTheAggregateAndBothProjections(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('create table posts (id integer primary key, title text)');
        $connection->table('posts')->insert(['id' => 1, 'title' => 'first']);
        $member = $connection->table('posts')->forceIndex('bad-name');
        $query = $connection->table('posts')->unionAll($member);
        $query->aggregate = ['function' => 'count', 'columns' => ['*']];

        try {
            $query->toSql();
            $this->fail('Expected the invalid index hint to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Index name contains invalid characters.', $exception->getMessage());
        }

        $this->assertNull($query->columns);
        $this->assertSame(['id' => 1], (array) $member->forceIndex('primary')->get(['id'])->first());
        $this->assertSame(2, $query->get()->first()->aggregate);
    }

    public function testHavingAggregate(): void
    {
        $expected = 'select count(*) as `aggregate` from (select (select `count(*)` from `videos` where `posts`.`id` = `videos`.`post_id`) as `videos_count` from `posts` having `videos_count` > ?) as `temp_table`';
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('select')->with($expected, [0 => 1], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function (Builder $builder, array $results): array {
            return $results;
        });

        $builder->from('posts')->selectSub(function (Builder $query): void {
            $query->from('videos')->select('count(*)')->whereColumn('posts.id', '=', 'videos.post_id');
        }, 'videos_count')->having('videos_count', '>', 1);
        $builder->count();

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween('id', LazyCollection::make([1, 2]));
        $this->assertSame('select * from "users" having "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testSubSelectWhereIns(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereIn('id', function ($q) {
            $q->select('id')->from('users')->where('age', '>', 25)->limit(3);
        });
        $this->assertSame('select * from "users" where "id" in (select "id" from "users" where "age" > ? limit 3)', $builder->toSql());
        $this->assertEquals([25], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotIn('id', function ($q) {
            $q->select('id')->from('users')->where('age', '>', 25)->limit(3);
        });
        $this->assertSame('select * from "users" where "id" not in (select "id" from "users" where "age" > ? limit 3)', $builder->toSql());
        $this->assertEquals([25], $builder->getBindings());
    }

    public function testBasicWhereNulls(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNull('id');
        $this->assertSame('select * from "users" where "id" is null', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNull('id');
        $this->assertSame('select * from "users" where "id" = ? or "id" is null', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testBasicWhereNullExpressionsMysql(): void
    {
        $builder = $this->getMysqlBuilder();
        $builder->select('*')->from('users')->whereNull(new Raw('id'));
        $this->assertSame('select * from `users` where id is null', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getMysqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNull(new Raw('id'));
        $this->assertSame('select * from `users` where `id` = ? or id is null', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testJsonWhereNullMysql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNull('items->id');
        $this->assertSame('select * from `users` where (json_extract(`items`, \'$."id"\') is null OR json_type(json_extract(`items`, \'$."id"\')) = json_type(\'null\'))', $builder->toSql());
    }

    public function testJsonWhereNotNullMysql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNotNull('items->id');
        $this->assertSame('select * from `users` where (json_extract(`items`, \'$."id"\') is not null AND json_type(json_extract(`items`, \'$."id"\')) != json_type(\'null\'))', $builder->toSql());
    }

    public function testJsonWhereNullExpressionMysql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNull(new Raw('items->id'));
        $this->assertSame('select * from `users` where (json_extract(`items`, \'$."id"\') is null OR json_type(json_extract(`items`, \'$."id"\')) = json_type(\'null\'))', $builder->toSql());
    }

    public function testJsonWhereNotNullExpressionMysql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereNotNull(new Raw('items->id'));
        $this->assertSame('select * from `users` where (json_extract(`items`, \'$."id"\') is not null AND json_type(json_extract(`items`, \'$."id"\')) != json_type(\'null\'))', $builder->toSql());
    }

    public function testArrayWhereNulls(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNull(['id', 'expires_at']);
        $this->assertSame('select * from "users" where "id" is null and "expires_at" is null', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereNull(['id', 'expires_at']);
        $this->assertSame('select * from "users" where "id" = ? or "id" is null or "expires_at" is null', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testBasicWhereNotNulls(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotNull('id');
        $this->assertSame('select * from "users" where "id" is not null', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '>', 1)->orWhereNotNull('id');
        $this->assertSame('select * from "users" where "id" > ? or "id" is not null', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testArrayWhereNotNulls(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNotNull(['id', 'expires_at']);
        $this->assertSame('select * from "users" where "id" is not null and "expires_at" is not null', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', '>', 1)->orWhereNotNull(['id', 'expires_at']);
        $this->assertSame('select * from "users" where "id" > ? or "id" is not null or "expires_at" is not null', $builder->toSql());
        $this->assertEquals([0 => 1], $builder->getBindings());
    }

    public function testGroupBys(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('email');
        $this->assertSame('select * from "users" group by "email"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('id', 'email');
        $this->assertSame('select * from "users" group by "id", "email"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy(['id', 'email']);
        $this->assertSame('select * from "users" group by "id", "email"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy(new Raw('DATE(created_at)'));
        $this->assertSame('select * from "users" group by DATE(created_at)', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupByRaw('DATE(created_at), ? DESC', ['foo']);
        $this->assertSame('select * from "users" group by DATE(created_at), ? DESC', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->havingRaw('?', ['havingRawBinding'])->groupByRaw('?', ['groupByRawBinding'])->whereRaw('?', ['whereRawBinding']);
        $this->assertEquals(['whereRawBinding', 'groupByRawBinding', 'havingRawBinding'], $builder->getBindings());
    }

    public function testOrderBys(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('email')->orderBy('age', 'desc');
        $this->assertSame('select * from "users" order by "email" asc, "age" desc', $builder->toSql());

        $builder->orders = null;
        $this->assertSame('select * from "users"', $builder->toSql());

        $builder->orders = [];
        $this->assertSame('select * from "users"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('email')->orderByRaw('"age" ? desc', ['foo']);
        $this->assertSame('select * from "users" order by "email" asc, "age" ? desc', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderByDesc('name');
        $this->assertSame('select * from "users" order by "name" desc', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('email', SortDirection::Descending);
        $this->assertSame('select * from "users" order by "email" desc', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('public', 1)
            ->unionAll($this->getBuilder()->select('*')->from('videos')->where('public', 1))
            ->orderByRaw('field(category, ?, ?) asc', ['news', 'opinion']);
        $this->assertSame('(select * from "posts" where "public" = ?) union all (select * from "videos" where "public" = ?) order by field(category, ?, ?) asc', $builder->toSql());
        $this->assertEquals([1, 1, 'news', 'opinion'], $builder->getBindings());
    }

    public function testLatest(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->latest();
        $this->assertSame('select * from "users" order by "created_at" desc', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->latest()->limit(1);
        $this->assertSame('select * from "users" order by "created_at" desc limit 1', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->latest('updated_at');
        $this->assertSame('select * from "users" order by "updated_at" desc', $builder->toSql());
    }

    public function testOldest(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->oldest();
        $this->assertSame('select * from "users" order by "created_at" asc', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->oldest()->limit(1);
        $this->assertSame('select * from "users" order by "created_at" asc limit 1', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->oldest('updated_at');
        $this->assertSame('select * from "users" order by "updated_at" asc', $builder->toSql());
    }

    public function testInRandomOrderMySql(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inRandomOrder();
        $this->assertSame('select * from "users" order by RANDOM()', $builder->toSql());
    }

    public function testInRandomOrderMySqlGrammarWithoutSeed(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->inRandomOrder();
        $this->assertSame('select * from `users` order by RAND()', $builder->toSql());
    }

    public function testInRandomOrderMySqlGrammarWithSeed(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->inRandomOrder(123);
        $this->assertSame('select * from `users` order by RAND(123)', $builder->toSql());
    }

    public function testInRandomOrderPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->inRandomOrder();
        $this->assertSame('select * from "users" order by RANDOM()', $builder->toSql());
    }

    public function testInOrderOf(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', ['active', 'pending', 'inactive']);

        $this->assertSame('select * from "users" order by case when "status" = ? then 0 when "status" = ? then 1 when "status" = ? then 2 else 3 end', $builder->toSql());
        $this->assertSame(['active', 'pending', 'inactive'], $builder->getBindings());
    }

    public function testInOrderOfWithExistingOrders(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', ['active', 'pending'])->orderBy('name');
        $this->assertSame('select * from "users" order by case when "status" = ? then 0 when "status" = ? then 1 else 2 end, "name" asc', $builder->toSql());
        $this->assertEquals(['active', 'pending'], $builder->getBindings());
    }

    public function testInOrderOfWithEmptyValues(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', []);

        $this->assertSame('select * from "users"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testInOrderOfWithSingleValue(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', ['active']);
        $this->assertSame('select * from "users" order by case when "status" = ? then 0 else 1 end', $builder->toSql());
        $this->assertEquals(['active'], $builder->getBindings());
    }

    public function testInOrderOfMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', ['active', 'pending']);
        $this->assertSame('select * from `users` order by case when `status` = ? then 0 when `status` = ? then 1 else 2 end', $builder->toSql());
        $this->assertEquals(['active', 'pending'], $builder->getBindings());
    }

    public function testInOrderOfPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', ['active', 'pending']);
        $this->assertSame('select * from "users" order by case when "status" = ? then 0 when "status" = ? then 1 else 2 end', $builder->toSql());
        $this->assertEquals(['active', 'pending'], $builder->getBindings());
    }

    public function testInOrderOfWithIntegerValues(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('id', [5, 2, 8]);
        $this->assertSame('select * from "users" order by case when "id" = ? then 0 when "id" = ? then 1 when "id" = ? then 2 else 3 end', $builder->toSql());
        $this->assertEquals([5, 2, 8], $builder->getBindings());
    }

    public function testInOrderOfWithWhereClause(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('active', true)->inOrderOf('status', ['pending', 'approved']);
        $this->assertSame('select * from "users" where "active" = ? order by case when "status" = ? then 0 when "status" = ? then 1 else 2 end', $builder->toSql());
        $this->assertEquals([true, 'pending', 'approved'], $builder->getBindings());
    }

    public function testInOrderOfWithBackedEnumValues(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', [StringStatus::Pending, StringStatus::Done, StringStatus::Draft]);
        $this->assertSame('select * from "users" order by case when "status" = ? then 0 when "status" = ? then 1 when "status" = ? then 2 else 3 end', $builder->toSql());
        $this->assertEquals(['pending', 'done', 'draft'], $builder->getBindings());
    }

    public function testInOrderOfWithIntegerBackedEnumValues(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', [IntegerStatus::Done, IntegerStatus::Pending]);
        $this->assertSame('select * from "users" order by case when "status" = ? then 0 when "status" = ? then 1 else 2 end', $builder->toSql());
        $this->assertEquals([2, 1], $builder->getBindings());
    }

    public function testInOrderOfAcceptsArrayableValuesAndPreservesDuplicates(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->inOrderOf('status', collect(['active', 'active', 'pending']));

        $this->assertSame('select * from "users" order by case when "status" = ? then 0 when "status" = ? then 1 when "status" = ? then 2 else 3 end', $builder->toSql());
        $this->assertSame(['active', 'active', 'pending'], $builder->getBindings());
    }

    public function testInOrderOfAppliesToUnionOrders(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('public', 1)
            ->unionAll($this->getBuilder()->select('*')->from('videos')->where('public', 1))
            ->inOrderOf('category', ['news', 'opinion']);

        $this->assertSame('(select * from "posts" where "public" = ?) union all (select * from "videos" where "public" = ?) order by case when "category" = ? then 0 when "category" = ? then 1 else 2 end', $builder->toSql());
        $this->assertSame([1, 1, 'news', 'opinion'], $builder->getBindings());
    }

    public function testReorder(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('name');
        $this->assertSame('select * from "users" order by "name" asc', $builder->toSql());
        $builder->reorder();
        $this->assertSame('select * from "users"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('name');
        $this->assertSame('select * from "users" order by "name" asc', $builder->toSql());
        $builder->reorder('email', 'desc');
        $this->assertSame('select * from "users" order by "email" desc', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('name');
        $this->assertSame('select * from "users" order by "name" asc', $builder->toSql());
        $builder->reorder('email', SortDirection::Descending);
        $this->assertSame('select * from "users" order by "email" desc', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('first');
        $builder->union($this->getBuilder()->select('*')->from('second'));
        $builder->orderBy('name');
        $this->assertSame('(select * from "first") union (select * from "second") order by "name" asc', $builder->toSql());
        $builder->reorder();
        $this->assertSame('(select * from "first") union (select * from "second")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderByRaw('?', [true]);
        $this->assertEquals([true], $builder->getBindings());
        $builder->reorder();
        $this->assertSame([], $builder->getBindings());
    }

    public function testOrderBySubQueries(): void
    {
        $expected = 'select * from "users" order by (select "created_at" from "logins" where "user_id" = "users"."id" limit 1)';
        $subQuery = function ($query) {
            return $query->select('created_at')->from('logins')->whereColumn('user_id', 'users.id')->limit(1);
        };

        $builder = $this->getBuilder()->select('*')->from('users')->orderBy($subQuery);
        $this->assertSame("{$expected} asc", $builder->toSql());

        $builder = $this->getBuilder()->select('*')->from('users')->orderBy($subQuery, 'desc');
        $this->assertSame("{$expected} desc", $builder->toSql());

        $builder = $this->getBuilder()->select('*')->from('users')->orderBy($subQuery, SortDirection::Descending);
        $this->assertSame("{$expected} desc", $builder->toSql());

        $builder = $this->getBuilder()->select('*')->from('users')->orderByDesc($subQuery);
        $this->assertSame("{$expected} desc", $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('posts')->where('public', 1)
            ->unionAll($this->getBuilder()->select('*')->from('videos')->where('public', 1))
            ->orderBy($this->getBuilder()->selectRaw('field(category, ?, ?)', ['news', 'opinion']));
        $this->assertSame('(select * from "posts" where "public" = ?) union all (select * from "videos" where "public" = ?) order by (select field(category, ?, ?)) asc', $builder->toSql());
        $this->assertEquals([1, 1, 'news', 'opinion'], $builder->getBindings());
    }

    public function testOrderByInvalidDirectionParam(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Order direction must be a SortDirection, "asc" or "desc".');

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderBy('age', 'asec');
    }

    #[TestWith(['and', 'and'])]
    #[TestWith(['or', 'or'])]
    #[TestWith(['and not', 'and not'])]
    #[TestWith(['or not', 'or not'])]
    #[TestWith(['OR NOT', 'or not'])]
    public function testClauseBooleansCompileInLowerCase(string $boolean, string $compiled): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')
            ->where('id', '=', 1)
            ->where('name', '=', 'foo', $boolean)
            ->having('age', '>', 1)
            ->having('votes', '>', 2, $boolean);

        $this->assertSame(
            "select * from \"users\" where \"id\" = ? {$compiled} \"name\" = ? having \"age\" > ? {$compiled} \"votes\" > ?",
            $builder->toSql(),
        );
    }

    #[DataProvider('clausesWithAnInvalidBoolean')]
    public function testInvalidClauseBooleanIsRejected(Closure $compile): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Clause boolean must be "and", "or", "and not", or "or not".');

        $compile($this->getPostgresBuilder()->from('users'), 'or 1 = 1 or');
    }

    /**
     * Provide the clauses a boolean is compiled into.
     *
     * @return array<string, array{Closure(Builder, string): mixed}>
     */
    public static function clausesWithAnInvalidBoolean(): array
    {
        return [
            'where' => [static fn (Builder $query, string $boolean) => $query->where('id', '=', 1, $boolean)->toSql()],
            'having' => [static fn (Builder $query, string $boolean) => $query->having('id', '>', 1, $boolean)->toSql()],
            'join' => [static fn (Builder $query, string $boolean) => $query->join(
                'orders',
                static fn (JoinClause $join) => $join->on('users.id', '=', 'orders.user_id', $boolean),
            )->toSql()],
            'update from a join' => [static fn (Builder $query, string $boolean) => $query->join(
                'orders',
                static fn (JoinClause $join) => $join->on('users.id', '=', 'orders.user_id', $boolean),
            )->updateFrom(['name' => 'foo'])],
        ];
    }

    public function testHavings(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->having('email', '>', 1);
        $this->assertSame('select * from "users" having "email" > ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')
            ->orHaving('email', '=', 'test@example.com')
            ->orHaving('email', '=', 'test2@example.com');
        $this->assertSame('select * from "users" having "email" = ? or "email" = ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('email')->having('email', '>', 1);
        $this->assertSame('select * from "users" group by "email" having "email" > ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('email as foo_email')->from('users')->having('foo_email', '>', 1);
        $this->assertSame('select "email" as "foo_email" from "users" having "foo_email" > ?', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select(['category', new Raw('count(*) as "total"')])->from('item')->where('department', '=', 'popular')->groupBy('category')->having('total', '>', new Raw('3'));
        $this->assertSame('select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" > 3', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select(['category', new Raw('count(*) as "total"')])->from('item')->where('department', '=', 'popular')->groupBy('category')->having('total', '>', 3);
        $this->assertSame('select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" > ?', $builder->toSql());
    }

    public function testNestedHavings(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->having('email', '=', 'foo')->having(function (Builder $q): void {
        })->orHaving(function (Builder $q): void {
            $q->having('name', '=', 'bar')->having('age', '=', 25);
        });
        $this->assertSame('select * from "users" having "email" = ? or ("name" = ? and "age" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'foo', 1 => 'bar', 2 => 25], $builder->getBindings());
    }

    public function testNestedHavingBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->having('email', '=', 'foo')->having(function ($q) {
            $q->selectRaw('?', ['ignore'])->having('name', '=', 'bar');
        });
        $this->assertEquals([0 => 'foo', 1 => 'bar'], $builder->getBindings());
    }

    public function testHavingBetweens(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween('id', [1, 2, 3]);
        $this->assertSame('select * from "users" having "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween('id', [[1, 2], [3, 4]]);
        $this->assertSame('select * from "users" having "id" between ? and ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween('id', [new Raw(1), 2, 3]);
        $this->assertSame('select * from "users" having "id" between 1 and ?', $builder->toSql());
        $this->assertSame([2], $builder->getBindings());

        $start = now()->startOfDay();

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween(
            'created_at',
            new DatePeriod($start, new DateInterval('P1D'), $start->addDays(5))
        );
        $this->assertSame('select * from "users" having "created_at" between ? and ?', $builder->toSql());
        $this->assertEquals([$start, $start->addDays(5)], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween(
            'created_at',
            new DatePeriod($start, new DateInterval('P1D'), 5)
        );
        $this->assertSame('select * from "users" having "created_at" between ? and ?', $builder->toSql());
        $this->assertEquals([$start, $start->addDays(5)], $builder->getBindings());
    }

    public function testHavingNull(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingNull('email');
        $this->assertSame('select * from "users" having "email" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')
            ->havingNull('email')
            ->havingNull('phone');
        $this->assertSame('select * from "users" having "email" is null and "phone" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')
            ->orHavingNull('email')
            ->orHavingNull('phone');
        $this->assertSame('select * from "users" having "email" is null or "phone" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('email')->havingNull('email');
        $this->assertSame('select * from "users" group by "email" having "email" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('email as foo_email')->from('users')->havingNull('foo_email');
        $this->assertSame('select "email" as "foo_email" from "users" having "foo_email" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select(['category', new Raw('count(*) as "total"')])->from('item')->where('department', '=', 'popular')->groupBy('category')->havingNull('total');
        $this->assertSame('select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select(['category', new Raw('count(*) as "total"')])->from('item')->where('department', '=', 'popular')->groupBy('category')->havingNull('total');
        $this->assertSame('select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" is null', $builder->toSql());
    }

    public function testHavingNotNull(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingNotNull('email');
        $this->assertSame('select * from "users" having "email" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')
            ->havingNotNull('email')
            ->havingNotNull('phone');
        $this->assertSame('select * from "users" having "email" is not null and "phone" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')
            ->orHavingNotNull('email')
            ->orHavingNotNull('phone');
        $this->assertSame('select * from "users" having "email" is not null or "phone" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('email')->havingNotNull('email');
        $this->assertSame('select * from "users" group by "email" having "email" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('email as foo_email')->from('users')->havingNotNull('foo_email');
        $this->assertSame('select "email" as "foo_email" from "users" having "foo_email" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select(['category', new Raw('count(*) as "total"')])->from('item')->where('department', '=', 'popular')->groupBy('category')->havingNotNull('total');
        $this->assertSame('select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select(['category', new Raw('count(*) as "total"')])->from('item')->where('department', '=', 'popular')->groupBy('category')->havingNotNull('total');
        $this->assertSame('select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" is not null', $builder->toSql());
    }

    public function testHavingExpression(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->having(
            new class implements ConditionExpression {
                public function getValue(BaseGrammar $grammar): string|int|float
                {
                    return '1 = 1';
                }
            }
        );
        $this->assertSame('select * from "users" having 1 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testHavingShortcut(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->having('email', 1)->orHaving('email', 2);
        $this->assertSame('select * from "users" having "email" = ? or "email" = ?', $builder->toSql());
    }

    public function testHavingFollowedBySelectGet(): void
    {
        $builder = $this->getBuilder();
        $query = 'select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" > ?';
        $builder->getConnection()->expects('select')->with($query, ['popular', 3], true, [])->returns([['category' => 'rock', 'total' => 5]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function (Builder $builder, array $results): array {
            return $results;
        });
        $builder->from('item');
        $result = $builder->select(['category', new Raw('count(*) as "total"')])->where('department', '=', 'popular')->groupBy('category')->having('total', '>', 3)->get();
        $this->assertEquals([['category' => 'rock', 'total' => 5]], $result->all());

        // Using \Raw value
        $builder = $this->getBuilder();
        $query = 'select "category", count(*) as "total" from "item" where "department" = ? group by "category" having "total" > 3';
        $builder->getConnection()->expects('select')->with($query, ['popular'], true, [])->returns([['category' => 'rock', 'total' => 5]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function (Builder $builder, array $results): array {
            return $results;
        });
        $builder->from('item');
        $result = $builder->select(['category', new Raw('count(*) as "total"')])->where('department', '=', 'popular')->groupBy('category')->having('total', '>', new Raw('3'))->get();
        $this->assertEquals([['category' => 'rock', 'total' => 5]], $result->all());
    }

    public function testRawHavings(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingRaw('user_foo < user_bar');
        $this->assertSame('select * from "users" having user_foo < user_bar', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->having('baz', '=', 1)->orHavingRaw('user_foo < user_bar');
        $this->assertSame('select * from "users" having "baz" = ? or user_foo < user_bar', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->havingBetween('last_login_date', ['2018-11-16', '2018-12-16'])->orHavingRaw('user_foo < user_bar');
        $this->assertSame('select * from "users" having "last_login_date" between ? and ? or user_foo < user_bar', $builder->toSql());
    }

    public function testLimitsAndOffsets(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->offset(5)->limit(10);
        $this->assertSame('select * from "users" limit 10 offset 5', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->limit(null);
        $this->assertSame('select * from "users"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->limit(0);
        $this->assertSame('select * from "users" limit 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->offset(5)->limit(10);
        $this->assertSame('select * from "users" limit 10 offset 5', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->offset(0)->limit(0);
        $this->assertSame('select * from "users" limit 0 offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->offset(-5)->limit(-10);
        $this->assertSame('select * from "users" offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->offset(null)->limit(null);
        $this->assertSame('select * from "users" offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->offset(5)->limit(null);
        $this->assertSame('select * from "users" offset 5', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->take(10)->skip(5)->take(null)->skip(null);
        $this->assertSame('select * from "users" offset 0', $builder->toSql());
    }

    #[DataProvider('offsetSelectGrammars')]
    public function testOffsetOnlySelectsAndUnionPagination(string $driver, string $unbounded, string $quote, string $wrapper): void
    {
        $make = fn (): Builder => match ($driver) {
            'mysql' => $this->getMySqlBuilder(),
            'mariadb' => $this->getMariaDbBuilder(),
            default => $this->getSQLiteBuilder(),
        };
        $users = $quote . 'users' . $quote;
        $archives = $quote . 'archives' . $quote;

        $this->assertSame("select * from {$users} limit {$unbounded} offset 3", $make()->from('users')->offset(3)->toSql());
        $this->assertSame("select * from {$users} limit {$unbounded} offset 0", $make()->from('users')->offset(0)->toSql());

        $query = $make()->from('users')->offset(3)->union($make()->from('archives'))->limit(5)->offset(2);
        $this->assertSame("{$wrapper}(select * from {$users} limit {$unbounded} offset 3) union {$wrapper}(select * from {$archives}) limit 5 offset 2", $query->toSql());

        $query = $make()->from('users')->limit(5)->offset(3)->union($make()->from('archives'))->offset(2);
        $this->assertSame("{$wrapper}(select * from {$users} limit 5 offset 3) union {$wrapper}(select * from {$archives}) limit {$unbounded} offset 2", $query->toSql());
    }

    /**
     * Provide grammars that require a limit before an offset.
     */
    public static function offsetSelectGrammars(): array
    {
        return [
            ['mysql', '18446744073709551615', '`', ''],
            ['mariadb', '18446744073709551615', '`', ''],
            ['sqlite', '-1', '"', 'select * from '],
        ];
    }

    #[DataProvider('unsupportedWriteConstraints')]
    public function testUnsupportedWriteConstraintsFailBeforeExecuting(string $driver, string $operation, ?int $limit, int $offset, bool $join, string $message): void
    {
        $builder = match ($driver) {
            'mysql' => $this->getMySqlBuilder(),
            'mariadb' => $this->getMariaDbBuilder(),
            default => $this->getPostgresBuilder(),
        };
        $builder->getConnection()->expects('update')->never();
        $builder->getConnection()->expects('delete')->never();
        $builder->from('users')->limit($limit)->offset($offset);

        if ($join) {
            $builder->join('contacts', 'users.id', '=', 'contacts.user_id');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        match ($operation) {
            'delete' => $builder->delete(),
            'updateFrom' => $builder->updateFrom(['active' => false]),
            default => $builder->update(['active' => false]),
        };
    }

    /**
     * Provide write constraints that cannot be represented by the selected SQL form.
     */
    public static function unsupportedWriteConstraints(): array
    {
        return [
            ['mysql', 'update', 5, 10, false, 'does not support offsets'],
            ['mysql', 'delete', null, 10, false, 'does not support offsets'],
            ['mariadb', 'update', null, 10, true, 'does not support offsets'],
            ['mariadb', 'delete', 5, 10, true, 'does not support offsets'],
            ['mysql', 'update', 5, 0, true, 'does not support limits in joined update'],
            ['mysql', 'update', 0, 0, true, 'does not support limits in joined update'],
            ['mariadb', 'update', 5, 0, true, 'does not support limits in joined update'],
            ['postgres', 'updateFrom', 5, 0, true, 'does not support limits or offsets'],
            ['postgres', 'updateFrom', 0, 0, false, 'does not support limits or offsets'],
            ['postgres', 'updateFrom', null, 10, true, 'does not support limits or offsets'],
        ];
    }

    #[DataProvider('offsetOnlyWrites')]
    public function testOffsetOnlyWritesUseRowIdentifiers(string $driver, string $operation, string $sql): void
    {
        $builder = $driver === 'sqlite' ? $this->getSQLiteBuilder() : $this->getPostgresBuilder();
        $builder->getConnection()->expects($operation)->with($sql, $operation === 'update' ? [false] : [])->returns(3);
        $builder->selectRaw('? as display_value', ['original'])->from('users')->orderBy('id')->offset(2);
        $originalSelect = $builder->toSql();

        $this->assertSame(3, $operation === 'update' ? $builder->update(['active' => false]) : $builder->delete());
        $this->assertSame($originalSelect, $builder->toSql());
        $this->assertSame(['original'], $builder->getBindings());
    }

    /**
     * Provide offset-only writes using each driver's row identifiers.
     */
    public static function offsetOnlyWrites(): array
    {
        return [
            ['sqlite', 'update', 'update "users" set "active" = ? where "rowid" in (select "users"."rowid" from "users" order by "id" asc limit -1 offset 2)'],
            ['sqlite', 'delete', 'delete from "users" where "rowid" in (select "users"."rowid" from "users" order by "id" asc limit -1 offset 2)'],
            ['postgres', 'update', 'update "users" set "active" = ? where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" order by "id" asc offset 2)'],
            ['postgres', 'delete', 'delete from "users" where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" order by "id" asc offset 2)'],
        ];
    }

    public function testForPage(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPage(2, 15);
        $this->assertSame('select * from "users" limit 15 offset 15', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPage(0, 15);
        $this->assertSame('select * from "users" limit 15 offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPage(-2, 15);
        $this->assertSame('select * from "users" limit 15 offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPage(2, 0);
        $this->assertSame('select * from "users" limit 0 offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPage(0, 0);
        $this->assertSame('select * from "users" limit 0 offset 0', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPage(-2, 0);
        $this->assertSame('select * from "users" limit 0 offset 0', $builder->toSql());
    }

    public function testForPageBeforeId(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPageBeforeId(15, null);
        $this->assertSame('select * from "users" where "id" is not null order by "id" desc limit 15', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPageBeforeId(15, 0);
        $this->assertSame('select * from "users" where "id" < ? order by "id" desc limit 15', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPageBeforeId(15, '019abc');
        $this->assertSame('select * from "users" where "id" < ? order by "id" desc limit 15', $builder->toSql());
        $this->assertSame(['019abc'], $builder->getBindings());
    }

    public function testForPageAfterId(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPageAfterId(15, null);
        $this->assertSame('select * from "users" where "id" is not null order by "id" asc limit 15', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPageAfterId(15, 0);
        $this->assertSame('select * from "users" where "id" > ? order by "id" asc limit 15', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->forPageAfterId(15, '019abc');
        $this->assertSame('select * from "users" where "id" > ? order by "id" asc limit 15', $builder->toSql());
        $this->assertSame(['019abc'], $builder->getBindings());
    }

    public function testIdPagingRemovesOnlyTheReplacedOrdersBindings(): void
    {
        $builder = $this->getBuilder()->from('users')
            ->orderByRaw('score + ?', [9])
            ->inOrderOf('id', [5, 2])
            ->inOrderOf('status', ['active', 'pending'])
            ->orderBy($this->getBuilder()->select('rank')->from('ranks')->where('team', 7)->limit(1))
            ->orderByRaw('age + ?', [8]);

        $builder->forPageAfterId(15, 1);

        $this->assertSame(
            'select * from "users" where "id" > ? order by score + ?, case when "status" = ? then 0 when "status" = ? then 1 else 2 end, (select "rank" from "ranks" where "team" = ? limit 1) asc, age + ?, "id" asc limit 15',
            $builder->toSql()
        );
        $this->assertSame([1, 9, 'active', 'pending', 7, 8], $builder->getBindings());

        $builder->setBindings([11, 'new', 'old', 17, 18], 'order')->forPageBeforeId(15, 'z', 'status');

        $this->assertSame(
            'select * from "users" where "id" > ? and "status" < ? order by score + ?, (select "rank" from "ranks" where "team" = ? limit 1) asc, age + ?, "id" asc, "status" desc limit 15',
            $builder->toSql()
        );
        $this->assertSame([1, 'z', 11, 17, 18], $builder->getBindings());
    }

    public function testGetCountForPaginationWithBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->selectSub(function ($q) {
            $q->select('body')->from('posts')->where('id', 4);
        }, 'post');

        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination();
        $this->assertEquals(1, $count);
        $this->assertEquals([4], $builder->getBindings());
    }

    public function testGetCountForPaginationWithColumnAliases(): void
    {
        $builder = $this->getBuilder();
        $columns = ['body as post_body', 'teaser', 'posts.created as published'];
        $builder->from('posts')->select($columns);

        $builder->getConnection()->expects('select')->with('select count("body", "teaser", "posts"."created") as "aggregate" from "posts"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination($columns);
        $this->assertEquals(1, $count);
    }

    public function testGetCountForPaginationWithUnion(): void
    {
        $builder = $this->getBuilder();
        $builder->from('posts')->select('id')->union($this->getBuilder()->from('videos')->select('id'));

        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from ((select "id" from "posts") union (select "id" from "videos")) as "temp_table"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination();
        $this->assertEquals(1, $count);
    }

    public function testGetCountForPaginationWithUnionOrders(): void
    {
        $builder = $this->getBuilder();
        $builder->from('posts')->select('id')->union($this->getBuilder()->from('videos')->select('id'))->latest();

        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from ((select "id" from "posts") union (select "id" from "videos")) as "temp_table"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination();
        $this->assertEquals(1, $count);
    }

    public function testGetCountForPaginationWithUnionLimitAndOffset(): void
    {
        $builder = $this->getBuilder();
        $builder->from('posts')->select('id')->union($this->getBuilder()->from('videos')->select('id'))->limit(15)->offset(1);

        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from ((select "id" from "posts") union (select "id" from "videos")) as "temp_table"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination();
        $this->assertEquals(1, $count);
    }

    public function testGetCountForPaginationWithGroupedUnionLimitAndOffset(): void
    {
        $builder = $this->getBuilder();
        $builder->from('posts')->select('category')->groupBy('category')->unionAll($this->getBuilder()->from('videos')->select('category'))->limit(15)->offset(1);

        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from ((select "category" from "posts" group by "category") union all (select "category" from "videos")) as "aggregate_table"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination();
        $this->assertEquals(1, $count);
    }

    public function testGetCountForPaginationWithGroupedUnionOrders(): void
    {
        $builder = $this->getBuilder();
        $builder->from('posts')->select('category')->groupBy('category')->unionAll($this->getBuilder()->from('videos')->select('category'))->orderBy('category')->orderByRaw('field(category, ?)', ['news']);

        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from ((select "category" from "posts" group by "category") union all (select "category" from "videos")) as "aggregate_table"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $count = $builder->getCountForPagination();
        $this->assertEquals(1, $count);
        $this->assertSame(['news'], $builder->getRawBindings()['unionOrder']);
    }

    public function testGroupLimitCompilationWithAndWithoutOffset(): void
    {
        $builder = $this->getSQLiteBuilder()
            ->select('id')
            ->from('posts')
            ->where('active', true)
            ->orderByDesc('created_at')
            ->groupLimit(2, 'user_id');

        $this->assertSame(
            'select * from (select "id", row_number() over (partition by "user_id" order by "created_at" desc) as "hypervel_row" from "posts" where "active" = ?) as "hypervel_table" where "hypervel_row" <= 2 order by "hypervel_row"',
            $builder->toSql()
        );
        $this->assertSame([true], $builder->getBindings());

        $offsetBuilder = $this->getSQLiteBuilder()
            ->select('id')
            ->from('posts')
            ->where('active', true)
            ->orderByDesc('created_at')
            ->offset(3)
            ->groupLimit(2, 'user_id');

        $sql = $offsetBuilder->toSql();
        $this->assertSame(
            'select * from (select "id", row_number() over (partition by "user_id" order by "created_at" desc) as "hypervel_row" from "posts" where "active" = ?) as "hypervel_table" where "hypervel_row" <= 5 and "hypervel_row" > 3 order by "hypervel_row"',
            $sql
        );
        $this->assertSame($sql, $offsetBuilder->toSql());
        $this->assertSame(3, $offsetBuilder->offset);
        $this->assertSame(['id'], $offsetBuilder->columns);
        $this->assertSame([true], $offsetBuilder->getBindings());

        $implicitColumns = $this->getSQLiteBuilder()->from('posts')->groupLimit(1, 'user_id');
        $implicitColumns->toSql();
        $this->assertNull($implicitColumns->columns);
        $implicitColumns->getConnection()->expects('select')->with(
            'select * from (select "id", row_number() over (partition by "user_id") as "hypervel_row" from "posts") as "hypervel_table" where "hypervel_row" <= 1 order by "hypervel_row"',
            [],
            true,
            []
        )->returns([]);
        $implicitColumns->getProcessor()->expects('processSelect')->returns([]);
        $implicitColumns->get(['id']);
    }

    #[DataProvider('groupLimitEmbeddingCases')]
    public function testGroupLimitBindingsStayInSqlOrderWhenEmbedded(string $driver, string $attachment): void
    {
        $inner = $driver === 'sqlite' ? $this->getSQLiteBuilder() : $this->getMySqlBuilder();

        $inner->select('id')->from('posts')->where('enabled', true)
            ->orderByRaw('case when status = ? then 0 else 1 end', ['priority'])
            ->offset(1)->groupLimit(2, 'user_id');
        $rawBindings = $inner->getRawBindings();
        $orders = $inner->orders;
        $innerBindings = ['priority', true];
        $outer = $inner->newQuery()->select('id')->from('users')->where('id', '>', 2);
        $expectedBindings = [2, ...$innerBindings];

        switch ($attachment) {
            case 'exists':
                $outer->whereExists($inner);
                break;
            case 'scalar':
                // A group-limit SELECT includes its row number. A scalar subquery
                // explicitly selects one column and one row from that result.
                $scalar = $inner->newQuery()->fromSub($inner, 'ranked')->select('id')->limit(1);
                $outer->where('id', '=', $scalar);
                break;
            case 'union':
                $outer->selectRaw('0 as hypervel_row')->union($inner);
                break;
            case 'from':
                $outer->fromSub($inner, 'ranked');
                $expectedBindings = [...$innerBindings, 2];
                break;
            case 'merge':
                $outer = $inner->newQuery()->mergeBindings($inner);
                $outer->fromRaw('(' . $inner->toSql() . ') as ranked');
                $expectedBindings = $innerBindings;
                break;
        }

        $this->assertSame($expectedBindings, $outer->getBindings());
        $sql = $outer->toSql();
        $this->assertSame($sql, $outer->toSql());
        $this->assertSame($expectedBindings, $outer->getBindings());
        $this->assertSame($rawBindings, $inner->getRawBindings());
        $this->assertSame($orders, $inner->orders);
        $this->assertSame(1, $inner->offset);

        $this->assertStringContainsString('row_number() over (partition by ' . $inner->getGrammar()->wrap('user_id') . ' order by case when status = ? then 0 else 1 end)', $sql);
    }

    public static function groupLimitEmbeddingCases(): iterable
    {
        foreach (['sqlite', 'mysql'] as $driver) {
            foreach (['exists', 'scalar', 'union', 'from', 'merge'] as $attachment) {
                yield $driver . '-' . $attachment => [$driver, $attachment];
            }
        }
    }

    public function testGroupedPaginationAppliesTimeoutToTheOuterCountStatement(): void
    {
        $builder = $this->getMySqlBuilder()
            ->from('users')
            ->where('active', true)
            ->groupBy('team_id')
            ->having('score', '>', 10)
            ->timeout(5);

        $builder->getConnection()->expects('select')->with(
            'select /*+ MAX_EXECUTION_TIME(5000) */ count(*) as `aggregate` from (select * from `users` where `active` = ? group by `team_id` having `score` > ?) as `aggregate_table`',
            [true, 10],
            true,
            [],
        )->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });

        $this->assertSame(1, $builder->getCountForPagination());
        $this->assertSame(5, $builder->timeout);
        $this->assertSame(
            'select /*+ MAX_EXECUTION_TIME(5000) */ * from `users` where `active` = ? group by `team_id` having `score` > ?',
            $builder->toSql()
        );
    }

    public function testOuterTimeoutAcceptsUntimedSubqueriesExistsClausesAndUnionMembers(): void
    {
        $parsed = $this->getMySqlBuilder()->select('user_id')->from('memberships')->where('active', true);
        $exists = $this->getMySqlBuilder()->selectRaw('1')->from('flags')->whereColumn('flags.user_id', 'users.id');
        $union = $this->getMySqlBuilder()->from('archived_users')->where('status', 'enabled');

        $builder = $this->getMySqlBuilder()
            ->from('users')
            ->whereIn('id', $parsed)
            ->whereExists($exists)
            ->unionAll($union)
            ->timeout(6);

        $sql = $builder->toSql();

        $this->assertSame(
            '(select /*+ MAX_EXECUTION_TIME(6000) */ * from `users` where `id` in (select `user_id` from `memberships` where `active` = ?) and exists (select 1 from `flags` where `flags`.`user_id` = `users`.`id`)) union all (select * from `archived_users` where `status` = ?)',
            $sql
        );
        $this->assertSame([true, 'enabled'], $builder->getBindings());
        $this->assertSame(1, substr_count($sql, 'MAX_EXECUTION_TIME'));
    }

    public function testRetainedMySqlSubqueriesUseTheOuterStatementTimeoutAfterTheirOwnTimeoutChanges(): void
    {
        $this->assertRetainedSubqueriesUseOuterStatementTimeout(
            fn () => $this->getMySqlBuilder(),
            '(select /*+ MAX_EXECUTION_TIME(5000) */ * from `users` where `score` > (select `score` from `scores` where `active` = ?) and exists (select 1 from `flags` where `active` = ?)) union all (select * from `archived_users` where `active` = ?)',
            'select /*+ MAX_EXECUTION_TIME(2000) */ `score` from `scores` where `active` = ?',
            'select /*+ MAX_EXECUTION_TIME(2000) */ 1 from `flags` where `active` = ?',
            'select /*+ MAX_EXECUTION_TIME(2000) */ * from `archived_users` where `active` = ?',
        );
    }

    public function testRetainedMariaDbSubqueriesUseTheOuterStatementTimeoutAfterTheirOwnTimeoutChanges(): void
    {
        $this->assertRetainedSubqueriesUseOuterStatementTimeout(
            fn () => $this->getMariaDbBuilder(),
            'SET STATEMENT max_statement_time=5 FOR (select * from `users` where `score` > (select `score` from `scores` where `active` = ?) and exists (select 1 from `flags` where `active` = ?)) union all (select * from `archived_users` where `active` = ?)',
            'SET STATEMENT max_statement_time=2 FOR select `score` from `scores` where `active` = ?',
            'SET STATEMENT max_statement_time=2 FOR select 1 from `flags` where `active` = ?',
            'SET STATEMENT max_statement_time=2 FOR select * from `archived_users` where `active` = ?',
        );
    }

    public function testRetainedSubqueriesUseTheirOwnGrammarTablePrefix(): void
    {
        $whereSubquery = $this->getBuilder('child_')
            ->select('score')
            ->from('scores')
            ->where('active', true);
        $where = $this->getBuilder()
            ->from('users')
            ->where('score', '>', $whereSubquery);

        $this->assertSame(
            'select * from "users" where "score" > (select "score" from "child_scores" where "active" = ?)',
            $where->toSql()
        );
        $this->assertSame([true], $where->getBindings());

        $existsSubquery = $this->getBuilder('child_')->from('flags')->where('active', true);
        $exists = $this->getBuilder()->from('users')->whereExists($existsSubquery);

        $this->assertSame(
            'select * from "users" where exists (select * from "child_flags" where "active" = ?)',
            $exists->toSql()
        );
        $this->assertSame([true], $exists->getBindings());

        $notExistsSubquery = $this->getBuilder('child_')->from('blocks')->where('active', true);
        $notExists = $this->getBuilder()->from('users')->whereNotExists($notExistsSubquery);

        $this->assertSame(
            'select * from "users" where not exists (select * from "child_blocks" where "active" = ?)',
            $notExists->toSql()
        );
        $this->assertSame([true], $notExists->getBindings());

        $unionMember = $this->getBuilder('child_')->from('archived_users')->where('active', true);
        $union = $this->getBuilder()->from('users')->unionAll($unionMember);

        $this->assertSame(
            '(select * from "users") union all (select * from "child_archived_users" where "active" = ?)',
            $union->toSql()
        );
        $this->assertSame([true], $union->getBindings());
    }

    public function testEloquentUnionMemberIsNormalizedWithItsGlobalScope(): void
    {
        $union = new EloquentBuilder($this->getMySqlBuilder());
        $union->setModel(new QueryableSubqueryRelatedModel);
        $union->withGlobalScope('active', fn (EloquentBuilder $query) => $query->where('active', true));

        $builder = $this->getMySqlBuilder()
            ->from('users')
            ->where('tenant_id', 7)
            ->unionAll($union);

        $this->assertSame(
            '(select * from `users` where `tenant_id` = ?) union all (select * from `queryable_subquery_related` where (`active` = ?))',
            $builder->toSql()
        );
        $this->assertSame([7, true], $builder->getBindings());
    }

    public function testParsedEloquentSubqueryRejectsATimeoutAppliedByItsGlobalScope(): void
    {
        $scopeApplications = 0;
        $embedded = new EloquentBuilder($this->getMySqlBuilder());
        $embedded->setModel(new QueryableSubqueryRelatedModel);
        $embedded->withGlobalScope('timeout', function (EloquentBuilder $query) use (&$scopeApplications): void {
            ++$scopeApplications;
            $query->timeout(2);
        });

        try {
            $this->getMySqlBuilder()->from('users')->whereIn('id', $embedded);
            $this->fail('Expected the embedded query timeout to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'An embedded query cannot define its own timeout. Apply the timeout to the outer query instead.',
                $exception->getMessage()
            );
        }

        $this->assertSame(1, $scopeApplications);
    }

    public function testEloquentUnionMemberRejectsATimeoutAppliedByItsGlobalScope(): void
    {
        $scopeApplications = 0;
        $embedded = new EloquentBuilder($this->getMySqlBuilder());
        $embedded->setModel(new QueryableSubqueryRelatedModel);
        $embedded->withGlobalScope('timeout', function (EloquentBuilder $query) use (&$scopeApplications): void {
            ++$scopeApplications;
            $query->timeout(2);
        });

        try {
            $this->getMySqlBuilder()->from('users')->unionAll($embedded);
            $this->fail('Expected the embedded query timeout to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'An embedded query cannot define its own timeout. Apply the timeout to the outer query instead.',
                $exception->getMessage()
            );
        }

        $this->assertSame(1, $scopeApplications);
    }

    public function testParsedSubqueryRejectsItsOwnTimeoutBeforeEmbeddingIt(): void
    {
        $outer = $this->getMySqlBuilder()->from('users')->where('tenant_id', 7);
        $embedded = $this->getMySqlBuilder()->select('user_id')->from('memberships')->where('active', true)->timeout(2);

        $this->assertTimedEmbeddingRejectedBeforeQueryIsEmbedded(
            $outer,
            $embedded,
            fn () => $outer->whereIn('id', $embedded),
        );
    }

    public function testParsedRelationRejectsItsOwnTimeoutBeforeEmbeddingIt(): void
    {
        $outer = $this->getMySqlBuilder()->from('users')->where('tenant_id', 7);
        $relation = $this->getRelationSubquery(grammarClass: MySqlGrammar::class);
        $relation->timeout(2);
        $sql = $outer->toSql();
        $bindings = $outer->getBindings();

        try {
            $outer->update(['score' => $relation]);
            $this->fail('Expected the embedded relation timeout to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'An embedded query cannot define its own timeout. Apply the timeout to the outer query instead.',
                $exception->getMessage()
            );
        }

        $this->assertSame($sql, $outer->toSql());
        $this->assertSame($bindings, $outer->getBindings());
    }

    public function testWhereSubqueryRejectsItsOwnTimeoutBeforeEmbeddingIt(): void
    {
        $outer = $this->getMySqlBuilder()->from('users')->where('tenant_id', 7);
        $embedded = $this->getMySqlBuilder()->select('score')->from('scores')->where('active', true)->timeout(2);

        $this->assertTimedEmbeddingRejectedBeforeQueryIsEmbedded(
            $outer,
            $embedded,
            fn () => $outer->where('score', '>', $embedded),
        );
    }

    public function testWhereExistsRejectsItsOwnTimeoutBeforeEmbeddingIt(): void
    {
        $outer = $this->getMySqlBuilder()->from('users')->where('tenant_id', 7);
        $embedded = $this->getMySqlBuilder()->selectRaw('1')->from('flags')->where('active', true)->timeout(2);

        $this->assertTimedEmbeddingRejectedBeforeQueryIsEmbedded(
            $outer,
            $embedded,
            fn () => $outer->addWhereExistsQuery($embedded),
        );
    }

    public function testUnionRejectsItsOwnTimeoutBeforeEmbeddingIt(): void
    {
        $outer = $this->getMySqlBuilder()->from('users')->where('tenant_id', 7);
        $embedded = $this->getMySqlBuilder()->from('archived_users')->where('active', true)->timeout(2);

        $this->assertTimedEmbeddingRejectedBeforeQueryIsEmbedded(
            $outer,
            $embedded,
            fn () => $outer->unionAll($embedded),
        );
    }

    public function testExplainRejectsQueryTimeoutWithoutMutatingTheBuilder(): void
    {
        $builder = $this->getMySqlBuilder()->from('users')->where('id', 1)->timeout(2);
        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        try {
            $builder->explain();
            $this->fail('Expected the EXPLAIN timeout to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'A query timeout cannot be applied to an EXPLAIN statement. Clear the timeout before calling explain().',
                $exception->getMessage()
            );
        }

        $this->assertSame($sql, $builder->toSql());
        $this->assertSame($bindings, $builder->getBindings());
    }

    public function testExplainKeepsUntimedStatementSqlAndBindings(): void
    {
        $builder = $this->getMySqlBuilder()->from('users')->where('id', 1);
        $explanation = (object) ['id' => 1];

        $builder->getConnection()->expects('select')->with(
            'EXPLAIN select * from `users` where `id` = ?',
            [1],
        )->returns([$explanation]);

        $this->assertSame([$explanation], $builder->explain()->all());
    }

    public function testRelationSubqueriesCompileInSelectAndFromClausesAcrossDatabases(): void
    {
        $select = $this->getBuilder()
            ->from('parents')
            ->select(['related_score' => $this->getRelationSubquery('queryable')]);

        $this->assertSame(
            'select (select "score" from "queryable"."queryable_subquery_related" where "queryable_subquery_related"."parent_id" = ? and "queryable_subquery_related"."parent_id" is not null) as "related_score" from "parents"',
            $select->toSql()
        );
        $this->assertSame([7], $select->getBindings());

        $from = $this->getBuilder()
            ->select('*')
            ->from($this->getRelationSubquery('other_database'), 'related');

        $this->assertSame(
            'select * from (select "score" from "other_database"."queryable_subquery_related" where "queryable_subquery_related"."parent_id" = ? and "queryable_subquery_related"."parent_id" is not null) as "related"',
            $from->toSql()
        );
        $this->assertSame([7], $from->getBindings());
    }

    public function testCrossDatabaseQualificationKeepsQualifiedDerivedTablesAndTablelessSubqueriesUnchanged(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getDatabaseName')->returns('other_database');
        $connection->allows('getTablePrefix')->returns('');

        $derived = new Builder($connection, new Grammar($connection), Double::for(Processor::class)->strict());
        $derived->from('other_database.events');

        $subquery = new Builder($connection, new Grammar($connection), Double::for(Processor::class)->strict());
        $subquery->fromSub($derived, 'derived');

        $outer = $this->getBuilder()->from('users')->whereIn('id', $subquery);

        $this->assertSame(
            'select * from "users" where "id" in (select * from (select * from "other_database"."events") as "derived")',
            $outer->toSql()
        );

        $tableless = new Builder($connection, new Grammar($connection), Double::for(Processor::class)->strict());
        $tableless->selectRaw('1');

        $this->assertSame(
            'select * from "users" where "id" in (select 1)',
            $this->getBuilder()->from('users')->whereIn('id', $tableless)->toSql()
        );
    }

    public function testRelationSubqueriesCompileInWhereAndStraightJoinClauses(): void
    {
        $where = $this->getBuilder()
            ->from('parents')
            ->where('score', '>', $this->getRelationSubquery());

        $this->assertSame(
            'select * from "parents" where "score" > (select "score" from "queryable_subquery_related" where "queryable_subquery_related"."parent_id" = ? and "queryable_subquery_related"."parent_id" is not null)',
            $where->toSql()
        );
        $this->assertSame([7], $where->getBindings());

        $join = $this->getMySqlBuilder()
            ->from('parents')
            ->straightJoinSub(
                $this->getRelationSubquery(grammarClass: MySqlGrammar::class),
                'related',
                'related.parent_id',
                '=',
                'parents.id',
            );

        $this->assertSame(
            'select * from `parents` straight_join (select `score` from `queryable_subquery_related` where `queryable_subquery_related`.`parent_id` = ? and `queryable_subquery_related`.`parent_id` is not null) as `related` on `related`.`parent_id` = `parents`.`id`',
            $join->toSql()
        );
        $this->assertSame([7], $join->getBindings());
    }

    public function testRelationSubqueryCompilesForInsertUsing(): void
    {
        $builder = $this->getBuilder()->from('archived_scores');
        $builder->getConnection()->expects('affectingStatement')->with(
            'insert into "archived_scores" ("score") select "score" from "queryable_subquery_related" where "queryable_subquery_related"."parent_id" = ? and "queryable_subquery_related"."parent_id" is not null',
            [7],
        )->returns(1);

        $this->assertSame(
            1,
            $builder->insertUsing(['score'], $this->getRelationSubquery())
        );
    }

    public function testWhereForwardersAcceptQueryBuilderSubqueries(): void
    {
        $subquery = $this->getBuilder()
            ->select('score')
            ->from('scores')
            ->where('active', true);

        $builder = $this->getBuilder()
            ->from('parents')
            ->where('tenant_id', 1)
            ->orWhere($subquery, '>', 5)
            ->whereNot($subquery, '<', 0)
            ->orWhereNot($subquery, '=', 3);

        $this->assertSame(
            'select * from "parents" where "tenant_id" = ? or (select "score" from "scores" where "active" = ?) > ? and not (select "score" from "scores" where "active" = ?) < ? or not (select "score" from "scores" where "active" = ?) = ?',
            $builder->toSql()
        );
        $this->assertSame([1, true, 5, true, 0, true, 3], $builder->getBindings());
    }

    public function testBetweenForwardersAcceptQueryableSubqueries(): void
    {
        foreach ([
            $this->getBuilder()->select('score')->from('scores')->where('active', true),
            static fn (Builder $query): Builder => $query->select('score')->from('scores')->where('active', true),
        ] as $subquery) {
            $builder = $this->getBuilder()
                ->from('parents')
                ->whereBetween($subquery, [1, 2])
                ->orWhereBetween($subquery, [3, 4])
                ->whereNotBetween($subquery, [5, 6])
                ->orWhereNotBetween($subquery, [7, 8]);

            $this->assertSame(
                'select * from "parents" where (select "score" from "scores" where "active" = ?) between ? and ? or (select "score" from "scores" where "active" = ?) between ? and ? and (select "score" from "scores" where "active" = ?) not between ? and ? or (select "score" from "scores" where "active" = ?) not between ? and ?',
                $builder->toSql()
            );
            $this->assertSame([true, 1, 2, true, 3, 4, true, 5, 6, true, 7, 8], $builder->getBindings());
        }
    }

    public function testBetweenColumnsForwardersAcceptQueryableSubqueries(): void
    {
        foreach ([
            $this->getBuilder()->select('score')->from('scores')->where('active', true),
            static fn (Builder $query): Builder => $query->select('score')->from('scores')->where('active', true),
        ] as $subquery) {
            $builder = $this->getBuilder()
                ->from('parents')
                ->whereBetweenColumns($subquery, ['minimum', 'maximum'])
                ->orWhereBetweenColumns($subquery, ['minimum', 'maximum'])
                ->whereNotBetweenColumns($subquery, ['minimum', 'maximum'])
                ->orWhereNotBetweenColumns($subquery, ['minimum', 'maximum']);

            $this->assertSame(
                'select * from "parents" where (select "score" from "scores" where "active" = ?) between "minimum" and "maximum" or (select "score" from "scores" where "active" = ?) between "minimum" and "maximum" and (select "score" from "scores" where "active" = ?) not between "minimum" and "maximum" or (select "score" from "scores" where "active" = ?) not between "minimum" and "maximum"',
                $builder->toSql()
            );
            $this->assertSame([true, true, true, true], $builder->getBindings());
        }
    }

    public function testOrderForwardersAcceptQueryableSubqueries(): void
    {
        $subquery = $this->getBuilder()->select('score')->from('scores')->where('active', true);
        $sql = 'select * from "parents" order by (select "score" from "scores" where "active" = ?)';

        foreach ([
            [$this->getBuilder()->from('parents')->orderByDesc($subquery), $sql . ' desc'],
            [$this->getBuilder()->from('parents')->latest($subquery), $sql . ' desc'],
            [$this->getBuilder()->from('parents')->oldest($subquery), $sql . ' asc'],
            [$this->getBuilder()->from('parents')->orderBy('name')->reorder($subquery, 'desc'), $sql . ' desc'],
            [$this->getBuilder()->from('parents')->orderBy('name')->reorderDesc($subquery), $sql . ' desc'],
        ] as [$builder, $expectedSql]) {
            $this->assertSame($expectedSql, $builder->toSql());
            $this->assertSame([true], $builder->getBindings());
        }
    }

    public function testWhereShortcut(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhere('name', 'foo');
        $this->assertSame('select * from "users" where "id" = ? or "name" = ?', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 'foo'], $builder->getBindings());
    }

    public function testOrWheresHaveConsistentResults(): void
    {
        $queries = [];
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhere(['foo' => 1, 'bar' => 2]);
        $queries[] = $builder->toSql();

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhere([['foo', 1], ['bar', 2]]);
        $queries[] = $builder->toSql();

        $this->assertSame([
            'select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" = ?)',
            'select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" = ?)',
        ], $queries);

        $queries = [];
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereColumn(['foo' => '_foo', 'bar' => '_bar']);
        $queries[] = $builder->toSql();

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereColumn([['foo', '_foo'], ['bar', '_bar']]);
        $queries[] = $builder->toSql();

        $this->assertSame([
            'select * from "users" where "xxxx" = ? or ("foo" = "_foo" or "bar" = "_bar")',
            'select * from "users" where "xxxx" = ? or ("foo" = "_foo" or "bar" = "_bar")',
        ], $queries);
    }

    public function testWhereWithArrayConditions(): void
    {
        // where(key, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where([['foo', 1], ['bar', 2]]);
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where([['foo', 1], ['bar', 2]], boolean: 'or');
        $this->assertSame('select * from "users" where ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where([['foo', 1], ['bar', 2]], boolean: 'and');
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where(['foo' => 1, 'bar' => 2], boolean: 'or');
        $this->assertSame('select * from "users" where ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where(['foo' => 1, 'bar' => 2], boolean: 'and');
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        // where(key, <, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" < ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where([['foo', 1], ['bar', '<', 2]], boolean: 'or');
        $this->assertSame('select * from "users" where ("foo" = ? or "bar" < ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where([['foo', 1], ['bar', '<', 2]], boolean: 'and');
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" < ?)', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        // whereNot(key, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', 2]]);
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', 2]], boolean: 'or');
        $this->assertSame('select * from "users" where not (("foo" = ? or "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', 2]], boolean: 'and');
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot(['foo' => 1, 'bar' => 2], boolean: 'or');
        $this->assertSame('select * from "users" where not (("foo" = ? or "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot(['foo' => 1, 'bar' => 2], boolean: 'and');
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        // whereNot(key, <, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" < ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', '<', 2]], boolean: 'or');
        $this->assertSame('select * from "users" where not (("foo" = ? or "bar" < ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', '<', 2]], boolean: 'and');
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" < ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        // whereColumn(col1, col2)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn([['foo', '_foo'], ['bar', '_bar']]);
        $this->assertSame('select * from "users" where ("foo" = "_foo" and "bar" = "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn([['foo', '_foo'], ['bar', '_bar']], boolean: 'or');
        $this->assertSame('select * from "users" where ("foo" = "_foo" or "bar" = "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn([['foo', '_foo'], ['bar', '_bar']], boolean: 'and');
        $this->assertSame('select * from "users" where ("foo" = "_foo" and "bar" = "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn(['foo' => '_foo', 'bar' => '_bar']);
        $this->assertSame('select * from "users" where ("foo" = "_foo" and "bar" = "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn(['foo' => '_foo', 'bar' => '_bar'], boolean: 'or');
        $this->assertSame('select * from "users" where ("foo" = "_foo" or "bar" = "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn(['foo' => '_foo', 'bar' => '_bar'], boolean: 'and');
        $this->assertSame('select * from "users" where ("foo" = "_foo" and "bar" = "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        // whereColumn(col1, <, col2)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn([['foo', '_foo'], ['bar', '<', '_bar']]);
        $this->assertSame('select * from "users" where ("foo" = "_foo" and "bar" < "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn([['foo', '_foo'], ['bar', '<', '_bar']], boolean: 'or');
        $this->assertSame('select * from "users" where ("foo" = "_foo" or "bar" < "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn([['foo', '_foo'], ['bar', '<', '_bar']], boolean: 'and');
        $this->assertSame('select * from "users" where ("foo" = "_foo" and "bar" < "_bar")', $builder->toSql());
        $this->assertSame([], $builder->getBindings());

        // whereAll([...keys], value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAll(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAll(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 2], $builder->getBindings());

        // whereAny([...keys], value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAny(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAny(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 2], $builder->getBindings());

        // whereNone([...keys], value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where not ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where not ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 2, 1 => 2], $builder->getBindings());

        // where()->orWhere(key, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhere([['foo', 1], ['bar', 2]]);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhere(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        // where()->orWhere(key, <, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhere([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" < ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        // where()->orWhereColumn(col1, col2)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereColumn([['foo', '_foo'], ['bar', '_bar']]);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = "_foo" or "bar" = "_bar")', $builder->toSql());
        $this->assertEquals([0 => 'xxxx'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereColumn(['foo' => '_foo', 'bar' => '_bar']);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = "_foo" or "bar" = "_bar")', $builder->toSql());
        $this->assertEquals([0 => 'xxxx'], $builder->getBindings());

        // where()->orWhere(key, <, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhere([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" < ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        // where()->orWhereNot(key, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereNot([['foo', 1], ['bar', 2]]);
        $this->assertSame('select * from "users" where "xxxx" = ? or not (("foo" = ? or "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereNot(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "users" where "xxxx" = ? or not (("foo" = ? or "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        // where()->orWhereNot(key, <, value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereNot([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "users" where "xxxx" = ? or not (("foo" = ? or "bar" < ?))', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 1, 2 => 2], $builder->getBindings());

        // where()->orWhereAll([...keys], value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereAll(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 2, 2 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereAll(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? and "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 2, 2 => 2], $builder->getBindings());

        // where()->orWhereAny([...keys], value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereAny(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 2, 2 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereAny(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where "xxxx" = ? or ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 2, 2 => 2], $builder->getBindings());

        // where()->orWhereNone([...keys], value)

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereNone(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where "xxxx" = ? or not ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 2, 2 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('xxxx', 'xxxx')->orWhereNone(['foo', 'bar'], 2);
        $this->assertSame('select * from "users" where "xxxx" = ? or not ("foo" = ? or "bar" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'xxxx', 1 => 2, 2 => 2], $builder->getBindings());
    }

    public function testNestedWheres(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', '=', 'foo')->orWhere(function ($q) {
            $q->where('name', '=', 'bar')->where('age', '=', 25);
        });
        $this->assertSame('select * from "users" where "email" = ? or ("name" = ? and "age" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'foo', 1 => 'bar', 2 => 25], $builder->getBindings());
    }

    public function testNestedWhereBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->where('email', '=', 'foo')->where(function ($q) {
            $q->selectRaw('?', ['ignore'])->where('name', '=', 'bar');
        });
        $this->assertEquals([0 => 'foo', 1 => 'bar'], $builder->getBindings());
    }

    public function testWhereWithNamedValueAndNoOperator(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', value: 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', null, 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhere('email', value: 'foo');
        $this->assertSame('select * from "users" where "id" = ? or "email" = ?', $builder->toSql());
        $this->assertEquals([1, 'foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot('email', value: 'foo');
        $this->assertSame('select * from "users" where not "email" = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', value: null);
        $this->assertSame('select * from "users" where "email" is null', $builder->toSql());
        $this->assertEquals([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', null, null);
        $this->assertSame('select * from "users" where "email" is null', $builder->toSql());
        $this->assertEquals([], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where(
            fn (Builder $query) => $query->select('email')->from('other'),
            value: 'foo',
        );
        $this->assertSame('select * from "users" where (select "email" from "other") = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $subquery = $this->getBuilder()->select('email')->from('other');
        $builder->select('*')->from('users')->where($subquery, value: 'foo');
        $this->assertSame('select * from "users" where (select "email" from "other") = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $subquery = $this->getBuilder()->select('email')->from('other')->where('active', true);
        $builder->select('*')->from('users')->where($subquery, value: null);
        $this->assertSame('select * from "users" where (select "email" from "other" where "active" = ?) is null', $builder->toSql());
        $this->assertEquals([true], $builder->getBindings());

        $builder = $this->getBuilder();
        $subquery = $this->getBuilder()->select('email')->from('other')->where('active', true);
        $builder->select('*')->from('users')->where('id', 1)->orWhere($subquery, value: null);
        $this->assertSame('select * from "users" where "id" = ? or (select "email" from "other" where "active" = ?) is null', $builder->toSql());
        $this->assertEquals([1, true], $builder->getBindings());

        $builder = $this->getBuilder();
        $subquery = $this->getBuilder()->select('email')->from('other')->where('active', true);
        $builder->select('*')->from('users')->whereNot($subquery, value: null);
        $this->assertSame('select * from "users" where not (select "email" from "other" where "active" = ?) is null', $builder->toSql());
        $this->assertEquals([true], $builder->getBindings());

        foreach ([$this->getMySqlBuilder(...), $this->getMariaDbBuilder(...)] as $factory) {
            $subquery = $factory()->selectRaw("'a->b'")->from('other')->where('id', 1);

            $builder = $factory()->select('*')->from('users')->where($subquery, value: null);
            $this->assertSame("select * from `users` where (select 'a->b' from `other` where `id` = ?) is null", $builder->toSql());
            $this->assertSame([1], $builder->getBindings());

            $builder = $factory()->select('*')->from('users')->where($subquery, '!=', null);
            $this->assertSame("select * from `users` where (select 'a->b' from `other` where `id` = ?) is not null", $builder->toSql());
            $this->assertSame([1], $builder->getBindings());

            $builder = $factory()->select('*')->from('users')->whereNot($subquery, value: null);
            $this->assertSame("select * from `users` where not (select 'a->b' from `other` where `id` = ?) is null", $builder->toSql());
            $this->assertSame([1], $builder->getBindings());

            $builder = $factory()->select('*')->from('users')->where($subquery, '=', true);
            $this->assertSame("select * from `users` where (select 'a->b' from `other` where `id` = ?) = ?", $builder->toSql());
            $this->assertSame([1, true], $builder->getBindings());
        }

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where(
            fn (Builder $query) => $query->where('active', true),
            value: null,
        );
        $this->assertSame('select * from "users" where ("active" = ?)', $builder->toSql());
        $this->assertEquals([true], $builder->getBindings());

        $builder = new EloquentBuilder($this->getBuilder());
        $builder->select('*')->from('users')->where('email', value: 'foo');
        $this->assertSame('select * from "users" where "email" = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = new EloquentBuilder($this->getBuilder());
        $builder->select('*')->from('users')->where(
            fn (Builder $query) => $query->select('email')->from('other'),
            value: 'foo',
        );
        $this->assertSame('select * from "users" where (select "email" from "other") = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());
    }

    public function testHavingWithNamedValueAndNoOperator(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('email')->having('email', value: 'foo');
        $this->assertSame('select * from "users" group by "email" having "email" = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->groupBy('email')->having('email', null, 'foo');
        $this->assertSame('select * from "users" group by "email" having "email" = ?', $builder->toSql());
        $this->assertEquals(['foo'], $builder->getBindings());
    }

    public function testWhereColumnWithNamedSecondAndNoOperator(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn('first_name', second: 'last_name');
        $this->assertSame('select * from "users" where "first_name" = "last_name"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereColumn('first_name', null, 'last_name');
        $this->assertSame('select * from "users" where "first_name" = "last_name"', $builder->toSql());
    }

    public function testDateAndJsonLengthWhereWithNullOperatorKeepValue(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')
            ->whereDate('created_at', null, '2026-01-01')
            ->whereTime('created_at', null, '12:00:00')
            ->whereDay('created_at', null, 5)
            ->whereMonth('created_at', null, 4)
            ->whereYear('created_at', null, 2026)
            ->whereJsonLength('meta', null, 3);
        $this->assertSame(
            'select * from `users` where date(`created_at`) = ? and time(`created_at`) = ? and day(`created_at`) = ? and month(`created_at`) = ? and year(`created_at`) = ? and json_length(`meta`) = ?',
            $builder->toSql(),
        );
        $this->assertEquals(['2026-01-01', '12:00:00', '05', '04', 2026, 3], $builder->getBindings());
    }

    public function testWhereNot(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot(function ($q) {
            $q->where('email', '=', 'foo');
        });
        $this->assertSame('select * from "users" where not ("email" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('name', '=', 'bar')->whereNot(function ($q) {
            $q->where('email', '=', 'foo');
        });
        $this->assertSame('select * from "users" where "name" = ? and not ("email" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'bar', 1 => 'foo'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('name', '=', 'bar')->orWhereNot(function ($q) {
            $q->where('email', '=', 'foo');
        });
        $this->assertSame('select * from "users" where "name" = ? or not ("email" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'bar', 1 => 'foo'], $builder->getBindings());
    }

    #[DataProvider('operatorLikeValuesProvider')]
    public function testShortFormWhereHelpersTreatSecondArgumentAsValue(string $value): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot('email', $value);
        $this->assertSame('select * from "users" where not "email" = ?', $builder->toSql());
        $this->assertEquals([$value], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereNot('email', $value);
        $this->assertSame('select * from "users" where "id" = ? or not "email" = ?', $builder->toSql());
        $this->assertEquals([1, $value], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereAny(['name', 'email'], $value);
        $this->assertSame('select * from "users" where ("name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals([$value, $value], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereAll(['name', 'email'], $value);
        $this->assertSame('select * from "users" where "id" = ? or ("name" = ? and "email" = ?)', $builder->toSql());
        $this->assertEquals([1, $value, $value], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereAny(['name', 'email'], $value);
        $this->assertSame('select * from "users" where "id" = ? or ("name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals([1, $value, $value], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNone(['name', 'email'], $value);
        $this->assertSame('select * from "users" where not ("name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals([$value, $value], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('id', 1)->orWhereNone(['name', 'email'], $value);
        $this->assertSame('select * from "users" where "id" = ? or not ("name" = ? or "email" = ?)', $builder->toSql());
        $this->assertEquals([1, $value, $value], $builder->getBindings());
    }

    /**
     * Provide operator-like string values for short-form where helpers.
     */
    public static function operatorLikeValuesProvider(): array
    {
        return [
            '<>' => ['<>'],
            '!=' => ['!='],
            '=' => ['='],
            '<=>' => ['<=>'],
            '>' => ['>'],
            'like' => ['like'],
        ];
    }

    public function testShortFormWhereNotTreatsNullAsValue(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot('email', null);
        $this->assertSame('select * from "users" where not "email" is null', $builder->toSql());
        $this->assertEquals([], $builder->getBindings());
    }

    public function testIncrementManyArgumentValidation1(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Non-numeric value passed as increment amount for column: \'col\'.'));
        $builder = $this->getBuilder();
        $builder->from('users')->incrementEach(['col' => 'a']);
    }

    public function testIncrementManyArgumentValidation2(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Non-associative array passed to incrementEach method.'));
        $builder = $this->getBuilder();
        $builder->from('users')->incrementEach([11 => 11]);
    }

    public function testDecrementManyArgumentValidation1(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Non-numeric value passed as decrement amount for column: \'col\'.');
        $builder = $this->getBuilder();
        $builder->from('users')->decrementEach(['col' => '1; DROP TABLE users']);
    }

    public function testDecrementManyArgumentValidation2(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Non-associative array passed to decrementEach method.');
        $builder = $this->getBuilder();
        $builder->from('users')->decrementEach([11 => 11]);
    }

    public function testWhereNotWithArrayConditions(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', 2]]);
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot(['foo' => 1, 'bar' => 2]);
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" = ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->whereNot([['foo', 1], ['bar', '<', 2]]);
        $this->assertSame('select * from "users" where not (("foo" = ? and "bar" < ?))', $builder->toSql());
        $this->assertEquals([0 => 1, 1 => 2], $builder->getBindings());
    }

    public function testFullSubSelects(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', '=', 'foo')->orWhere('id', '=', function ($q) {
            $q->select(new Raw('max(id)'))->from('users')->where('email', '=', 'bar');
        });

        $this->assertSame('select * from "users" where "email" = ? or "id" = (select max(id) from "users" where "email" = ?)', $builder->toSql());
        $this->assertEquals([0 => 'foo', 1 => 'bar'], $builder->getBindings());
    }

    public function testWhereExists(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereExists(function ($q) {
            $q->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'));
        });
        $this->assertSame('select * from "orders" where exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereNotExists(function ($q) {
            $q->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'));
        });
        $this->assertSame('select * from "orders" where not exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->where('id', '=', 1)->orWhereExists(function ($q) {
            $q->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'));
        });
        $this->assertSame('select * from "orders" where "id" = ? or exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->where('id', '=', 1)->orWhereNotExists(function ($q) {
            $q->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'));
        });
        $this->assertSame('select * from "orders" where "id" = ? or not exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereExists(
            $this->getBuilder()->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'))
        );
        $this->assertSame('select * from "orders" where exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereNotExists(
            $this->getBuilder()->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'))
        );
        $this->assertSame('select * from "orders" where not exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->where('id', '=', 1)->orWhereExists(
            $this->getBuilder()->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'))
        );
        $this->assertSame('select * from "orders" where "id" = ? or exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->where('id', '=', 1)->orWhereNotExists(
            $this->getBuilder()->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'))
        );
        $this->assertSame('select * from "orders" where "id" = ? or not exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereExists(
            (new EloquentBuilder($this->getBuilder()))->select('*')->from('products')->where('products.id', '=', new Raw('"orders"."id"'))
        );
        $this->assertSame('select * from "orders" where exists (select * from "products" where "products"."id" = "orders"."id")', $builder->toSql());
    }

    public function testBasicJoins(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', 'users.id', 'contacts.id');
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->leftJoin('photos', 'users.id', '=', 'photos.id');
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" left join "photos" on "users"."id" = "photos"."id"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoinWhere('photos', 'users.id', '=', 'bar')->joinWhere('photos', 'users.id', '=', 'foo');
        $this->assertSame('select * from "users" left join "photos" on "users"."id" = ? inner join "photos" on "users"."id" = ?', $builder->toSql());
        $this->assertEquals(['bar', 'foo'], $builder->getBindings());
    }

    public function testCrossJoins(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('sizes')->crossJoin('colors');
        $this->assertSame('select * from "sizes" cross join "colors"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('tableB')->join('tableA', 'tableA.column1', '=', 'tableB.column2', 'cross');
        $this->assertSame('select * from "tableB" cross join "tableA" on "tableA"."column1" = "tableB"."column2"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('tableB')->crossJoin('tableA', 'tableA.column1', '=', 'tableB.column2');
        $this->assertSame('select * from "tableB" cross join "tableA" on "tableA"."column1" = "tableB"."column2"', $builder->toSql());
    }

    public function testCrossJoinSubs(): void
    {
        $builder = $this->getBuilder();
        $builder->selectRaw('(sale / overall.sales) * 100 AS percent_of_total')->from('sales')->crossJoinSub($this->getBuilder()->selectRaw('SUM(sale) AS sales')->from('sales'), 'overall');
        $this->assertSame('select (sale / overall.sales) * 100 AS percent_of_total from "sales" cross join (select SUM(sale) AS sales from "sales") as "overall"', $builder->toSql());
    }

    public function testComplexJoin(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->orOn('users.name', '=', 'contacts.name');
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" or "users"."name" = "contacts"."name"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->where('users.id', '=', 'foo')->orWhere('users.name', '=', 'bar');
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = ? or "users"."name" = ?', $builder->toSql());
        $this->assertEquals(['foo', 'bar'], $builder->getBindings());

        // Run the assertions again
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = ? or "users"."name" = ?', $builder->toSql());
        $this->assertEquals(['foo', 'bar'], $builder->getBindings());
    }

    public function testJoinWhereNull(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->whereNull('contacts.deleted_at');
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" and "contacts"."deleted_at" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->orWhereNull('contacts.deleted_at');
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" or "contacts"."deleted_at" is null', $builder->toSql());
    }

    public function testJoinWhereNotNull(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->whereNotNull('contacts.deleted_at');
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" and "contacts"."deleted_at" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->orWhereNotNull('contacts.deleted_at');
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" or "contacts"."deleted_at" is not null', $builder->toSql());
    }

    public function testJoinWhereIn(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->whereIn('contacts.name', [48, 'baz', null]);
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" and "contacts"."name" in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([48, 'baz', null], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->orWhereIn('contacts.name', [48, 'baz', null]);
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" or "contacts"."name" in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([48, 'baz', null], $builder->getBindings());
    }

    public function testJoinWhereInSubquery(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $q = $this->getBuilder();
            $q->select('name')->from('contacts')->where('name', 'baz');
            $j->on('users.id', '=', 'contacts.id')->whereIn('contacts.name', $q);
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" and "contacts"."name" in (select "name" from "contacts" where "name" = ?)', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $q = $this->getBuilder();
            $q->select('name')->from('contacts')->where('name', 'baz');
            $j->on('users.id', '=', 'contacts.id')->orWhereIn('contacts.name', $q);
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" or "contacts"."name" in (select "name" from "contacts" where "name" = ?)', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());
    }

    public function testJoinWhereNotIn(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->whereNotIn('contacts.name', [48, 'baz', null]);
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" and "contacts"."name" not in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([48, 'baz', null], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->orWhereNotIn('contacts.name', [48, 'baz', null]);
        });
        $this->assertSame('select * from "users" inner join "contacts" on "users"."id" = "contacts"."id" or "contacts"."name" not in (?, ?, ?)', $builder->toSql());
        $this->assertEquals([48, 'baz', null], $builder->getBindings());
    }

    public function testJoinsWithNestedConditions(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->where(function ($j) {
                $j->where('contacts.country', '=', 'US')->orWhere('contacts.is_partner', '=', 1);
            });
        });
        $this->assertSame('select * from "users" left join "contacts" on "users"."id" = "contacts"."id" and ("contacts"."country" = ? or "contacts"."is_partner" = ?)', $builder->toSql());
        $this->assertEquals(['US', 1], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', '=', 'contacts.id')->where('contacts.is_active', '=', 1)->orOn(function ($j) {
                $j->orWhere(function ($j) {
                    $j->where('contacts.country', '=', 'UK')->orOn('contacts.type', '=', 'users.type');
                })->where(function ($j) {
                    $j->where('contacts.country', '=', 'US')->orWhereNull('contacts.is_partner');
                });
            });
        });
        $this->assertSame('select * from "users" left join "contacts" on "users"."id" = "contacts"."id" and "contacts"."is_active" = ? or (("contacts"."country" = ? or "contacts"."type" = "users"."type") and ("contacts"."country" = ? or "contacts"."is_partner" is null))', $builder->toSql());
        $this->assertEquals([1, 'UK', 'US'], $builder->getBindings());
    }

    public function testJoinsWithAdvancedConditions(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')->where(function ($j) {
                $j->whereRole('admin')
                    ->orWhereNull('contacts.disabled')
                    ->orWhereRaw('year(contacts.created_at) = 2016');
            });
        });
        $this->assertSame('select * from "users" left join "contacts" on "users"."id" = "contacts"."id" and ("role" = ? or "contacts"."disabled" is null or year(contacts.created_at) = 2016)', $builder->toSql());
        $this->assertEquals(['admin'], $builder->getBindings());
    }

    public function testJoinsWithSubqueryCondition(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')->whereIn('contact_type_id', function ($q) {
                $q->select('id')->from('contact_types')
                    ->where('category_id', '1')
                    ->whereNull('deleted_at');
            });
        });
        $this->assertSame('select * from "users" left join "contacts" on "users"."id" = "contacts"."id" and "contact_type_id" in (select "id" from "contact_types" where "category_id" = ? and "deleted_at" is null)', $builder->toSql());
        $this->assertEquals(['1'], $builder->getBindings());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')->whereExists(function ($q) {
                $q->selectRaw('1')->from('contact_types')
                    ->whereRaw('contact_types.id = contacts.contact_type_id')
                    ->where('category_id', '1')
                    ->whereNull('deleted_at');
            });
        });
        $this->assertSame('select * from "users" left join "contacts" on "users"."id" = "contacts"."id" and exists (select 1 from "contact_types" where contact_types.id = contacts.contact_type_id and "category_id" = ? and "deleted_at" is null)', $builder->toSql());
        $this->assertEquals(['1'], $builder->getBindings());
    }

    public function testJoinsWithAdvancedSubqueryCondition(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')->whereExists(function ($q) {
                $q->selectRaw('1')->from('contact_types')
                    ->whereRaw('contact_types.id = contacts.contact_type_id')
                    ->where('category_id', '1')
                    ->whereNull('deleted_at')
                    ->whereIn('level_id', function ($q) {
                        $q->select('id')->from('levels')
                            ->where('is_active', true);
                    });
            });
        });
        $this->assertSame('select * from "users" left join "contacts" on "users"."id" = "contacts"."id" and exists (select 1 from "contact_types" where contact_types.id = contacts.contact_type_id and "category_id" = ? and "deleted_at" is null and "level_id" in (select "id" from "levels" where "is_active" = ?))', $builder->toSql());
        $this->assertEquals(['1', true], $builder->getBindings());
    }

    public function testJoinsWithNestedJoins(): void
    {
        $builder = $this->getBuilder();
        $builder->select('users.id', 'contacts.id', 'contact_types.id')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')->join('contact_types', 'contacts.contact_type_id', '=', 'contact_types.id');
        });
        $this->assertSame('select "users"."id", "contacts"."id", "contact_types"."id" from "users" left join ("contacts" inner join "contact_types" on "contacts"."contact_type_id" = "contact_types"."id") on "users"."id" = "contacts"."id"', $builder->toSql());
    }

    public function testJoinsWithMultipleNestedJoins(): void
    {
        $builder = $this->getBuilder();
        $builder->select('users.id', 'contacts.id', 'contact_types.id', 'countries.id', 'planets.id')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')
                ->join('contact_types', 'contacts.contact_type_id', '=', 'contact_types.id')
                ->leftJoin('countries', function ($q) {
                    $q->on('contacts.country', '=', 'countries.country')
                        ->join('planets', function ($q) {
                            $q->on('countries.planet_id', '=', 'planet.id')
                                ->where('planet.is_settled', '=', 1)
                                ->where('planet.population', '>=', 10000);
                        });
                });
        });
        $this->assertSame('select "users"."id", "contacts"."id", "contact_types"."id", "countries"."id", "planets"."id" from "users" left join ("contacts" inner join "contact_types" on "contacts"."contact_type_id" = "contact_types"."id" left join ("countries" inner join "planets" on "countries"."planet_id" = "planet"."id" and "planet"."is_settled" = ? and "planet"."population" >= ?) on "contacts"."country" = "countries"."country") on "users"."id" = "contacts"."id"', $builder->toSql());
        $this->assertEquals(['1', 10000], $builder->getBindings());
    }

    public function testJoinsWithNestedJoinWithAdvancedSubqueryCondition(): void
    {
        $builder = $this->getBuilder();
        $builder->select('users.id', 'contacts.id', 'contact_types.id')->from('users')->leftJoin('contacts', function ($j) {
            $j->on('users.id', 'contacts.id')
                ->join('contact_types', 'contacts.contact_type_id', '=', 'contact_types.id')
                ->whereExists(function ($q) {
                    $q->select('*')->from('countries')
                        ->whereColumn('contacts.country', '=', 'countries.country')
                        ->join('planets', function ($q) {
                            $q->on('countries.planet_id', '=', 'planet.id')
                                ->where('planet.is_settled', '=', 1);
                        })
                        ->where('planet.population', '>=', 10000);
                });
        });
        $this->assertSame('select "users"."id", "contacts"."id", "contact_types"."id" from "users" left join ("contacts" inner join "contact_types" on "contacts"."contact_type_id" = "contact_types"."id") on "users"."id" = "contacts"."id" and exists (select * from "countries" inner join "planets" on "countries"."planet_id" = "planet"."id" and "planet"."is_settled" = ? where "contacts"."country" = "countries"."country" and "planet"."population" >= ?)', $builder->toSql());
        $this->assertEquals(['1', 10000], $builder->getBindings());
    }

    public function testJoinWithNestedOnCondition(): void
    {
        $builder = $this->getBuilder();
        $builder->select('users.id')->from('users')->join('contacts', function (JoinClause $j) {
            return $j
                ->on('users.id', 'contacts.id')
                ->addNestedWhereQuery($this->getBuilder()->where('contacts.id', 1));
        });
        $this->assertSame('select "users"."id" from "users" inner join "contacts" on "users"."id" = "contacts"."id" and ("contacts"."id" = ?)', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testJoinSub(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->joinSub('select * from "contacts"', 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from "users" inner join (select * from "contacts") as "sub" on "users"."id" = "sub"."id"', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->from('users')->joinSub(function ($q) {
            $q->from('contacts');
        }, 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from "users" inner join (select * from "contacts") as "sub" on "users"."id" = "sub"."id"', $builder->toSql());

        $builder = $this->getBuilder();
        $eloquentBuilder = new EloquentBuilder($this->getBuilder()->from('contacts'));
        $builder->from('users')->joinSub($eloquentBuilder, 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from "users" inner join (select * from "contacts") as "sub" on "users"."id" = "sub"."id"', $builder->toSql());

        $builder = $this->getBuilder();
        $sub1 = $this->getBuilder()->from('contacts')->where('name', 'foo');
        $sub2 = $this->getBuilder()->from('contacts')->where('name', 'bar');
        $builder->from('users')
            ->joinSub($sub1, 'sub1', 'users.id', '=', 1, 'inner', true)
            ->joinSub($sub2, 'sub2', 'users.id', '=', 'sub2.user_id');
        $expected = 'select * from "users" ';
        $expected .= 'inner join (select * from "contacts" where "name" = ?) as "sub1" on "users"."id" = ? ';
        $expected .= 'inner join (select * from "contacts" where "name" = ?) as "sub2" on "users"."id" = "sub2"."user_id"';
        $this->assertEquals($expected, $builder->toSql());
        $this->assertEquals(['foo', 1, 'bar'], $builder->getRawBindings()['join']);

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->from('users')->joinSub(['foo'], 'sub', 'users.id', '=', 'sub.id');
    }

    public function testJoinSubWithPrefix(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->from('users')->joinSub('select * from "contacts"', 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from "prefix_users" inner join (select * from "contacts") as "prefix_sub" on "prefix_users"."id" = "prefix_sub"."id"', $builder->toSql());
    }

    public function testLeftJoinSub(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->leftJoinSub($this->getBuilder()->from('contacts'), 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from "users" left join (select * from "contacts") as "sub" on "users"."id" = "sub"."id"', $builder->toSql());

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->from('users')->leftJoinSub(['foo'], 'sub', 'users.id', '=', 'sub.id');
    }

    public function testRightJoinSub(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->rightJoinSub($this->getBuilder()->from('contacts'), 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from "users" right join (select * from "contacts") as "sub" on "users"."id" = "sub"."id"', $builder->toSql());

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->from('users')->rightJoinSub(['foo'], 'sub', 'users.id', '=', 'sub.id');
    }

    public function testStraightJoin(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->straightJoin('contacts', 'users.id', 'contacts.id');
        $this->assertSame('select * from `users` straight_join `contacts` on `users`.`id` = `contacts`.`id`', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')
            ->join('contacts', 'users.id', '=', 'contacts.id')
            ->straightJoin('photos', 'users.id', '=', 'photos.id');

        $this->assertSame('select * from `users` inner join `contacts` on `users`.`id` = `contacts`.`id` straight_join `photos` on `users`.`id` = `photos`.`id`', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')
            ->straightJoinWhere('photos', 'users.id', '=', 'bar')
            ->joinWhere('photos', 'users.id', '=', 'foo');

        $this->assertSame('select * from `users` straight_join `photos` on `users`.`id` = ? inner join `photos` on `users`.`id` = ?', $builder->toSql());
        $this->assertSame(['bar', 'foo'], $builder->getBindings());
    }

    public function testStraightJoinNoSupport(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->straightJoin('contacts', 'users.id', 'contacts.id');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('does not support straight joins');

        $builder->toSql();
    }

    public function testStraightJoinSub(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->straightJoinSub($this->getBuilder()->from('contacts'), 'sub', 'users.id', '=', 'sub.id');
        $this->assertSame('select * from `users` straight_join (select * from "contacts") as `sub` on `users`.`id` = `sub`.`id`', $builder->toSql());

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->from('users')->straightJoinSub(['foo'], 'sub', 'users.id', '=', 'sub.id');
    }

    public function testStraightJoinSubNoSupport(): void
    {
        $this->expectException(RuntimeException::class);
        $builder = $this->getBuilder();
        $builder->from('users')->straightJoinSub($this->getBuilder()->from('contacts'), 'sub', 'users.id', '=', 'sub.id');
        $builder->toSql();
    }

    public function testStraightJoinSubPreservesBindings(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->straightJoinSub(
            $this->getBuilder()->from('contacts')->where('active', true),
            'sub',
            'users.id',
            '=',
            'sub.id'
        );

        $this->assertSame('select * from `users` straight_join (select * from "contacts" where "active" = ?) as `sub` on `users`.`id` = `sub`.`id`', $builder->toSql());
        $this->assertSame([true], $builder->getBindings());
    }

    public function testJoinLateral(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->joinLateral('select * from `contacts` where `contracts`.`user_id` = `users`.`id`', 'sub');
        $this->assertSame('select * from `users` inner join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id`) as `sub` on true', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->from('users')->joinLateral(function (Builder $q): void {
            $q->from('contacts')->whereColumn('contracts.user_id', 'users.id');
        }, 'sub');
        $this->assertSame('select * from `users` inner join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id`) as `sub` on true', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $sub = $this->getMySqlBuilder();
        $eloquentBuilder = new EloquentBuilder($sub->from('contacts')->whereColumn('contracts.user_id', 'users.id'));
        $builder->from('users')->joinLateral($eloquentBuilder, 'sub');
        $this->assertSame('select * from `users` inner join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id`) as `sub` on true', $builder->toSql());

        $sub1 = $this->getMySqlBuilder();
        $sub1 = $sub1->from('contacts')->whereColumn('contracts.user_id', 'users.id')->where('name', 'foo');

        $sub2 = $this->getMySqlBuilder();
        $sub2 = $sub2->from('contacts')->whereColumn('contracts.user_id', 'users.id')->where('name', 'bar');

        $builder = $this->getMySqlBuilder();
        $builder->from('users')->joinLateral($sub1, 'sub1')->joinLateral($sub2, 'sub2');

        $expected = 'select * from `users` ';
        $expected .= 'inner join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id` and `name` = ?) as `sub1` on true ';
        $expected .= 'inner join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id` and `name` = ?) as `sub2` on true';

        $this->assertEquals($expected, $builder->toSql());
        $this->assertEquals(['foo', 'bar'], $builder->getRawBindings()['join']);

        $this->expectException(TypeError::class);
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->joinLateral(['foo'], 'sub');
    }

    public function testJoinLateralMariaDb(): void
    {
        $this->expectException(RuntimeException::class);
        $builder = $this->getMariaDbBuilder();
        $builder->from('users')->joinLateral(function (Builder $q): void {
            $q->from('contacts')->whereColumn('contracts.user_id', 'users.id');
        }, 'sub')->toSql();
    }

    public function testJoinLateralSQLite(): void
    {
        $this->expectException(RuntimeException::class);
        $builder = $this->getSQLiteBuilder();
        $builder->from('users')->joinLateral(function (Builder $q): void {
            $q->from('contacts')->whereColumn('contracts.user_id', 'users.id');
        }, 'sub')->toSql();
    }

    public function testJoinLateralPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->joinLateral(function (Builder $q): void {
            $q->from('contacts')->whereColumn('contracts.user_id', 'users.id');
        }, 'sub');
        $this->assertSame('select * from "users" inner join lateral (select * from "contacts" where "contracts"."user_id" = "users"."id") as "sub" on true', $builder->toSql());
    }

    public function testJoinLateralWithPrefix(): void
    {
        $builder = $this->getMySqlBuilder(prefix: 'prefix_');
        $builder->from('users')->joinLateral('select * from `contacts` where `contracts`.`user_id` = `users`.`id`', 'sub');
        $this->assertSame('select * from `prefix_users` inner join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id`) as `prefix_sub` on true', $builder->toSql());
    }

    public function testLeftJoinLateral(): void
    {
        $builder = $this->getMySqlBuilder();

        $sub = $this->getMySqlBuilder();

        $builder->from('users')->leftJoinLateral($sub->from('contacts')->whereColumn('contracts.user_id', 'users.id'), 'sub');
        $this->assertSame('select * from `users` left join lateral (select * from `contacts` where `contracts`.`user_id` = `users`.`id`) as `sub` on true', $builder->toSql());

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->from('users')->leftJoinLateral(['foo'], 'sub');
    }

    public function testRawExpressionsInSelect(): void
    {
        $builder = $this->getBuilder();
        $builder->select(new Raw('substr(foo, 6)'))->from('users');
        $this->assertSame('select substr(foo, 6) from "users"', $builder->toSql());
    }

    public function testFindReturnsFirstResultByID(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select * from "users" where "id" = ? limit 1', [1], true, [])->returns([['foo' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->find(1);
        $this->assertEquals(['foo' => 'bar'], $results);
    }

    public function testFindAcceptsALoneExpression(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $connection->unprepared('create table users (id integer)');
        $connection->unprepared('insert into users values (1)');

        $this->assertSame(2, $connection->table('users')->find(1, new Raw('id + 1 as value'))->value);
    }

    public function testFindOrReturnsFirstResultByID(): void
    {
        $builder = $this->getMockQueryBuilder();
        $data = new stdClass;
        $columns = [];
        $builder->expects('get')->times(3)->resolves(function (array $requested) use (&$columns, $data): Collection {
            $columns[] = $requested;

            return count($columns) === 3 ? new Collection : new Collection([$data]);
        });

        $this->assertSame($data, $builder->findOr(1, fn (): string => 'callback result'));
        $this->assertSame($data, $builder->findOr(1, ['column'], fn (): string => 'callback result'));
        $this->assertSame('callback result', $builder->findOr(1, fn (): string => 'callback result'));
        $this->assertSame([['*'], ['column'], ['*']], $columns);
    }

    public function testFirstMethodReturnsFirstResult(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select * from "users" where "id" = ? limit 1', [1], true, [])->returns([['foo' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->first();
        $this->assertEquals(['foo' => 'bar'], $results);
    }

    public function testFirstOrFailMethodReturnsFirstResult(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select * from "users" where "id" = ? limit 1', [1], true, [])->returns([['foo' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->firstOrFail();
        $this->assertEquals(['foo' => 'bar'], $results);
    }

    public function testFirstOrFailMethodThrowsRecordNotFoundException(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select * from "users" where "id" = ? limit 1', [1], true, [])->returns([]);

        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [])->returns([]);

        $this->expectExceptionObject(new RecordNotFoundException('No record found for the given query.'));

        $builder->from('users')->where('id', '=', 1)->firstOrFail();
    }

    public function testPluckMethodGetsCollectionOfColumnValues(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['foo' => 'bar'], ['foo' => 'baz']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar'], ['foo' => 'baz']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->pluck('foo');
        $this->assertEquals(['bar', 'baz'], $results->all());

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['id' => 1, 'foo' => 'bar'], ['id' => 10, 'foo' => 'baz']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['id' => 1, 'foo' => 'bar'], ['id' => 10, 'foo' => 'baz']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->pluck('foo', 'id');
        $this->assertEquals([1 => 'bar', 10 => 'baz'], $results->all());
    }

    public function testPluckFetchesColumnDirectlyForPdoConnections(): void
    {
        $connection = $this->getConnection(connectionClass: PdoConnection::class);
        $builder = new Builder($connection, new Grammar($connection), new Processor);
        $connection->expects('select')->with('select "foo" from "users"', [], true, [PDO::FETCH_COLUMN])->returns(['bar', 'baz']);

        $this->assertSame(['bar', 'baz'], $builder->from('users')->pluck('foo')->all());
    }

    public function testPluckAvoidsDuplicateColumnSelection(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select "foo" from "users" where "id" = ?', [1], true, [])->returns([['foo' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->pluck('foo', 'foo');
        $this->assertEquals(['bar' => 'bar'], $results->all());
    }

    public function testReadMethodsMatchThoseOfABuilderSubclass(): void
    {
        $failure = new RuntimeException('The select failed.');

        $failSelect = function (Builder $query, Closure $read) use ($failure): void {
            $query->getConnection()->failure = $failure;

            try {
                $read($query);
                $this->fail('The select did not fail.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }

            $query->getConnection()->failure = null;
        };

        $reads = [
            'get' => fn (Builder $query) => $query->get()->all(),
            'get with columns' => fn (Builder $query) => [$query->get(['id', 'name'])->all(), $query->columns],
            'get with one column' => fn (Builder $query) => $query->get('id')->all(),
            'get with selected columns' => fn (Builder $query) => $query->select('name')->get(['id'])->all(),
            'get with a before query callback' => fn (Builder $query) => $query
                ->beforeQuery(fn (Builder $query) => $query->where('active', 1))->get()->all(),
            'get with an after query callback' => fn (Builder $query) => $query
                ->afterQuery(fn (Collection $rows) => $rows->reverse()->values())->get()->all(),
            'get with fetch arguments on the write connection' => fn (Builder $query) => $query
                ->fetchUsing(PDO::FETCH_NUM)->useWritePdo()->get()->all(),
            'get of an ID page' => fn (Builder $query) => $query
                ->orderBy('name')->forPageAfterId(2, 1)->prioritizeKeysetOrders()->get()->all(),
            'get after a failed select' => function (Builder $query) use ($failSelect): array {
                $failSelect($query, fn (Builder $query) => $query->get(['id']));

                return [$query->columns, $query->get()->all()];
            },
            'pluck' => fn (Builder $query) => $query->pluck('name')->all(),
            'pluck with a key' => fn (Builder $query) => $query->pluck('name', 'id')->all(),
            'pluck of an expression' => fn (Builder $query) => $query->pluck(new Raw('upper(name)'))->all(),
            'pluck of an ID page' => fn (Builder $query) => $query
                ->orderBy('name')->forPageAfterId(2, 1)->prioritizeKeysetOrders()->pluck('name')->all(),
            'pluck with a callback that adds a column' => fn (Builder $query) => $query
                ->beforeQuery(fn (Builder $query) => $query->addSelect('id'))->pluck('name')->all(),
            'pluck after a failed select' => function (Builder $query) use ($failSelect): array {
                $failSelect($query, fn (Builder $query) => $query->pluck('name'));

                return [$query->columns, $query->get()->all()];
            },
            'count' => fn (Builder $query) => [
                $query->selectRaw('? as flag', [1])->orderBy('name')->count(),
                $query->get()->all(),
            ],
            'max with a union' => fn (Builder $query) => $query->union($query->newQuery()->from('admins'))->max('id'),
            'count with a having' => fn (Builder $query) => $query->groupBy('role')->having('role', '>', 1)->count(),
            'pagination count' => fn (Builder $query) => [
                $query->select('name as label')->orderBy('name')->limit(5)->getCountForPagination(['name as label']),
                $query->get()->all(),
            ],
            'grouped pagination count' => fn (Builder $query) => $query->groupBy('role')->orderBy('role')->getCountForPagination(),
            'union pagination count' => fn (Builder $query) => $query
                ->union($query->newQuery()->from('admins'))->orderBy('id')->getCountForPagination(),
            'cursor' => fn (Builder $query) => $query->cursor()->all(),
            'cursor with an after query callback' => fn (Builder $query) => $query
                ->afterQuery(fn (Collection $rows) => $rows->where('id', 2))->cursor()->all(),
            'cursor with a callback added while reading' => function (Builder $query): array {
                $names = [];

                foreach ($query->cursor() as $row) {
                    $names[] = $row['name'];
                    $query->afterQuery(fn (Collection $rows) => $rows->map(fn (array $row) => ['name' => Str::upper($row['name'])]));
                }

                return $names;
            },
        ];

        $subclass = (new class($this->getRecordingConnection()) extends Builder {})::class;

        foreach ($reads as $name => $read) {
            $outcomes = [];

            // The base builder runs these steps itself; a subclass goes through every overridable method.
            foreach ([Builder::class, $subclass] as $class) {
                $query = (new $class($connection = $this->getRecordingConnection()))->from('users');

                $outcomes[] = [$read($query), $connection->statements, $query->columns];
            }

            $this->assertEquals($outcomes[1], $outcomes[0], $name);
        }
    }

    public function testFetchArgumentsApplyAgainAfterAReadThatIgnoresThem(): void
    {
        $reads = [
            'value' => fn (Builder $query) => $query->value('name'),
            'rawValue' => fn (Builder $query) => $query->rawValue('upper(name)'),
            'soleValue' => function (Builder $query): void {
                $query->getConnection()->rows = [['name' => 'taylor']];
                $query->soleValue('name');
            },
            'pluck' => fn (Builder $query) => $query->pluck('name', 'id'),
            'aggregate' => fn (Builder $query) => $query->count(),
            'getCountForPagination' => fn (Builder $query) => $query->getCountForPagination(),
        ];

        foreach ($reads as $name => $read) {
            $query = (new Builder($connection = $this->getRecordingConnection()))->from('users')->fetchUsing(PDO::FETCH_NUM);

            $read($query);
            $query->get();

            $this->assertSame([[], [PDO::FETCH_NUM]], array_column($connection->statements, 4), $name);
        }
    }

    public function testReadMethodsCallTheMethodsABuilderSubclassOverrides(): void
    {
        $query = new class($this->getRecordingConnection()) extends Builder {
            /**
             * The overridden methods called, in order. Static, as clones of the query make some of the calls.
             *
             * @var list<string>
             */
            public static array $called = [];

            protected function onceWithColumns(array $columns, callable $callback): mixed
            {
                self::$called[] = __FUNCTION__;

                return parent::onceWithColumns($columns, $callback);
            }

            protected function runSelect(): array
            {
                self::$called[] = __FUNCTION__;

                return parent::runSelect();
            }

            public function toSql(): string
            {
                self::$called[] = __FUNCTION__;

                return parent::toSql();
            }

            public function cloneWithout(array $properties): static
            {
                self::$called[] = __FUNCTION__;

                return parent::cloneWithout($properties);
            }

            public function cloneWithoutBindings(array $except): static
            {
                self::$called[] = __FUNCTION__;

                return parent::cloneWithoutBindings($except);
            }

            public function applyAfterQueryCallbacks(Collection $result): Collection
            {
                self::$called[] = __FUNCTION__;

                return parent::applyAfterQueryCallbacks($result);
            }
        };

        $query->from('users');
        $select = ['onceWithColumns', 'runSelect', 'toSql', 'applyAfterQueryCallbacks'];

        $reads = [
            [fn () => $query->get(), $select],
            [fn () => $query->pluck('name'), $select],
            [fn () => $query->count(), ['cloneWithout', 'cloneWithoutBindings', ...$select]],
            [fn () => $query->getCountForPagination(), ['cloneWithout', 'cloneWithoutBindings', ...$select]],
            [fn () => $query->cursor()->all(), ['toSql', 'applyAfterQueryCallbacks', 'applyAfterQueryCallbacks']],
        ];

        foreach ($reads as [$read, $expected]) {
            $query::$called = [];
            $read();

            $this->assertSame($expected, $query::$called);
        }
    }

    public function testImplode(): void
    {
        // Test without glue.
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['foo' => 'bar'], ['foo' => 'baz']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar'], ['foo' => 'baz']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->implode('foo');
        $this->assertSame('barbaz', $results);

        // Test with glue.
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['foo' => 'bar'], ['foo' => 'baz']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar'], ['foo' => 'baz']])->resolves(function ($query, $results) {
            return $results;
        });
        $results = $builder->from('users')->where('id', '=', 1)->implode('foo', ',');
        $this->assertSame('bar,baz', $results);
    }

    public function testValueMethodReturnsSingleColumn(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select "foo" from "users" where "id" = ? limit 1', [1], true, [])->returns([['foo' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['foo' => 'bar']])->returns([['foo' => 'bar']]);
        $results = $builder->from('users')->where('id', '=', 1)->value('foo');
        $this->assertSame('bar', $results);
    }

    public function testRawValueMethodReturnsSingleColumn(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select UPPER("foo") from "users" where "id" = ? limit 1', [1], true, [])->returns([['UPPER("foo")' => 'BAR']]);
        $builder->getProcessor()->expects('processSelect')->with(Argument::same($builder), [['UPPER("foo")' => 'BAR']])->returns([['UPPER("foo")' => 'BAR']]);
        $results = $builder->from('users')->where('id', '=', 1)->rawValue('UPPER("foo")');
        $this->assertSame('BAR', $results);
    }

    public function testAggregateFunctions(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $results = $builder->from('users')->count();
        $this->assertEquals(1, $results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select exists(select * from "users") as "exists"', [], true)->returns([['exists' => 1]]);
        $results = $builder->from('users')->exists();
        $this->assertTrue($results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select exists(select * from "users") as "exists"', [], true)->returns([['exists' => 0]]);
        $results = $builder->from('users')->doesntExist();
        $this->assertTrue($results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select max("id") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $results = $builder->from('users')->max('id');
        $this->assertEquals(1, $results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select min("id") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $results = $builder->from('users')->min('id');
        $this->assertEquals(1, $results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select sum("id") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $results = $builder->from('users')->sum('id');
        $this->assertEquals(1, $results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select avg("id") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $results = $builder->from('users')->avg('id');
        $this->assertEquals(1, $results);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select avg("id") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $results = $builder->from('users')->average('id');
        $this->assertEquals(1, $results);
    }

    public function testExistsOr(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['exists' => 1]]);
        $results = $builder->from('users')->doesntExistOr(function (): int {
            return 123;
        });
        $this->assertSame(123, $results);
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['exists' => 0]]);
        $results = $builder->from('users')->doesntExistOr(function (): never {
            throw new RuntimeException;
        });
        $this->assertTrue($results);
    }

    public function testDoesntExistsOr(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['exists' => 0]]);
        $results = $builder->from('users')->existsOr(function (): int {
            return 123;
        });
        $this->assertSame(123, $results);
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->returns([['exists' => 1]]);
        $results = $builder->from('users')->existsOr(function (): never {
            throw new RuntimeException;
        });
        $this->assertTrue($results);
    }

    public function testAggregateResetFollowedByGet(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getConnection()->expects('select')->with('select sum("id") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 2]]);
        $builder->getConnection()->expects('select')->with('select "column1", "column2" from "users"', [], true, [])->returns([['column1' => 'foo', 'column2' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->times(3)->resolves(function (Builder $builder, array $results): array {
            return $results;
        });
        $builder->from('users')->select('column1', 'column2');
        $count = $builder->count();
        $this->assertEquals(1, $count);
        $sum = $builder->sum('id');
        $this->assertEquals(2, $sum);
        $result = $builder->get();
        $this->assertEquals([['column1' => 'foo', 'column2' => 'bar']], $result->all());
    }

    public function testAggregateResetFollowedBySelectGet(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select count("column1") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getConnection()->expects('select')->with('select "column2", "column3" from "users"', [], true, [])->returns([['column2' => 'foo', 'column3' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->times(2)->resolves(function (Builder $builder, array $results): array {
            return $results;
        });
        $builder->from('users');
        $count = $builder->count('column1');
        $this->assertEquals(1, $count);
        $result = $builder->select('column2', 'column3')->get();
        $this->assertEquals([['column2' => 'foo', 'column3' => 'bar']], $result->all());
    }

    public function testAggregateResetFollowedByGetWithColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select count("column1") as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getConnection()->expects('select')->with('select "column2", "column3" from "users"', [], true, [])->returns([['column2' => 'foo', 'column3' => 'bar']]);
        $builder->getProcessor()->expects('processSelect')->times(2)->resolves(function (Builder $builder, array $results): array {
            return $results;
        });
        $builder->from('users');
        $count = $builder->count('column1');
        $this->assertEquals(1, $count);
        $result = $builder->get(['column2', 'column3']);
        $this->assertEquals([['column2' => 'foo', 'column3' => 'bar']], $result->all());
    }

    public function testAggregateWithSubSelect(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select count(*) as "aggregate" from "users"', [], true, [])->returns([['aggregate' => 1]]);
        $builder->getProcessor()->expects('processSelect')->resolves(function ($builder, $results) {
            return $results;
        });
        $builder->from('users')->selectSub(function ($query) {
            $query->from('posts')->select('foo', 'bar')->where('title', 'foo');
        }, 'post');
        $count = $builder->count();
        $this->assertEquals(1, $count);
        $this->assertSame('(select "foo", "bar" from "posts" where "title" = ?) as "post"', $builder->getGrammar()->getValue($builder->columns[0]));
        $this->assertEquals(['foo'], $builder->getBindings());
    }

    public function testSubqueriesBindings(): void
    {
        $builder = $this->getBuilder();
        $second = $this->getBuilder()->select('*')->from('users')->orderByRaw('id = ?', 2);
        $third = $this->getBuilder()->select('*')->from('users')->where('id', 3)->groupBy('id')->having('id', '!=', 4);
        $builder->groupBy('a')->having('a', '=', 1)->union($second)->union($third);
        $this->assertEquals([0 => 1, 1 => 2, 2 => 3, 3 => 4], $builder->getBindings());

        $builder = $this->getBuilder()->select('*')->from('users')->where('email', '=', function ($q) {
            $q->select(new Raw('max(id)'))
                ->from('users')->where('email', '=', 'bar')
                ->orderByRaw('email like ?', '%.com')
                ->groupBy('id')->having('id', '=', 4);
        })->orWhere('id', '=', 'foo')->groupBy('id')->having('id', '=', 5);
        $this->assertEquals([0 => 'bar', 1 => 4, 2 => '%.com', 3 => 'foo', 4 => 5], $builder->getBindings());
    }

    public function testInsertMethod(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('insert')->with('insert into "users" ("email") values (?)', ['foo'])->returns(true);
        $result = $builder->from('users')->insert(['email' => 'foo']);
        $this->assertTrue($result);
    }

    public function testRecordBindingsAreCastTheSameWithAndWithoutTheCastMethod(): void
    {
        $records = [
            ['email' => 'foo', 'status' => StringStatus::Draft, 'stage' => NonBackedStatus::pending, 'created_at' => new Raw('now()')],
            ['email' => 'bar', 'status' => IntegerStatus::Done, 'stage' => null, 'created_at' => new Raw('now()')],
        ];
        $values = '(now(), ?, ?, ?), (now(), ?, ?, ?)';
        $bindings = ['foo', 'pending', 'draft', 'bar', null, 2];

        // Builder casts record values in place; a subclass calls cleanBindings() and castBinding() for them.
        $plain = $this->getPostgresBuilder();
        $base = $this->getPostgresBuilder();
        $checked = new class($base->connection, $base->grammar, $base->processor) extends Builder {};

        foreach ([$plain, $checked] as $builder) {
            $builder->getConnection()->expects('insert')
                ->with('insert into "users" ("created_at", "email", "stage", "status") values ' . $values, $bindings)
                ->returns(true);
            $builder->getConnection()->expects('affectingStatement')
                ->with('insert into "users" ("created_at", "email", "stage", "status") values ' . $values . ' on conflict ("email") do update set "status" = "excluded"."status", "stage" = ?', [...$bindings, 'draft'])
                ->returns(2);

            $this->assertTrue($builder->from('users')->insert($records));
            $this->assertSame(2, $builder->from('users')->upsert($records, 'email', ['status', 'stage' => StringStatus::Draft]));
        }
    }

    public function testInsertUsingMethod(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "table1" ("foo") select "bar" from "table2" where "foreign_id" = ?', [5])->returns(1);

        $result = $builder->from('table1')->insertUsing(
            ['foo'],
            function (Builder $query) {
                $query->select(['bar'])->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testInsertUsingWithEmptyColumns(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "table1" select * from "table2" where "foreign_id" = ?', [5])->returns(1);

        $result = $builder->from('table1')->insertUsing(
            [],
            function (Builder $query) {
                $query->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testInsertUsingInvalidSubquery(): void
    {
        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->from('table1')->insertUsing(['foo'], ['bar']);
    }

    public function testInsertOrIgnoreMethod(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support'));
        $builder = $this->getBuilder();
        $builder->from('users')->insertOrIgnore(['email' => 'foo']);
    }

    public function testMySqlInsertOrIgnoreMethod(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert ignore into `users` (`email`) values (?)', ['foo'])->returns(1);
        $result = $builder->from('users')->insertOrIgnore(['email' => 'foo']);
        $this->assertEquals(1, $result);
    }

    public function testPostgresInsertOrIgnoreMethod(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "users" ("email") values (?) on conflict do nothing', ['foo'])->returns(1);
        $result = $builder->from('users')->insertOrIgnore(['email' => 'foo']);
        $this->assertEquals(1, $result);
    }

    public function testSQLiteInsertOrIgnoreMethod(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert or ignore into "users" ("email") values (?)', ['foo'])->returns(1);
        $result = $builder->from('users')->insertOrIgnore(['email' => 'foo']);
        $this->assertEquals(1, $result);
    }

    public function testInsertReturningMethod(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support'));
        $builder = $this->getBuilder();
        $this->assertFalse($builder->getGrammar()->supportsInsertReturning());
        $builder->from('users')->insertReturning(['email' => 'foo']);
    }

    public function testInsertReturningMethodWithEmptyValues(): void
    {
        $builder = $this->getPostgresBuilder();
        $result = $builder->from('users')->insertReturning([]);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertTrue($result->isEmpty());
    }

    public function testInsertReturningWithEmptyReturningColumns(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The returning columns must not be empty.'));
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->insertReturning(['email' => 'foo'], []);
    }

    public function testPostgresInsertReturningMethod(): void
    {
        $builder = $this->getPostgresBuilder();
        $this->assertTrue($builder->getGrammar()->supportsInsertReturning());
        $builder->getConnection()->expects('recordsHaveBeenModified');
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?) returning "id", "name"',
            ['foo']
        )->returns([['id' => 1, 'name' => 'Foo']]);
        $result = $builder->from('users')->insertReturning(['email' => 'foo'], ['id', 'name']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertEquals([['id' => 1, 'name' => 'Foo']], $result->all());
    }

    public function testPostgresInsertReturningMethodWithMultipleRecords(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified');
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email", "name") values (?, ?), (?, ?) returning *',
            ['foo', 'Foo', 'bar', 'Bar']
        )->returns([['id' => 1, 'email' => 'foo', 'name' => 'Foo'], ['id' => 2, 'email' => 'bar', 'name' => 'Bar']]);
        $result = $builder->from('users')->insertReturning([
            ['name' => 'Foo', 'email' => 'foo'],
            ['email' => 'bar', 'name' => 'Bar'],
        ]);
        $this->assertEquals([['id' => 1, 'email' => 'foo', 'name' => 'Foo'], ['id' => 2, 'email' => 'bar', 'name' => 'Bar']], $result->all());
    }

    public function testSqliteInsertReturningMethod(): void
    {
        $builder = $this->getSQLiteBuilder();
        $this->assertTrue($builder->getGrammar()->supportsInsertReturning());
        $builder->getConnection()->expects('recordsHaveBeenModified');
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?) returning "id"',
            ['foo']
        )->returns([['id' => 1]]);
        $result = $builder->from('users')->insertReturning(['email' => 'foo'], ['id']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertEquals([['id' => 1]], $result->all());
    }

    public function testMySqlInsertReturningMethod(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support'));
        $builder = $this->getMySqlBuilder();
        $this->assertFalse($builder->getGrammar()->supportsInsertReturning());
        $builder->from('users')->insertReturning(['email' => 'foo']);
    }

    public function testMariaDbInsertReturningMethod(): void
    {
        $builder = $this->getMariaDbBuilder();
        $this->assertTrue($builder->getGrammar()->supportsInsertReturning());
        $builder->getConnection()->expects('recordsHaveBeenModified');
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into `users` (`email`) values (?) returning `id`',
            ['foo']
        )->returns([['id' => 1]]);
        $result = $builder->from('users')->insertReturning(['email' => 'foo'], ['id']);
        $this->assertEquals([['id' => 1]], $result->all());
    }

    public function testInsertOrIgnoreReturningMethod(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support insert or ignore with returning'));
        $builder = $this->getBuilder();
        $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo']);
    }

    public function testInsertOrIgnoreReturningMethodWithEmptyValues(): void
    {
        $builder = $this->getPostgresBuilder();
        $result = $builder->from('users')->insertOrIgnoreReturning([]);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertTrue($result->isEmpty());
    }

    public function testMySqlInsertOrIgnoreReturningMethod(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support insert or ignore with returning'));
        $builder = $this->getMySqlBuilder();
        $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo']);
    }

    public function testMariaDbInsertOrIgnoreReturningMethod(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert ignore into `users` (`email`) values (?) returning `id`',
            ['foo']
        )->returns([['id' => 1]]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], ['id']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1]], $result->all());
    }

    public function testMariaDbInsertOrIgnoreReturningMethodWithMultipleRecords(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert ignore into `users` (`email`, `name`) values (?, ?), (?, ?) returning *',
            ['foo', 'Foo', 'bar', 'Bar']
        )->returns([['id' => 1, 'email' => 'foo', 'name' => 'Foo']]);
        $result = $builder->from('users')->insertOrIgnoreReturning([
            ['name' => 'Foo', 'email' => 'foo'],
            ['email' => 'bar', 'name' => 'Bar'],
        ]);
        $this->assertSame([['id' => 1, 'email' => 'foo', 'name' => 'Foo']], $result->all());
    }

    public function testMariaDbInsertOrIgnoreReturningMethodWithUniqueByColumn(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support unique columns'));
        $builder = $this->getMariaDbBuilder();
        $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], ['id'], 'email');
    }

    public function testPostgresInsertOrIgnoreReturningMethod(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?) on conflict do nothing returning "id"',
            ['foo']
        )->returns([['id' => 1]]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], ['id']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1]], $result->all());
    }

    public function testPostgresInsertOrIgnoreReturningMethodWithUniqueByColumn(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email", "name") values (?, ?) on conflict ("email") do nothing returning *',
            ['foo', 'bar']
        )->returns([['id' => 1, 'email' => 'foo', 'name' => 'bar']]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo', 'name' => 'bar'], ['*'], 'email');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1, 'email' => 'foo', 'name' => 'bar']], $result->all());
    }

    public function testPostgresInsertOrIgnoreReturningMethodWithUniqueByColumns(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email", "name") values (?, ?) on conflict ("email", "name") do nothing returning *',
            ['foo', 'bar']
        )->returns([['id' => 1, 'email' => 'foo', 'name' => 'bar']]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo', 'name' => 'bar'], ['*'], ['email', 'name']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1, 'email' => 'foo', 'name' => 'bar']], $result->all());
    }

    public function testPostgresInsertOrIgnoreReturningMethodWithMultipleRecords(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?), (?) on conflict do nothing returning "id", "email"',
            ['foo', 'bar']
        )->returns([['id' => 1, 'email' => 'foo']]);
        $result = $builder->from('users')->insertOrIgnoreReturning(
            [['email' => 'foo'], ['email' => 'bar']],
            ['id', 'email']
        );
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1, 'email' => 'foo']], $result->all());
    }

    public function testSqliteInsertOrIgnoreReturningMethod(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?) on conflict do nothing returning "id"',
            ['foo']
        )->returns([['id' => 1]]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], ['id']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1]], $result->all());
    }

    public function testSqliteInsertOrIgnoreReturningMethodWithUniqueByColumn(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email", "name") values (?, ?) on conflict ("email") do nothing returning *',
            ['foo', 'bar']
        )->returns([['id' => 1, 'email' => 'foo', 'name' => 'bar']]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo', 'name' => 'bar'], ['*'], 'email');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1, 'email' => 'foo', 'name' => 'bar']], $result->all());
    }

    public function testSqliteInsertOrIgnoreReturningMethodWithUniqueByColumns(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email", "name") values (?, ?) on conflict ("email", "name") do nothing returning *',
            ['foo', 'bar']
        )->returns([['id' => 1, 'email' => 'foo', 'name' => 'bar']]);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo', 'name' => 'bar'], ['*'], ['email', 'name']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1, 'email' => 'foo', 'name' => 'bar']], $result->all());
    }

    public function testSqliteInsertOrIgnoreReturningMethodWithMultipleRecords(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?), (?) on conflict do nothing returning "id", "email"',
            ['foo', 'bar']
        )->returns([['id' => 1, 'email' => 'foo']]);
        $result = $builder->from('users')->insertOrIgnoreReturning(
            [['email' => 'foo'], ['email' => 'bar']],
            ['id', 'email']
        );
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame([['id' => 1, 'email' => 'foo']], $result->all());
    }

    public function testInsertOrIgnoreReturningWithEmptyUniqueByArray(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The unique columns must not be empty.'));
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], ['*'], []);
    }

    public function testInsertOrIgnoreReturningWithEmptyUniqueByString(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The unique columns must not be empty.'));
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], ['*'], '');
    }

    public function testInsertOrIgnoreReturningWithEmptyReturning(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The returning columns must not be empty.'));
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo'], []);
    }

    public function testInsertOrIgnoreReturningDoesNotMarkRecordsModifiedWhenNoRowsWereInserted(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "users" ("email") values (?) on conflict do nothing returning *',
            ['foo']
        )->returns([]);
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(false);
        $result = $builder->from('users')->insertOrIgnoreReturning(['email' => 'foo']);
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertTrue($result->isEmpty());
    }

    public function testInsertOrIgnoreReturningRunsBeforeQueryCallbacks(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('recordsHaveBeenModified')->with(true);
        $builder->getConnection()->expects('selectFromWriteConnection')->with(
            'insert into "members" ("email") values (?) on conflict do nothing returning *',
            ['foo']
        )->returns([['email' => 'foo']]);

        $result = $builder->from('users')
            ->beforeQuery(fn (Builder $query) => $query->from('members'))
            ->insertOrIgnoreReturning(['email' => 'foo']);

        $this->assertSame([['email' => 'foo']], $result->all());
    }

    public function testInsertOrIgnoreUsingMethod(): void
    {
        $this->expectExceptionObject(new RuntimeException('does not support'));
        $builder = $this->getBuilder();
        $builder->from('users')->insertOrIgnoreUsing(['email' => 'foo'], 'bar');
    }

    public function testMySqlInsertOrIgnoreUsingMethod(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert ignore into `table1` (`foo`) select `bar` from `table2` where `foreign_id` = ?', [0 => 5])->returns(1);

        $result = $builder->from('table1')->insertOrIgnoreUsing(
            ['foo'],
            function (Builder $query): void {
                $query->select(['bar'])->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testMySqlInsertOrIgnoreUsingWithEmptyColumns(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert ignore into `table1` select * from `table2` where `foreign_id` = ?', [0 => 5])->returns(1);

        $result = $builder->from('table1')->insertOrIgnoreUsing(
            [],
            function (Builder $query): void {
                $query->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testMySqlInsertOrIgnoreUsingInvalidSubquery(): void
    {
        $this->expectException(TypeError::class);
        $builder = $this->getMySqlBuilder();
        $builder->from('table1')->insertOrIgnoreUsing(['foo'], ['bar']);
    }

    public function testPostgresInsertOrIgnoreUsingMethod(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "table1" ("foo") select "bar" from "table2" where "foreign_id" = ? on conflict do nothing', [5])->returns(1);

        $result = $builder->from('table1')->insertOrIgnoreUsing(
            ['foo'],
            function (Builder $query) {
                $query->select(['bar'])->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testPostgresInsertOrIgnoreUsingWithEmptyColumns(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "table1" select * from "table2" where "foreign_id" = ? on conflict do nothing', [5])->returns(1);

        $result = $builder->from('table1')->insertOrIgnoreUsing(
            [],
            function (Builder $query) {
                $query->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testPostgresInsertOrIgnoreUsingInvalidSubquery(): void
    {
        $this->expectException(TypeError::class);
        $builder = $this->getPostgresBuilder();
        $builder->from('table1')->insertOrIgnoreUsing(['foo'], ['bar']);
    }

    public function testSQLiteInsertOrIgnoreUsingMethod(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert or ignore into "table1" ("foo") select "bar" from "table2" where "foreign_id" = ?', [5])->returns(1);

        $result = $builder->from('table1')->insertOrIgnoreUsing(
            ['foo'],
            function (Builder $query): void {
                $query->select(['bar'])->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testSQLiteInsertOrIgnoreUsingWithEmptyColumns(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert or ignore into "table1" select * from "table2" where "foreign_id" = ?', [5])->returns(1);

        $result = $builder->from('table1')->insertOrIgnoreUsing(
            [],
            function (Builder $query): void {
                $query->from('table2')->where('foreign_id', '=', 5);
            }
        );

        $this->assertEquals(1, $result);
    }

    public function testSQLiteInsertOrIgnoreUsingInvalidSubquery(): void
    {
        $this->expectException(TypeError::class);
        $builder = $this->getSQLiteBuilder();
        $builder->from('table1')->insertOrIgnoreUsing(['foo'], ['bar']);
    }

    public function testInsertGetIdMethod(): void
    {
        $builder = $this->getBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into "users" ("email") values (?)', ['foo'], 'id')->returns(1);
        $result = $builder->from('users')->insertGetId(['email' => 'foo'], 'id');
        $this->assertEquals(1, $result);
    }

    public function testInsertGetIdMethodRemovesExpressions(): void
    {
        $builder = $this->getBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into "users" ("email", "bar") values (?, bar)', ['foo'], 'id')->returns(1);
        $result = $builder->from('users')->insertGetId(['email' => 'foo', 'bar' => new Raw('bar')], 'id');
        $this->assertEquals(1, $result);
    }

    public function testInsertGetIdWithEmptyValues(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into `users` () values ()', [], null);
        $builder->from('users')->insertGetId([]);

        $builder = $this->getPostgresBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into "users" default values returning "id"', [], null);
        $builder->from('users')->insertGetId([]);

        $builder = $this->getSQLiteBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into "users" default values', [], null);
        $builder->from('users')->insertGetId([]);
    }

    public function testInsertMethodRespectsRawBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('insert')->with('insert into "users" ("email") values (CURRENT TIMESTAMP)', [])->returns(true);
        $result = $builder->from('users')->insert(['email' => new Raw('CURRENT TIMESTAMP')]);
        $this->assertTrue($result);
    }

    public function testMultipleInsertsWithExpressionValues(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('insert')->with('insert into "users" ("email") values (UPPER(\'Foo\')), (LOWER(\'Foo\'))', [])->returns(true);
        $result = $builder->from('users')->insert([['email' => new Raw("UPPER('Foo')")], ['email' => new Raw("LOWER('Foo')")]]);
        $this->assertTrue($result);
    }

    public function testUpdateMethod(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where "id" = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` set `email` = ?, `name` = ? where `id` = ? order by `foo` desc limit 5', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->orderBy('foo', 'desc')->limit(5)->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpsertMethod(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('getConfig')->with('use_upsert_alias')->returns(false);
        $builder->getConnection()->expects('affectingStatement')->with('insert into `users` (`email`, `name`) values (?, ?), (?, ?) on duplicate key update `email` = values(`email`), `name` = values(`name`)', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email');
        $this->assertEquals(2, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('getConfig')->with('use_upsert_alias')->returns(true);
        $builder->getConnection()->expects('affectingStatement')->with('insert into `users` (`email`, `name`) values (?, ?), (?, ?) as hypervel_upsert_alias on duplicate key update `email` = `hypervel_upsert_alias`.`email`, `name` = `hypervel_upsert_alias`.`name`', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email');
        $this->assertEquals(2, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "users" ("email", "name") values (?, ?), (?, ?) on conflict ("email") do update set "email" = "excluded"."email", "name" = "excluded"."name"', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email');
        $this->assertEquals(2, $result);

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "users" ("email", "name") values (?, ?), (?, ?) on conflict ("email") do update set "email" = "excluded"."email", "name" = "excluded"."name"', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email');
        $this->assertEquals(2, $result);
    }

    public function testUpsertMethodWithUpdateColumns(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('getConfig')->with('use_upsert_alias')->returns(false);
        $builder->getConnection()->expects('affectingStatement')->with('insert into `users` (`email`, `name`) values (?, ?), (?, ?) on duplicate key update `name` = values(`name`)', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email', ['name']);
        $this->assertEquals(2, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('getConfig')->with('use_upsert_alias')->returns(true);
        $builder->getConnection()->expects('affectingStatement')->with('insert into `users` (`email`, `name`) values (?, ?), (?, ?) as hypervel_upsert_alias on duplicate key update `name` = `hypervel_upsert_alias`.`name`', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email', ['name']);
        $this->assertEquals(2, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "users" ("email", "name") values (?, ?), (?, ?) on conflict ("email") do update set "name" = "excluded"."name"', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email', ['name']);
        $this->assertEquals(2, $result);

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "users" ("email", "name") values (?, ?), (?, ?) on conflict ("email") do update set "name" = "excluded"."name"', ['foo', 'bar', 'foo2', 'bar2'])->returns(2);
        $result = $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar'], ['name' => 'bar2', 'email' => 'foo2']], 'email', ['name']);
        $this->assertEquals(2, $result);
    }

    public function testUpsertMethodWithEmptyUniqueByArray(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The unique columns must not be empty.'));
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar']], []);
    }

    public function testUpsertMethodWithEmptyUniqueByString(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The unique columns must not be empty.'));
        $builder = $this->getPostgresBuilder();
        $builder->from('users')->upsert([['email' => 'foo', 'name' => 'bar']], '');
    }

    public function testUpdateMethodWithJoins(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with('update "users" inner join "orders" on "users"."id" = "orders"."user_id" set "email" = ?, "name" = ? where "users"."id" = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', '=', 1)->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with('update "users" inner join "orders" on "users"."id" = "orders"."user_id" and "users"."id" = ? set "email" = ?, "name" = ?', [1, 'foo', 'bar'])->returns(1);
        $result = $builder->from('users')->join('orders', function ($join) {
            $join->on('users.id', '=', 'orders.user_id')
                ->where('users.id', '=', 1);
        })->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateMethodWithJoinsOnMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` inner join `orders` on `users`.`id` = `orders`.`user_id` set `email` = ?, `name` = ? where `users`.`id` = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', '=', 1)->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` inner join `orders` on `users`.`id` = `orders`.`user_id` and `users`.`id` = ? set `email` = ?, `name` = ?', [1, 'foo', 'bar'])->returns(1);
        $result = $builder->from('users')->join('orders', function ($join) {
            $join->on('users.id', '=', 'orders.user_id')
                ->where('users.id', '=', 1);
        })->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateMethodWithJoinsOnSQLite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where "rowid" in (select "users"."rowid" from "users" where "users"."id" > ? order by "id" asc limit 3)', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->where('users.id', '>', 1)->limit(3)->oldest('id')->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where "rowid" in (select "users"."rowid" from "users" inner join "orders" on "users"."id" = "orders"."user_id" where "users"."id" = ?)', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', '=', 1)->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where "rowid" in (select "users"."rowid" from "users" inner join "orders" on "users"."id" = "orders"."user_id" and "users"."id" = ?)', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', function ($join) {
            $join->on('users.id', '=', 'orders.user_id')
                ->where('users.id', '=', 1);
        })->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" as "u" set "email" = ?, "name" = ? where "rowid" in (select "u"."rowid" from "users" as "u" inner join "orders" as "o" on "u"."id" = "o"."user_id")', ['foo', 'bar'])->returns(1);
        $result = $builder->from('users as u')->join('orders as o', 'u.id', '=', 'o.user_id')->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateMethodWithoutJoinsOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where "id" = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->update(['users.email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where "id" = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->selectRaw('?', ['ignore'])->update(['users.email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users"."users" set "email" = ?, "name" = ? where "id" = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users.users')->where('id', '=', 1)->selectRaw('?', ['ignore'])->update(['users.users.email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateMethodWithJoinsOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "orders" on "users"."id" = "orders"."user_id" where "users"."id" = ?)', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', '=', 1)->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "orders" on "users"."id" = "orders"."user_id" and "users"."id" = ?)', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', function ($join) {
            $join->on('users.id', '=', 'orders.user_id')
                ->where('users.id', '=', 1);
        })->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "orders" on "users"."id" = "orders"."user_id" and "users"."id" = ? where "name" = ?)', ['foo', 'bar', 1, 'baz'])->returns(1);
        $result = $builder->from('users')
            ->join('orders', function ($join) {
                $join->on('users.id', '=', 'orders.user_id')
                    ->where('users.id', '=', 1);
            })->where('name', 'baz')
            ->update(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    #[DataProvider('rawSourcesForLimitedWrites')]
    public function testUpdateWithRawSourceAndLimit(string $database, ?string $alias, string $source, string $rowIdentifier, string $selection, bool $withJoin = false): void
    {
        $builder = $database === 'Postgres' ? $this->getPostgresBuilder('prefix_') : $this->getSQLiteBuilder('prefix_');
        $builder->from(new Raw('"prefix_users"'), $alias);
        $join = '';

        if ($withJoin) {
            $builder->join('profiles', 'profiles.user_id', '=', ($alias ?? 'users') . '.id');
            $join = ' inner join "prefix_profiles" on "prefix_profiles"."user_id" = "prefix_target"."id"';
        }

        if ($withJoin && $alias === null) {
            $this->expectException(InvalidArgumentException::class);
        } else {
            $builder->getConnection()->expects('update')->with(
                'update ' . $source . ' set "email" = ? where ' . $rowIdentifier . ' in (select ' . $selection . ' from ' . $source . $join . ' where "active" = ? limit 1)',
                ['new@example.com', 1],
            )->returns(1);
        }

        $this->assertSame(1, $builder->where('active', 1)->limit(1)->update(['email' => 'new@example.com']));
    }

    /**
     * Provide opaque and explicitly aliased sources for limited writes with and without joins.
     */
    public static function rawSourcesForLimitedWrites(): array
    {
        return [
            'Postgres opaque source' => ['Postgres', null, '"prefix_users"', '("tableoid", "ctid")', '"tableoid", "ctid"'],
            'Postgres explicit alias' => ['Postgres', 'target', '"prefix_users" as "prefix_target"', '("tableoid", "ctid")', '"prefix_target"."tableoid", "prefix_target"."ctid"'],
            'SQLite opaque source' => ['SQLite', null, '"prefix_users"', '"rowid"', '"rowid"'],
            'SQLite explicit alias' => ['SQLite', 'target', '"prefix_users" as "prefix_target"', '"rowid"', '"prefix_target"."rowid"'],
            'Postgres opaque source with join' => ['Postgres', null, '"prefix_users"', '("tableoid", "ctid")', '"tableoid", "ctid"', true],
            'Postgres explicit alias with join' => ['Postgres', 'target', '"prefix_users" as "prefix_target"', '("tableoid", "ctid")', '"prefix_target"."tableoid", "prefix_target"."ctid"', true],
            'SQLite opaque source with join' => ['SQLite', null, '"prefix_users"', '"rowid"', '"rowid"', true],
            'SQLite explicit alias with join' => ['SQLite', 'target', '"prefix_users" as "prefix_target"', '"rowid"', '"prefix_target"."rowid"', true],
        ];
    }

    public function testUpdateFromMethodWithJoinsOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? from "orders" where "users"."id" = ? and "users"."id" = "orders"."user_id"', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', '=', 1)->updateFrom(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? from "orders" where "users"."id" = "orders"."user_id" and "users"."id" = ?', ['foo', 'bar', 1])->returns(1);
        $result = $builder->from('users')->join('orders', function ($join) {
            $join->on('users.id', '=', 'orders.user_id')
                ->where('users.id', '=', 1);
        })->updateFrom(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ?, "name" = ? from "orders" where "name" = ? and "users"."id" = "orders"."user_id" and "users"."id" = ?', ['foo', 'bar', 'baz', 1])->returns(1);
        $result = $builder->from('users')
            ->join('orders', function ($join) {
                $join->on('users.id', '=', 'orders.user_id')
                    ->where('users.id', '=', 1);
            })->where('name', 'baz')
            ->updateFrom(['email' => 'foo', 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateFromWithJoinedSubqueryBindingsOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with(
            'update "users" as "target" set "email" = ?, "options" = jsonb_set("target"."options"::jsonb, \'{"enabled"}\', ?) from (select ? as marker) as "first", (select ? as marker) as "second", (select ? as marker) as "third" where "target"."name" = ? and "first"."marker" = ? and "second"."marker" = ?',
            ['after', 'true', 7, 9, 11, 'before', 8, 10],
        )->returns(1);

        $builder->from('users', 'target')
            ->joinSub($this->getPostgresBuilder()->selectRaw('? as marker', [7]), 'first', function (JoinClause $join): void {
                $join->where('first.marker', 8);
            })
            ->joinSub($this->getPostgresBuilder()->selectRaw('? as marker', [9]), 'second', function (JoinClause $join): void {
                $join->where('second.marker', 10);
            })
            ->crossJoinSub($this->getPostgresBuilder()->selectRaw('? as marker', [11]), 'third')
            ->where('target.name', 'before');

        $this->assertSame(1, $builder->updateFrom(['email' => 'after', 'options->enabled' => true]));
        $this->assertSame([7, 8, 9, 10, 11, 'before'], $builder->getBindings());
    }

    public function testUpdateMethodRespectsRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = foo, "name" = ? where "id" = ?', ['bar', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->update(['email' => new Raw('foo'), 'name' => 'bar']);
        $this->assertEquals(1, $result);
    }

    public function testUpdateMethodWorksWithQueryAsValue(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "credits" = (select sum(credits) from "transactions" where "transactions"."user_id" = "users"."id" and "type" = ?) where "id" = ?', ['foo', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->update(['credits' => $this->getBuilder()->from('transactions')->selectRaw('sum(credits)')->whereColumn('transactions.user_id', 'users.id')->where('type', 'foo')]);

        $this->assertEquals(1, $result);

        $builder = $this->getBuilder();
        $subquery = new EloquentBuilder(
            $this->getBuilder()
                ->from('transactions')
                ->selectRaw('sum(credits)')
                ->whereColumn('transactions.user_id', 'users.id')
                ->where('type', 'foo')
        );
        $builder->getConnection()->expects('update')->with('update "users" set "credits" = (select sum(credits) from "transactions" where "transactions"."user_id" = "users"."id" and "type" = ?) where "id" = ?', ['foo', 1])->returns(1);
        $result = $builder->from('users')->where('id', '=', 1)->update(['credits' => $subquery]);

        $this->assertSame(1, $result);
    }

    public function testUpdateMethodKeepsBindingOrderAcrossValueTypes(): void
    {
        $values = fn (): array => [
            'options' => new Collection(['a' => 1]),
            'status' => StringStatus::Pending,
            'stage' => NonBackedStatus::done,
            'credits' => $this->getBuilder()->from('transactions')->selectRaw('sum(credits)')->where('type', 'foo'),
            'visits' => new Raw('visits + 1'),
            'name' => 'bar',
        ];
        $bindings = ['{"a":1}', 'pending', 'done', 'foo', 'bar', 1];

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` set `options` = ?, `status` = ?, `stage` = ?, `credits` = (select sum(credits) from "transactions" where "type" = ?), `visits` = visits + 1, `name` = ? where `id` = ?', $bindings)->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update($values()));

        $sql = 'update "users" set "options" = ?, "status" = ?, "stage" = ?, "credits" = (select sum(credits) from "transactions" where "type" = ?), "visits" = visits + 1, "name" = ? where "id" = ?';

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with($sql, $bindings)->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update($values()));

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with($sql, $bindings)->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update($values()));

        // The base grammar binds the items of an array value one by one.
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with($sql, [1, 'pending', 'done', 'foo', 'bar', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update($values()));

        // An enum is replaced by its value before the grammar encodes a JSON assignment.
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "options" = json_set(ifnull("options", json(\'{}\')), \'$."stage"\', json(?)) where "id" = ?', ['"done"', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update(['options->stage' => NonBackedStatus::done]));

        // A collection reaches the grammar as an array, which MySQL casts to JSON.
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` set `options` = json_set(`options`, \'$."list"\', cast(? as json)) where `id` = ?', ['[1,2]', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update(['options->list' => new Collection([1, 2])]));
    }

    public function testUpdateMethodWithNumericColumnNames(): void
    {
        foreach ([$this->getBuilder(), $this->getSQLiteBuilder(), $this->getPostgresBuilder()] as $builder) {
            $builder->getConnection()->expects('update')->with('update "users" set "2024" = ?, "0" = ?', ['foo', true])->returns(1);
            $this->assertSame(1, $builder->from('users')->update(['2024' => 'foo', '0' => true]));
        }

        foreach ([$this->getMySqlBuilder(), $this->getMariaDbBuilder()] as $builder) {
            $builder->getConnection()->expects('update')->with('update `users` set `2024` = ?, `0` = ?', ['foo', true])->returns(1);
            $this->assertSame(1, $builder->from('users')->update(['2024' => 'foo', '0' => true]));
        }

        // PHP keys the values grouped under a numeric column name with an integer.
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "2024" = ?, "name" = ? where "id" = ?', ['foo', 'bar', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update(['users.2024' => 'foo', 'name' => 'bar']));

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "2024" = jsonb_set("2024"::jsonb, \'{"a"}\', ?), "name" = ? where "id" = ?', ['"foo"', 'bar', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update(['2024->a' => 'foo', 'name' => 'bar']));

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` inner join `orders` on `users`.`id` = `orders`.`user_id` set `2024` = json_set(`2024`, \'$."a"\', ?), `name` = ? where `users`.`id` = ?', ['foo', 'bar', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', '=', 1)->update(['2024->a' => 'foo', 'name' => 'bar']));
    }

    public function testNumericColumnNamesSurviveWritesAndConditions(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('create table metrics (id integer primary key, "0" integer, "01" text, "2024" integer, options text)');
        $query = $connection->table('metrics');
        $query->updateOrInsert(['2024' => 12], ['id' => 1, '0' => 5]);

        $query = $connection->table('metrics')->where(['2024' => 12]);
        $query->increment('2024', 2, ['0' => 8]);
        $query = $connection->table('metrics');
        $query->decrement('0');
        $this->assertSame(7, $query->where('2024', 14)->value('0'));

        $query = $connection->table('metrics');
        $query->upsert([['id' => 1, '2024' => 21]], 'id');
        $query->upsert([['id' => 1]], 'id', ['01' => 'changed']);
        $query->update(['0' => 3, 'options->visible' => true]);

        $this->assertSame('select * from "metrics" order by "0" asc', $query->reorder('0')->toSql());
        $this->assertSame(['id' => 1, '0' => 3, '01' => 'changed', '2024' => 21, 'options' => '{"visible":true}'], (array) $query->first());
    }

    public function testUpdateMethodLeavesValuesHeldByReferenceInPlace(): void
    {
        $credits = $this->getBuilder()->from('transactions')->selectRaw('sum(credits)')->where('type', 'foo');
        $options = new Collection(['a' => 1]);
        $values = ['credits' => &$credits, 'bonus' => &$credits, 'options' => &$options];
        $given = [$credits, $options];

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` set `credits` = (select sum(credits) from "transactions" where "type" = ?), `bonus` = (select sum(credits) from "transactions" where "type" = ?), `options` = ? where `id` = ?', ['foo', 'foo', '{"a":1}', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->where('id', '=', 1)->update($values));

        $this->assertSame($given, [$credits, $options]);
    }

    public function testUpdateMethodBindsEnumAndCollectionValues(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')
            ->with('update `users` set `status` = ?, `stage` = ?, `tags` = ? where `id` = ?', ['done', 'pending', '["a","b"]', 1])
            ->returns(1);

        $result = $builder->from('users')->where('id', '=', 1)->update([
            'status' => StringStatus::Done,
            'stage' => NonBackedStatus::pending,
            'tags' => new Collection(['a', 'b']),
        ]);

        $this->assertSame(1, $result);
    }

    public function testUpdateOrInsertMethod(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $builder = Double::for(new Builder($connection, new Grammar($connection), new Processor))->passthru();

        $builder->expects('where')->with(['email' => 'foo'])->returns($builder);
        $builder->expects('exists')->returns(false);
        $builder->expects('insert')->with(['email' => 'foo', 'name' => 'bar'])->returns(true);

        $this->assertTrue($builder->updateOrInsert(['email' => 'foo'], ['name' => 'bar']));

        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $builder = Double::for(new Builder($connection, new Grammar($connection), new Processor))->passthru();

        $builder->expects('where')->with(['email' => 'foo'])->returns($builder);
        $builder->expects('exists')->returns(true);
        $builder->expects('update')->with(['name' => 'bar'])->returns(1);

        $this->assertTrue($builder->updateOrInsert(['email' => 'foo'], ['name' => 'bar']));
    }

    public function testUpdateOrInsertKeepsTheOriginalFiltersAndReadRoute(): void
    {
        $writer = new PDO('sqlite::memory:');
        $reader = new PDO('sqlite::memory:');
        foreach ([$writer, $reader] as $database) {
            $database->exec('create table users (id integer primary key, name text)');
        }
        $reader->exec("insert into users values (1, 'deleted'), (2, 'reader')");
        $connection = new SQLiteConnection($writer, ':memory:');
        $connection->setReadPdo($reader);
        $query = $connection->table('users')->where('id', '>', 0);

        $this->assertTrue($query->updateOrInsert(['id' => 1], ['name' => 'created']));
        $this->assertSame('created', $writer->query('select name from users where id = 1')->fetchColumn());
        $this->assertSame(['deleted', 'reader'], $query->orderBy('id')->pluck('name')->all());
    }

    #[DataProvider('updateOrInsertCallbacks')]
    public function testUpdateOrInsertMethodWithCallback(callable $values): void
    {
        $builder = $this->getBuilder()->from('users');
        $builder->getConnection()->allows('getNameWithReadWriteType')->returns('sqlite');
        $builder->getConnection()->expects('select')
            ->with('select exists(select * from "users" where ("email" = ?)) as "exists"', ['foo'], false)
            ->returns([['exists' => false]]);
        $builder->getConnection()->expects('insert')
            ->with('insert into "users" ("email", "name") values (?, ?)', ['foo', 'new'])
            ->returns(true);

        $this->assertTrue($builder->updateOrInsert(['email' => 'foo'], $values));

        $builder = $this->getBuilder()->from('users');
        $builder->getConnection()->allows('getNameWithReadWriteType')->returns('sqlite');
        $builder->getConnection()->expects('select')
            ->with('select exists(select * from "users" where ("email" = ?)) as "exists"', ['foo'], false)
            ->returns([['exists' => true]]);
        $builder->getConnection()->expects('update')
            ->with('update "users" set "name" = ? where ("email" = ?)', ['updated', 'foo'])
            ->returns(1);

        $this->assertTrue($builder->updateOrInsert(['email' => 'foo'], $values));
    }

    /**
     * Provide callbacks that select values based on whether a record exists.
     *
     * @return array<string, array{callable(bool): array<string, string>}>
     */
    public static function updateOrInsertCallbacks(): array
    {
        return [
            'closure' => [fn (bool $exists): array => ['name' => $exists ? 'updated' : 'new']],
            'invokable' => [new class {
                /**
                 * Select values based on whether a record exists.
                 */
                public function __invoke(bool $exists): array
                {
                    return ['name' => $exists ? 'updated' : 'new'];
                }
            }],
        ];
    }

    public function testUpdateOrInsertMethodWorksWithEmptyUpdateValues(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $builder = Double::for(new Builder($connection, new Grammar($connection), new Processor))->passthru();

        $builder->expects('where')->with(['email' => 'foo'])->returns($builder);
        $builder->expects('exists')->returns(true);

        $this->assertTrue($builder->updateOrInsert(['email' => 'foo']));
        $builder->received('update')->never();
    }

    public function testDeleteMethod(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "email" = ?', ['foo'])->returns(1);
        $result = $builder->from('users')->where('email', '=', 'foo')->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "users"."id" = ?', [1])->returns(1);
        $result = $builder->from('users')->delete(1);
        $this->assertEquals(1, $result);

        $builder = $this->getBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "users"."id" = ?', [1])->returns(1);
        $result = $builder->from('users')->selectRaw('?', ['ignore'])->delete(1);
        $this->assertEquals(1, $result);

        $builder = $this->getSqliteBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "rowid" in (select "users"."rowid" from "users" where "email" = ? order by "id" asc limit 1)', ['foo'])->returns(1);
        $result = $builder->from('users')->where('email', '=', 'foo')->orderBy('id')->limit(1)->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('delete')->with('delete from `users` where `email` = ? order by `id` asc limit 1', ['foo'])->returns(1);
        $result = $builder->from('users')->where('email', '=', 'foo')->orderBy('id')->limit(1)->delete();
        $this->assertEquals(1, $result);
    }

    public function testDeleteByIdQualifiesTheTargetAlias(): void
    {
        $builder = $this->getBuilder('prefix_');
        $builder->getConnection()->expects('delete')->with('delete from "prefix_users" as "prefix_target" where "prefix_target"."id" = ?', [1])->returns(1);

        $this->assertSame(1, $builder->from('users as target')->delete(1));

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('delete')->with('delete from `users` as `target` where `target`.`id` = ?', [1])->returns(1);
        $this->assertSame(1, $builder->from('users AS target')->delete(1));

        $builder = $this->getMariaDbBuilder();
        $builder->getConnection()->expects('delete')->with('delete from `users` as `target` where `target`.`id` = ?', [1])->returns(1);
        $this->assertSame(1, $builder->from(new Raw('`users`'), 'target')->delete(1));

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('delete')->with('delete from `users` as `target` where `target`.`id` = ? limit 1', [1])->returns(1);
        $this->assertSame(1, $builder->from('users', 'target')->limit(1)->delete(1));
    }

    public function testDeleteWithJoinMethod(): void
    {
        $builder = $this->getSqliteBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "rowid" in (select "users"."rowid" from "users" inner join "contacts" on "users"."id" = "contacts"."id" where "users"."email" = ? order by "users"."id" asc limit 1)', ['foo'])->returns(1);
        $result = $builder->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->where('users.email', '=', 'foo')->orderBy('users.id')->limit(1)->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getSqliteBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" as "u" where "rowid" in (select "u"."rowid" from "users" as "u" inner join "contacts" as "c" on "u"."id" = "c"."id")', [])->returns(1);
        $result = $builder->from('users as u')->join('contacts as c', 'u.id', '=', 'c.id')->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('delete')->with('delete `users` from `users` inner join `contacts` on `users`.`id` = `contacts`.`id` where `email` = ?', ['foo'])->returns(1);
        $result = $builder->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->where('email', '=', 'foo')->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('delete')->with('delete `a` from `users` as `a` inner join `users` as `b` on `a`.`id` = `b`.`user_id` where `email` = ?', ['foo'])->returns(1);
        $result = $builder->from('users AS a')->join('users AS b', 'a.id', '=', 'b.user_id')->where('email', '=', 'foo')->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('delete')->with('delete `users` from `users` inner join `contacts` on `users`.`id` = `contacts`.`id` where `users`.`id` = ?', [1])->returns(1);
        $result = $builder->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->delete(1);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "contacts" on "users"."id" = "contacts"."id" where "users"."email" = ?)', ['foo'])->returns(1);
        $result = $builder->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->where('users.email', '=', 'foo')->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" as "a" where ("tableoid", "ctid") in (select "a"."tableoid", "a"."ctid" from "users" as "a" inner join "users" as "b" on "a"."id" = "b"."user_id" where "email" = ? order by "id" asc limit 1)', ['foo'])->returns(1);
        $result = $builder->from('users AS a')->join('users AS b', 'a.id', '=', 'b.user_id')->where('email', '=', 'foo')->orderBy('id')->limit(1)->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "contacts" on "users"."id" = "contacts"."id" where "users"."id" = ? order by "id" asc limit 1)', [1])->returns(1);
        $result = $builder->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->orderBy('id')->limit(1)->delete(1);
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "contacts" on "users"."id" = "contacts"."user_id" and "users"."id" = ? where "name" = ?)', [1, 'baz'])->returns(1);
        $result = $builder->from('users')
            ->join('contacts', function ($join) {
                $join->on('users.id', '=', 'contacts.user_id')
                    ->where('users.id', '=', 1);
            })->where('name', 'baz')
            ->delete();
        $this->assertEquals(1, $result);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where ("tableoid", "ctid") in (select "users"."tableoid", "users"."ctid" from "users" inner join "contacts" on "users"."id" = "contacts"."id")', [])->returns(1);
        $result = $builder->from('users')->join('contacts', 'users.id', '=', 'contacts.id')->delete();
        $this->assertEquals(1, $result);
    }

    #[DataProvider('rawSourcesForLimitedWrites')]
    public function testDeleteWithRawSourceAndLimit(string $database, ?string $alias, string $source, string $rowIdentifier, string $selection, bool $withJoin = false): void
    {
        $builder = $database === 'Postgres' ? $this->getPostgresBuilder('prefix_') : $this->getSQLiteBuilder('prefix_');
        $builder->from(new Raw('"prefix_users"'), $alias);
        $join = '';

        if ($withJoin) {
            $builder->join('profiles', 'profiles.user_id', '=', ($alias ?? 'users') . '.id');
            $join = ' inner join "prefix_profiles" on "prefix_profiles"."user_id" = "prefix_target"."id"';
        }

        if ($withJoin && $alias === null) {
            $this->expectException(InvalidArgumentException::class);
        } else {
            $builder->getConnection()->expects('delete')->with(
                'delete from ' . $source . ' where ' . $rowIdentifier . ' in (select ' . $selection . ' from ' . $source . $join . ' where "active" = ? limit 1)',
                [1],
            )->returns(1);
        }

        $this->assertSame(1, $builder->where('active', 1)->limit(1)->delete());
    }

    public function testTruncateMethod(): void
    {
        $builder = $this->getBuilder();
        $connection = $builder->getConnection();
        $connection->expects('statement')->with('truncate table "users"', []);
        $builder->from('users')->truncate();

        $builder = $this->getSQLiteTruncateBuilder();
        $this->assertEquals([
            'delete from "main".sqlite_sequence where name = ? collate nocase' => ['users'],
            'delete from "users"' => [],
        ], $builder->getGrammar()->compileTruncate($builder));
    }

    public function testTruncateMethodWithPrefix(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $connection = $builder->getConnection();
        $connection->expects('statement')->with('truncate table "prefix_users"', []);
        $builder->from('users')->truncate();

        $builder = $this->getSQLiteTruncateBuilder(prefix: 'prefix_');
        $this->assertEquals([
            'delete from "main".sqlite_sequence where name = ? collate nocase' => ['prefix_users'],
            'delete from "prefix_users"' => [],
        ], $builder->getGrammar()->compileTruncate($builder));
    }

    public function testTruncateMethodWithPrefixAndSchema(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $connection = $builder->getConnection();
        $connection->expects('statement')->with('truncate table "my_schema"."prefix_users"', []);
        $builder->from('my_schema.users')->truncate();

        $builder = $this->getSQLiteTruncateBuilder(schema: 'my_schema', prefix: 'prefix_');
        $this->assertEquals([
            'delete from "my_schema".sqlite_sequence where name = ? collate nocase' => ['prefix_users'],
            'delete from "my_schema"."prefix_users"' => [],
        ], $builder->getGrammar()->compileTruncate($builder));

        $builder = $this->getSQLiteTruncateBuilder(schema: '0');
        $this->assertSame([
            'delete from "0".sqlite_sequence where name = ? collate nocase' => ['users'],
            'delete from "0"."users"' => [],
        ], $builder->getGrammar()->compileTruncate($builder));
    }

    public function testPreserveAddsClosureToArray(): void
    {
        $builder = $this->getBuilder();
        $builder->beforeQuery(function () {
        });
        $this->assertCount(1, $builder->beforeQueryCallbacks);
        $this->assertInstanceOf(Closure::class, $builder->beforeQueryCallbacks[0]);
    }

    public function testApplyPreserveCleansArray(): void
    {
        $builder = $this->getBuilder();
        $builder->beforeQuery(function () {
        });
        $this->assertCount(1, $builder->beforeQueryCallbacks);
        $builder->applyBeforeQueryCallbacks();
        $this->assertCount(0, $builder->beforeQueryCallbacks);
    }

    public function testPreservedAreAppliedByToSql(): void
    {
        $builder = $this->getBuilder();
        $builder->beforeQuery(function ($builder) {
            $builder->where('foo', 'bar');
        });
        $this->assertSame('select * where "foo" = ?', $builder->toSql());
        $this->assertEquals(['bar'], $builder->getBindings());
    }

    public function testPreservedAreAppliedByInsert(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('insert')->with('insert into "users" ("email") values (?)', ['foo']);
        $builder->beforeQuery(function ($builder) {
            $builder->from('users');
        });
        $builder->insert(['email' => 'foo']);
    }

    public function testPreservedAreAppliedByInsertGetId(): void
    {
        $builder = $this->getBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into "users" ("email") values (?)', ['foo'], 'id');
        $builder->beforeQuery(function (Builder $builder): void {
            $builder->from('users');
        });
        $builder->insertGetId(['email' => 'foo'], 'id');
    }

    public function testPreservedAreAppliedByInsertUsing(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('affectingStatement')->with('insert into "users" ("email") select *', []);
        $builder->beforeQuery(function ($builder) {
            $builder->from('users');
        });
        $builder->insertUsing(['email'], $this->getBuilder());
    }

    public function testPreservedAreAppliedByUpsert(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('getConfig')->with('use_upsert_alias')->returns(false);
        $builder->getConnection()->expects('affectingStatement')->with('insert into `users` (`email`) values (?) on duplicate key update `email` = values(`email`)', ['foo']);
        $builder->beforeQuery(function (Builder $builder): void {
            $builder->from('users');
        });
        $builder->upsert(['email' => 'foo'], 'id');

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('getConfig')->with('use_upsert_alias')->returns(true);
        $builder->getConnection()->expects('affectingStatement')->with('insert into `users` (`email`) values (?) as hypervel_upsert_alias on duplicate key update `email` = `hypervel_upsert_alias`.`email`', ['foo']);
        $builder->beforeQuery(function (Builder $builder): void {
            $builder->from('users');
        });
        $builder->upsert(['email' => 'foo'], 'id');
    }

    public function testPreservedAreAppliedByUpdate(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ? where "id" = ?', ['foo', 1]);
        $builder->from('users')->beforeQuery(function ($builder) {
            $builder->where('id', 1);
        });
        $builder->update(['email' => 'foo']);
    }

    public function testPreservedAreAppliedByDelete(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users"', []);
        $builder->beforeQuery(function ($builder) {
            $builder->from('users');
        });
        $builder->delete();
    }

    public function testPreservedAreAppliedByTruncate(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('statement')->with('truncate table "users"', []);
        $builder->beforeQuery(function ($builder) {
            $builder->from('users');
        });
        $builder->truncate();
    }

    public function testPreservedAreAppliedByExists(): void
    {
        $builder = $this->getBuilder();
        $builder->getConnection()->expects('select')->with('select exists(select * from "users") as "exists"', [], true);
        $builder->beforeQuery(function ($builder) {
            $builder->from('users');
        });
        $builder->exists();
    }

    public function testPostgresInsertGetId(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getProcessor()->expects('processInsertGetId')->with(Argument::same($builder), 'insert into "users" ("email") values (?) returning "id"', ['foo'], 'id')->returns(1);
        $result = $builder->from('users')->insertGetId(['email' => 'foo'], 'id');
        $this->assertEquals(1, $result);
    }

    #[TestWith(['0', '0'])]
    #[TestWith(['', 'id'])]
    public function testPostgresInsertGetIdDistinguishesZeroFromAnEmptyName(string $sequence, string $column): void
    {
        $builder = $this->getPostgresBuilderWithProcessor();
        $builder->getConnection()->expects('recordsHaveBeenModified');
        $builder->getConnection()->expects('selectFromWriteConnection')
            ->with('insert into "users" ("email") values (?) returning "' . $column . '"', ['foo'])
            ->returns([(object) [$column => 7]]);

        $this->assertSame(7, $builder->from('users')->insertGetId(['email' => 'foo'], $sequence));
    }

    public function testMySqlWrapping(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users');
        $this->assertSame('select * from `users`', $builder->toSql());
    }

    public function testMySqlUpdateWrappingJson(): void
    {
        $connection = $this->createMock(Connection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = new Processor;

        $connection->expects($this->once())
            ->method('update')
            ->with(
                'update `users` set `name` = json_set(`name`, \'$."first_name"\', ?), `name` = json_set(`name`, \'$."last_name"\', ?) where `active` = ?',
                ['John', 'Doe', 1]
            );

        $builder = new Builder($connection, $grammar, $processor);

        $builder->from('users')->where('active', '=', 1)->update(['name->first_name' => 'John', 'name->last_name' => 'Doe']);
    }

    public function testMySqlUpdateWrappingNestedJson(): void
    {
        $connection = $this->createMock(Connection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = new Processor;

        $connection->expects($this->once())
            ->method('update')
            ->with(
                'update `users` set `meta` = json_set(`meta`, \'$."name"."first_name"\', ?), `meta` = json_set(`meta`, \'$."name"."last_name"\', ?) where `active` = ?',
                ['John', 'Doe', 1]
            );

        $builder = new Builder($connection, $grammar, $processor);

        $builder->from('users')->where('active', '=', 1)->update(['meta->name->first_name' => 'John', 'meta->name->last_name' => 'Doe']);
    }

    public function testMySqlUpdateWrappingJsonArray(): void
    {
        $connection = $this->createMock(Connection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = new Processor;

        $connection->expects($this->once())
            ->method('update')
            ->with(
                'update `users` set `options` = ?, `meta` = json_set(`meta`, \'$."tags"\', cast(? as json)), `group_id` = 45, `created_at` = ? where `active` = ?',
                [
                    json_encode(['2fa' => false, 'presets' => ['hypervel', 'vue']]),
                    json_encode(['white', 'large']),
                    new DateTime('2019-08-06'),
                    1,
                ]
            );

        $builder = new Builder($connection, $grammar, $processor);
        $builder->from('users')->where('active', 1)->update([
            'options' => ['2fa' => false, 'presets' => ['hypervel', 'vue']],
            'meta->tags' => ['white', 'large'],
            'group_id' => new Raw('45'),
            'created_at' => new DateTime('2019-08-06'),
        ]);
    }

    public function testMariaDbUpdateWrappingJsonArray(): void
    {
        $connection = $this->createMock(Connection::class);
        $grammar = new MariaDbGrammar($connection);
        $processor = new Processor;

        $connection->expects($this->once())
            ->method('update')
            ->with(
                'update `users` set `meta` = json_set(`meta`, \'$."tags"\', json_query(?, \'$\')) where `active` = ?',
                [json_encode(['white', 'large']), 1]
            );

        $builder = new Builder($connection, $grammar, $processor);
        $builder->from('users')->where('active', 1)->update([
            'meta->tags' => ['white', 'large'],
        ]);
    }

    public function testMySqlUpdateWrappingJsonPathArrayIndex(): void
    {
        $connection = $this->createMock(Connection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = new Processor;

        $connection->expects($this->once())
            ->method('update')
            ->with(
                'update `users` set `options` = json_set(`options`, \'$[1]."2fa"\', false), `meta` = json_set(`meta`, \'$."tags"[0][2]\', ?) where `active` = ?',
                [
                    'large',
                    1,
                ]
            );

        $builder = new Builder($connection, $grammar, $processor);
        $builder->from('users')->where('active', 1)->update([
            'options->[1]->2fa' => false,
            'meta->tags[0][2]' => 'large',
        ]);
    }

    public function testMySqlUpdateWithJsonPreparesBindingsCorrectly(): void
    {
        $connection = $this->getConnection(connectionClass: MySqlConnection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = new Processor;

        $connection->expects('update')
            ->with(
                'update `users` set `options` = json_set(`options`, \'$."enable"\', false), `updated_at` = ? where `id` = ?',
                ['2015-05-26 22:02:06', 0]
            );
        $builder = new Builder($connection, $grammar, $processor);
        $builder->from('users')->where('id', '=', 0)->update(['options->enable' => false, 'updated_at' => '2015-05-26 22:02:06']);

        $connection->expects('update')
            ->with(
                'update `users` set `options` = json_set(`options`, \'$."size"\', ?), `updated_at` = ? where `id` = ?',
                [45, '2015-05-26 22:02:06', 0]
            );
        $builder = new Builder($connection, $grammar, $processor);
        $builder->from('users')->where('id', '=', 0)->update(['options->size' => 45, 'updated_at' => '2015-05-26 22:02:06']);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` set `options` = json_set(`options`, \'$."size"\', ?)', [null]);
        $builder->from('users')->update(['options->size' => null]);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` set `options` = json_set(`options`, \'$."size"\', 45)', []);
        $builder->from('users')->update(['options->size' => new Raw('45')]);

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with(
            'update `users` inner join (select ? as id) as `source` on `users`.`id` = `source`.`id` inner join `posts` on `posts`.`user_id` = `users`.`id` set `users`.`options` = json_set(`users`.`options`, \'$."a"\', ?, \'$."b"\', ?), `name` = ?, `posts`.`options` = json_set(`posts`.`options`, \'$."c"\', ?) where `active` = ?',
            [7, 1, 2, 'John', 3, 1],
        )->returns(1);

        $this->assertSame(1, $builder->from('users')
            ->joinSub($this->getMySqlBuilder()->selectRaw('? as id', [7]), 'source', 'users.id', '=', 'source.id')
            ->join('posts', 'posts.user_id', '=', 'users.id')
            ->where('active', 1)
            ->update(['users.options->a' => 1, 'name' => 'John', 'posts.options->c' => 3, 'users.options->b' => 2]));
    }

    public function testPostgresUpdateWrappingJson(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = jsonb_set("options"::jsonb, \'{"name","first_name"}\', ?)', ['"John"']);
        $builder->from('users')->update(['users.options->name->first_name' => 'John']);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = jsonb_set("options"::jsonb, \'{"language"}\', \'null\')', []);
        $builder->from('users')->update(['options->language' => new Raw("'null'")]);

        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with(
            'update "users" set "options" = jsonb_set(jsonb_set("options"::jsonb, \'{"a"}\', ?), \'{"b"}\', ?), "name" = ? where "active" = ?',
            ['1', '2', 'John', 1],
        )->returns(1);

        $this->assertSame(1, $builder->from('users')->where('active', 1)
            ->update(['options->a' => 1, 'name' => 'John', 'users.options->b' => 2]));
    }

    public function testPostgresUpdateWrappingJsonArray(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = ?, "meta" = jsonb_set("meta"::jsonb, \'{"tags"}\', ?), "group_id" = 45, "created_at" = ?', [
                json_encode(['2fa' => false, 'presets' => ['hypervel', 'vue']]),
                json_encode(['white', 'large']),
                new DateTime('2019-08-06'),
            ]);

        $builder->from('users')->update([
            'options' => ['2fa' => false, 'presets' => ['hypervel', 'vue']],
            'meta->tags' => ['white', 'large'],
            'group_id' => new Raw('45'),
            'created_at' => new DateTime('2019-08-06'),
        ]);
    }

    public function testPostgresUpdateWrappingJsonPathArrayIndex(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = jsonb_set("options"::jsonb, \'{1,"2fa"}\', ?), "meta" = jsonb_set("meta"::jsonb, \'{"tags",0,2}\', ?) where ("options"->1->\'2fa\')::jsonb = \'true\'::jsonb', [
                'false',
                '"large"',
            ]);

        $builder->from('users')->where('options->[1]->2fa', true)->update([
            'options->[1]->2fa' => false,
            'meta->tags[0][2]' => 'large',
        ]);
    }

    public function testSQLiteUpdateWrappingJsonArray(): void
    {
        $builder = $this->getSQLiteBuilder();

        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = ?, "group_id" = 45, "created_at" = ?', [
                json_encode(['2fa' => false, 'presets' => ['hypervel', 'vue']]),
                new DateTime('2019-08-06'),
            ]);

        $builder->from('users')->update([
            'options' => ['2fa' => false, 'presets' => ['hypervel', 'vue']],
            'group_id' => new Raw('45'),
            'created_at' => new DateTime('2019-08-06'),
        ]);
    }

    public function testSQLiteUpdateWrappingNestedJsonArray(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = json_set(ifnull("options", json(\'{}\')), \'$."name"\', json(?), \'$."security"\', json(?), \'$."sharing"."twitter"\', json(?)), "group_id" = 45, "created_at" = ?', [
                '"Taylor"',
                json_encode(['2fa' => false, 'presets' => ['hypervel', 'vue']]),
                '"username"',
                new DateTime('2019-08-06'),
            ]);

        $builder->from('users')->update([
            'options->name' => 'Taylor',
            'group_id' => new Raw('45'),
            'options->security' => ['2fa' => false, 'presets' => ['hypervel', 'vue']],
            'options->sharing->twitter' => 'username',
            'created_at' => new DateTime('2019-08-06'),
        ]);
    }

    public function testSQLiteUpdateWrappingJsonPathArrayIndex(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = json_set(ifnull("options", json(\'{}\')), \'$[1]."2fa"\', json(?)), "meta" = json_set(ifnull("meta", json(\'{}\')), \'$."tags"[0][2]\', json(?)) where json_extract("options", \'$[1]."2fa"\') = true', [
                'false',
                '"large"',
            ]);

        $builder->from('users')->where('options->[1]->2fa', true)->update([
            'options->[1]->2fa' => false,
            'meta->tags[0][2]' => 'large',
        ]);
    }

    public function testMySqlWrappingJsonWithString(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->sku', '=', 'foo-bar');
        $this->assertSame('select * from `users` where json_unquote(json_extract(`items`, \'$."sku"\')) = json_unquote(json_quote(?))', $builder->toSql());
        $this->assertCount(1, $builder->getRawBindings()['where']);
        $this->assertSame('foo-bar', $builder->getRawBindings()['where'][0]);
    }

    public function testMySqlWrappingJsonWithInteger(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->price', '=', 1);
        $this->assertSame('select * from `users` where json_unquote(json_extract(`items`, \'$."price"\')) = ?', $builder->toSql());
    }

    public function testMySqlWrappingJsonWithDouble(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->price', '=', 1.5);
        $this->assertSame('select * from `users` where json_unquote(json_extract(`items`, \'$."price"\')) = json_unquote(json_quote(?))', $builder->toSql());
    }

    public function testMySqlWrappingJsonBetweenBoundsByTheirOwnValues(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')
            ->whereBetween('items->price', [['1', 10]])
            ->havingBetween('items->price', [1, '10', 3]);
        $this->assertSame('select * from `users` where json_unquote(json_extract(`items`, \'$."price"\')) between json_unquote(json_quote(?)) and ? having json_unquote(json_extract(`items`, \'$."price"\')) between ? and json_unquote(json_quote(?))', $builder->toSql());
        $this->assertSame(['1', 10, 1, '10'], $builder->getBindings());
    }

    public function testMySqlWrappingJsonWithBoolean(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->available', '=', true);
        $this->assertSame('select * from `users` where json_extract(`items`, \'$."available"\') = true', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where(new Raw("items->'$.available'"), '=', true);
        $this->assertSame("select * from `users` where items->'$.available' = true", $builder->toSql());
    }

    #[DataProvider('jsonBooleanMembershipGrammars')]
    public function testJsonBooleanMembership(string $factory, string $table, string $scalar, string $true, string $false, string $placeholder = '?'): void
    {
        $builder = $this->{$factory}()->from('users')->whereIn('items->available', [true, 'x', false, true]);
        $this->assertSame("select * from {$table} where ({$scalar} in ({$placeholder}) or {$true} or {$false})", $builder->toSql());
        $this->assertSame(['x'], $builder->getBindings());

        $builder = $this->{$factory}()->from('users')
            ->whereNotIn('items->available', [true])
            ->orWhereIn('items->available', [false, 'x']);
        $this->assertSame("select * from {$table} where not ({$true}) or ({$scalar} in ({$placeholder}) or {$false})", $builder->toSql());
        $this->assertSame(['x'], $builder->getBindings());
    }

    public static function jsonBooleanMembershipGrammars(): iterable
    {
        yield 'mysql' => [
            'getMySqlBuilder', '`users`',
            'json_unquote(json_extract(`items`, \'$."available"\'))',
            '(json_unquote(json_extract(`items`, \'$."available"\')) = json_unquote(\'true\') and json_type(json_extract(`items`, \'$."available"\')) = json_type(\'true\'))',
            '(json_unquote(json_extract(`items`, \'$."available"\')) = json_unquote(\'false\') and json_type(json_extract(`items`, \'$."available"\')) = json_type(\'true\'))',
            'json_unquote(json_quote(?))',
        ];
        yield 'mariadb' => [
            'getMariaDbBuilder', '`users`',
            'coalesce(json_value(`items`, \'$."available"\'), json_query(`items`, \'$."available"\'))',
            '(coalesce(json_value(`items`, \'$."available"\'), json_query(`items`, \'$."available"\')) = \'1\' and json_type(json_extract(`items`, \'$."available"\')) = \'BOOLEAN\')',
            '(coalesce(json_value(`items`, \'$."available"\'), json_query(`items`, \'$."available"\')) = \'0\' and json_type(json_extract(`items`, \'$."available"\')) = \'BOOLEAN\')',
        ];
        yield 'postgres' => [
            'getPostgresBuilder', '"users"', '"items"->>\'available\'',
            '("items"->>\'available\' = \'true\' and jsonb_typeof(("items"->\'available\')::jsonb) = \'boolean\')',
            '("items"->>\'available\' = \'false\' and jsonb_typeof(("items"->\'available\')::jsonb) = \'boolean\')',
        ];
        yield 'sqlite' => [
            'getSQLiteBuilder', '"users"', 'json_extract("items", \'$."available"\')',
            'json_extract("items", \'$."available"\') = true',
            'json_extract("items", \'$."available"\') = false',
        ];
    }

    public function testMySqlWrappingJsonWithBooleanAndIntegerThatLooksLikeOne(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->available', '=', true)->where('items->active', '=', false)->where('items->number_available', '=', 0);
        $this->assertSame('select * from `users` where json_extract(`items`, \'$."available"\') = true and json_extract(`items`, \'$."active"\') = false and json_unquote(json_extract(`items`, \'$."number_available"\')) = ?', $builder->toSql());
    }

    public function testJsonPathEscaping(): void
    {
        $expectedWithJsonEscaped = <<<'SQL'
select json_unquote(json_extract(`json`, '$."''))#"'))
SQL;

        $builder = $this->getMySqlBuilder();
        $builder->select("json->'))#");
        $this->assertEquals($expectedWithJsonEscaped, $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select("json->\\'))#");
        $this->assertEquals($expectedWithJsonEscaped, $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select("json->\\'))#");
        $this->assertEquals($expectedWithJsonEscaped, $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select("json->\\\\'))#");
        $this->assertEquals($expectedWithJsonEscaped, $builder->toSql());
    }

    public function testPostgresJsonPathEscaping(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select("json->'))#");
        $this->assertSame('select "json"->>\'\'\'))#\'', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where("json->'))#", '=', 1);
        $this->assertSame('select * from "users" where "json"->>\'\'\'))#\' = ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->orderBy("json->'))#");
        $this->assertSame('select * from "users" order by "json"->>\'\'\'))#\' asc', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonLength("json->'))#", 1);
        $this->assertSame('select * from "users" where jsonb_array_length(("json"->\'\'\'))#\')::jsonb) = ?', $builder->toSql());
    }

    public function testPostgresUpdateJsonPathEscaping(): void
    {
        // The update path delimits its attributes with double quotes, but the
        // resulting path is still nested within a single quoted string literal,
        // so single quotes must be escaped there as well...
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')
            ->with('update "users" set "options" = jsonb_set("options"::jsonb, \'{"\'\'))#"}\', ?)', ['"John"'])
            ->returns(1);
        $builder->from('users')->update(["options->'))#" => 'John']);
    }

    public function testPostgresUpdateJsonPathEscapesArrayAttributes(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->getConnection()->expects('update')->with(<<<'SQL'
update "users" set "options" = jsonb_set("options"::jsonb, '{"a\\\"b",0}', ?)
SQL, ['"John"'])->returns(1);

        $builder->from('users')->update(['options->a\"b[0]' => 'John']);
    }

    public function testMariaDbWrappingJson(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->select('items->price')->from('users')->where('users.items->price', '=', 1)->orderBy('items->price');
        $this->assertSame('select coalesce(json_value(`items`, \'$."price"\'), json_query(`items`, \'$."price"\')) from `users` where coalesce(json_value(`users`.`items`, \'$."price"\'), json_query(`users`.`items`, \'$."price"\')) = ? order by coalesce(json_value(`items`, \'$."price"\'), json_query(`items`, \'$."price"\')) asc', $builder->toSql());

        $builder = $this->getMariaDbBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1);
        $this->assertSame('select * from `users` where coalesce(json_value(`items`, \'$."price"."in_usd"\'), json_query(`items`, \'$."price"."in_usd"\')) = ?', $builder->toSql());
    }

    public function testMySqlWrappingJson(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereRaw('items->\'$."price"\' = 1');
        $this->assertSame('select * from `users` where items->\'$."price"\' = 1', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('items->price')->from('users')->where('users.items->price', '=', 1)->orderBy('items->price');
        $this->assertSame('select json_unquote(json_extract(`items`, \'$."price"\')) from `users` where json_unquote(json_extract(`users`.`items`, \'$."price"\')) = ? order by json_unquote(json_extract(`items`, \'$."price"\')) asc', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1);
        $this->assertSame('select * from `users` where json_unquote(json_extract(`items`, \'$."price"."in_usd"\')) = ?', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1)->where('items->age', '=', 2);
        $this->assertSame('select * from `users` where json_unquote(json_extract(`items`, \'$."price"."in_usd"\')) = ? and json_unquote(json_extract(`items`, \'$."age"\')) = ?', $builder->toSql());
    }

    public function testPostgresWrappingJson(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('items->price')->from('users')->where('users.items->price', '=', 1)->orderBy('items->price');
        $this->assertSame('select "items"->>\'price\' from "users" where "users"."items"->>\'price\' = ? order by "items"->>\'price\' asc', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1);
        $this->assertSame('select * from "users" where "items"->\'price\'->>\'in_usd\' = ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1)->where('items->age', '=', 2);
        $this->assertSame('select * from "users" where "items"->\'price\'->>\'in_usd\' = ? and "items"->>\'age\' = ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('items->prices->0', '=', 1)->where('items->age', '=', 2);
        $this->assertSame('select * from "users" where "items"->\'prices\'->>0 = ? and "items"->>\'age\' = ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('items->available', '=', true);
        $this->assertSame('select * from "users" where ("items"->\'available\')::jsonb = \'true\'::jsonb', $builder->toSql());
    }

    public function testSqliteWrappingJson(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('items->price')->from('users')->where('users.items->price', '=', 1)->orderBy('items->price');
        $this->assertSame('select json_extract("items", \'$."price"\') from "users" where json_extract("users"."items", \'$."price"\') = ? order by json_extract("items", \'$."price"\') asc', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1);
        $this->assertSame('select * from "users" where json_extract("items", \'$."price"."in_usd"\') = ?', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('items->price->in_usd', '=', 1)->where('items->age', '=', 2);
        $this->assertSame('select * from "users" where json_extract("items", \'$."price"."in_usd"\') = ? and json_extract("items", \'$."age"\') = ?', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('items->available', '=', true);
        $this->assertSame('select * from "users" where json_extract("items", \'$."available"\') = true', $builder->toSql());
    }

    public function testSQLiteOrderBy(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->orderBy('email', 'desc');
        $this->assertSame('select * from "users" order by "email" desc', $builder->toSql());
    }

    public function testMySqlSoundsLikeOperator(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('name', 'sounds like', 'John Doe');
        $this->assertSame('select * from `users` where `name` sounds like ?', $builder->toSql());
        $this->assertEquals(['John Doe'], $builder->getBindings());
    }

    public function testBitwiseOperators(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('bar', '&', 1);
        $this->assertSame('select * from "users" where "bar" & ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('bar', '#', 1);
        $this->assertSame('select * from "users" where ("bar" # ?)::bool', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('range', '>>', '[2022-01-08 00:00:00,2022-01-09 00:00:00)');
        $this->assertSame('select * from "users" where ("range" >> ?)::bool', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->having('bar', '&', 1);
        $this->assertSame('select * from "users" having "bar" & ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->having('bar', '#', 1);
        $this->assertSame('select * from "users" having ("bar" # ?)::bool', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->having('range', '>>', '[2022-01-08 00:00:00,2022-01-09 00:00:00)');
        $this->assertSame('select * from "users" having ("range" >> ?)::bool', $builder->toSql());
    }

    public function testMergeWheresCanMergeWheresAndBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->wheres = ['foo'];
        $builder->mergeWheres(['wheres'], [12 => 'foo', 13 => 'bar']);
        $this->assertEquals(['foo', 'wheres'], $builder->wheres);
        $this->assertEquals(['foo', 'bar'], $builder->getBindings());
    }

    public function testGetBindingsFlattensNestedValues(): void
    {
        $builder = $this->getBuilder();
        $builder->bindings['where'] = [1, [2, [3]], new Collection([4])];
        $builder->bindings['having'] = [5];

        $this->assertSame([1, 2, 3, 4, 5], $builder->getBindings());
    }

    public function testMergeWheresCastsEnums(): void
    {
        $builder = $this->getBuilder();
        $builder->mergeWheres([], [IntegerStatus::Done]);
        $this->assertSame([2], $builder->getBindings());
    }

    public function testPrepareValueAndOperator(): void
    {
        $builder = $this->getBuilder();
        [$value, $operator] = $builder->prepareValueAndOperator('>', '20');
        $this->assertSame('>', $value);
        $this->assertSame('20', $operator);

        $builder = $this->getBuilder();
        [$value, $operator] = $builder->prepareValueAndOperator('>', '20', true);
        $this->assertSame('20', $value);
        $this->assertSame('=', $operator);
    }

    public function testPrepareValueAndOperatorExpectException(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Illegal operator and value combination.'));

        $builder = $this->getBuilder();
        $builder->prepareValueAndOperator(null, 'like');
    }

    public function testProvidingNullWithOperatorsBuildsCorrectly(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', null);
        $this->assertSame('select * from "users" where "foo" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', '=', null);
        $this->assertSame('select * from "users" where "foo" is null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', '!=', null);
        $this->assertSame('select * from "users" where "foo" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', '<>', null);
        $this->assertSame('select * from "users" where "foo" is not null', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('foo', '<=>', null);
        $this->assertSame('select * from "users" where "foo" is null', $builder->toSql());
    }

    public function testDynamicWhere(): void
    {
        $method = 'whereFooBarAndBazOrQux';
        $parameters = ['corge', 'waldo', 'fred'];
        $builder = Double::for(Builder::class)->passthru();

        $builder->expects('where')->with('foo_bar', '=', $parameters[0], 'and')->returns($builder);
        $builder->expects('where')->with('baz', '=', $parameters[1], 'and')->returns($builder);
        $builder->expects('where')->with('qux', '=', $parameters[2], 'or')->returns($builder);

        $this->assertEquals($builder, $builder->dynamicWhere($method, $parameters));
    }

    public function testDynamicWhereIsNotGreedy(): void
    {
        $method = 'whereIosVersionAndAndroidVersionOrOrientation';
        $parameters = ['6.1', '4.2', 'Vertical'];
        $builder = Double::for(Builder::class)->passthru();

        $builder->expects('where')->with('ios_version', '=', '6.1', 'and')->returns($builder);
        $builder->expects('where')->with('android_version', '=', '4.2', 'and')->returns($builder);
        $builder->expects('where')->with('orientation', '=', 'Vertical', 'or')->returns($builder);

        $builder->dynamicWhere($method, $parameters);
    }

    public function testCallTriggersDynamicWhere(): void
    {
        $builder = $this->getBuilder();

        $this->assertEquals($builder, $builder->whereFooAndBar('baz', 'qux'));
        $this->assertCount(2, $builder->wheres);
    }

    public function testBuilderThrowsExpectedExceptionWithUndefinedMethod(): void
    {
        $this->expectException(BadMethodCallException::class);

        $builder = $this->getBuilder();

        $builder->noValidMethodHere();
    }

    public function testMySqlLock(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock();
        $this->assertSame('select * from `foo` where `bar` = ? for update', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock(false);
        $this->assertSame('select * from `foo` where `bar` = ? lock in share mode', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock('lock in share mode');
        $this->assertSame('select * from `foo` where `bar` = ? lock in share mode', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lockForNoKeyUpdate();
        $this->assertSame('select * from `foo` where `bar` = ? for update', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());
    }

    public function testPostgresLock(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock();
        $this->assertSame('select * from "foo" where "bar" = ? for update', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock(false);
        $this->assertSame('select * from "foo" where "bar" = ? for share', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock('for key share');
        $this->assertSame('select * from "foo" where "bar" = ? for key share', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lockForNoKeyUpdate();
        $this->assertSame('select * from "foo" where "bar" = ? for no key update', $builder->toSql());
        $this->assertEquals(['baz'], $builder->getBindings());
    }

    #[DataProvider('skipLockedGrammarProvider')]
    public function testSkipLockedUsesTheServerLockSyntax(
        string $factory,
        string $updateSql,
        string $sharedSql,
        string $noKeyUpdateSql,
    ): void {
        $builder = $this->{$factory}()->from('jobs');

        $builder->lockForUpdate();
        $this->assertSame($builder, $builder->skipLocked());
        $this->assertSame($updateSql, $builder->toSql());
        $this->assertSame($sharedSql, $builder->sharedLock()->toSql());
        $this->assertSame($noKeyUpdateSql, $builder->lockForNoKeyUpdate()->toSql());

        $builder = $this->{$factory}()->from('jobs');

        $this->assertSame($noKeyUpdateSql, $builder->lockForNoKeyUpdate()->skipLocked()->toSql());
    }

    public static function skipLockedGrammarProvider(): array
    {
        return [
            'MySQL' => ['getMySqlBuilder', 'select * from `jobs` for update skip locked', 'select * from `jobs` for share skip locked', 'select * from `jobs` for update skip locked'],
            'MariaDB' => ['getMariaDbBuilder', 'select * from `jobs` for update skip locked', 'select * from `jobs` lock in share mode skip locked', 'select * from `jobs` for update skip locked'],
            'PostgreSQL' => ['getPostgresBuilder', 'select * from "jobs" for update skip locked', 'select * from "jobs" for share skip locked', 'select * from "jobs" for no key update skip locked'],
            'SQLite' => ['getSQLiteBuilder', 'select * from "jobs"', 'select * from "jobs"', 'select * from "jobs"'],
            'base grammar' => ['getBuilder', 'select * from "jobs"', 'select * from "jobs"', 'select * from "jobs"'],
        ];
    }

    public function testSkipLockedRequiresAnExistingLock(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Skip locked requires lockForUpdate(), lockForNoKeyUpdate() or sharedLock().');

        $this->getBuilder()->skipLocked();
    }

    public function testSkipLockedCannotFollowACustomLock(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Skip locked requires lockForUpdate(), lockForNoKeyUpdate() or sharedLock().');

        $this->getBuilder()->lock('for update nowait')->skipLocked();
    }

    public function testCustomLockCannotFollowSkipLocked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Skip locked requires lockForUpdate(), lockForNoKeyUpdate() or sharedLock().');

        $this->getBuilder()->lockForUpdate()->skipLocked()->lock('for update nowait');
    }

    public function testSelectWithLockUsesWritePdo(): void
    {
        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->getConnection()->expects('select')
            ->with(Argument::any(), Argument::any(), false, []);
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock()->get();

        $builder = $this->getMySqlBuilderWithProcessor();
        $builder->getConnection()->expects('select')
            ->with(Argument::any(), Argument::any(), false, []);
        $builder->select('*')->from('foo')->where('bar', '=', 'baz')->lock(false)->get();
    }

    public function testBindingOrder(): void
    {
        $expectedSql = 'select * from "users" inner join "othertable" on "bar" = ? where "registered" = ? group by "city" having "population" > ? order by match ("foo") against(?)';
        $expectedBindings = ['foo', 1, 3, 'bar'];

        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->join('othertable', function ($join) {
            $join->where('bar', '=', 'foo');
        })->where('registered', 1)->groupBy('city')->having('population', '>', 3)->orderByRaw('match ("foo") against(?)', ['bar']);
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals($expectedBindings, $builder->getBindings());

        // order of statements reversed
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->orderByRaw('match ("foo") against(?)', ['bar'])->having('population', '>', 3)->groupBy('city')->where('registered', 1)->join('othertable', function ($join) {
            $join->where('bar', '=', 'foo');
        });
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals($expectedBindings, $builder->getBindings());
    }

    public function testAddBindingWithArrayMergesBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->addBinding(['foo', 'bar']);
        $builder->addBinding(['baz']);
        $this->assertEquals(['foo', 'bar', 'baz'], $builder->getBindings());
    }

    public function testCustomBindingSlotsSurviveFactoriesAndPaginationCloning(): void
    {
        $connection = $this->getConnection();
        $builder = new DatabaseQueryBuilderWithCustomBindings($connection, new Grammar($connection), new Processor);
        $builder->from('users')->where('active', true)->orderByRaw('priority = ?', [10])->limit(5)->offset(2);
        $builder->addBinding('tenant', 'expressions');

        $fresh = $builder->newQuery();
        $this->assertInstanceOf(DatabaseQueryBuilderWithCustomBindings::class, $fresh);
        $this->assertSame([], $fresh->getRawBindings()['expressions']);
        $this->assertSame(['fresh'], $fresh->addBinding('fresh', 'expressions')->getBindings());

        $nested = $builder->forNestedWhere();
        $this->assertInstanceOf(DatabaseQueryBuilderWithCustomBindings::class, $nested);
        $this->assertSame('users', $nested->from);
        $this->assertSame([], $nested->getRawBindings()['expressions']);
        $this->assertSame(['nested'], $nested->setBindings(['nested'], 'expressions')->getBindings());

        $clone = (new ReflectionMethod($builder, 'cloneForPaginationCount'))->invoke($builder);
        $this->assertInstanceOf(DatabaseQueryBuilderWithCustomBindings::class, $clone);
        $this->assertSame(['tenant', true], $clone->getBindings());
        $this->assertNull($clone->orders);
        $this->assertNull($clone->limit);
        $this->assertNull($clone->offset);

        $clone->addBinding('count', 'expressions');
        $this->assertSame(['tenant', 'count'], $clone->getRawBindings()['expressions']);
        $this->assertSame(['tenant', true, 10], $builder->getBindings());
        $this->assertSame(5, $builder->limit);
        $this->assertSame(2, $builder->offset);
    }

    public function testAddBindingWithArrayMergesBindingsInCorrectOrder(): void
    {
        $builder = $this->getBuilder();
        $builder->addBinding(['bar', 'baz'], 'having');
        $builder->addBinding(['foo'], 'where');
        $this->assertEquals(['foo', 'bar', 'baz'], $builder->getBindings());
    }

    public function testAddBindingWithEnum(): void
    {
        $builder = $this->getBuilder();
        $builder->addBinding(IntegerStatus::Done);
        $builder->addBinding([NonBackedStatus::done]);
        $this->assertEquals([2, 'done'], $builder->getBindings());
    }

    public function testSetBindingsCastsEnums(): void
    {
        $builder = $this->getBuilder();
        $builder->setBindings([IntegerStatus::Done, NonBackedStatus::done]);
        $this->assertSame([2, 'done'], $builder->getBindings());

        $builder->addBinding('scalar');
        $builder->addBinding(['array']);
        $this->assertSame([2, 'done', 'scalar', 'array'], $builder->getBindings());
    }

    public function testAddBindingWithArrayReindexesExistingBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->setBindings([3 => 'foo', 7 => 'bar']);
        $builder->addBinding(['baz']);
        $this->assertSame(['foo', 'bar', 'baz'], $builder->getRawBindings()['where']);
    }

    public function testMergeBuilders(): void
    {
        $builder = $this->getBuilder();
        $builder->addBinding(['foo', 'bar']);
        $otherBuilder = $this->getBuilder();
        $otherBuilder->addBinding(['baz']);
        $builder->mergeBindings($otherBuilder);
        $this->assertEquals(['foo', 'bar', 'baz'], $builder->getBindings());
    }

    public function testMergeBuildersBindingOrder(): void
    {
        $builder = $this->getBuilder();
        $builder->addBinding('foo', 'where');
        $builder->addBinding('baz', 'having');
        $otherBuilder = $this->getBuilder();
        $otherBuilder->addBinding('bar', 'where');
        $builder->mergeBindings($otherBuilder);
        $this->assertEquals(['foo', 'bar', 'baz'], $builder->getBindings());
    }

    public function testSubSelect(): void
    {
        $expectedSql = 'select "foo", "bar", (select "baz" from "two" where "subkey" = ?) as "sub" from "one" where "key" = ?';
        $expectedBindings = ['subval', 'val'];

        $builder = $this->getPostgresBuilder();
        $builder->from('one')->select(['foo', 'bar'])->where('key', '=', 'val');
        $builder->selectSub(function ($query) {
            $query->from('two')->select('baz')->where('subkey', '=', 'subval');
        }, 'sub');
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals($expectedBindings, $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->from('one')->select(['foo', 'bar'])->where('key', '=', 'val');
        $subBuilder = $this->getPostgresBuilder();
        $subBuilder->from('two')->select('baz')->where('subkey', '=', 'subval');
        $builder->selectSub($subBuilder, 'sub');
        $this->assertEquals($expectedSql, $builder->toSql());
        $this->assertEquals($expectedBindings, $builder->getBindings());

        $this->expectException(TypeError::class);
        $builder = $this->getPostgresBuilder();
        $builder->selectSub(['foo'], 'sub');
    }

    public function testSubSelectResetBindings(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->from('one')->selectSub(function ($query) {
            $query->from('two')->select('baz')->where('subkey', '=', 'subval');
        }, 'sub');

        $this->assertSame('select (select "baz" from "two" where "subkey" = ?) as "sub" from "one"', $builder->toSql());
        $this->assertEquals(['subval'], $builder->getBindings());

        $builder->select('*');

        $this->assertSame('select * from "one"', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testSelectExpression(): void
    {
        $builder = $this->getBuilder();
        $builder->from('one')
            ->selectExpression(new Raw('1 + 1'), 'expr')
            ->selectExpression('2 + 2', 'expr2');

        $this->assertSame('select (1 + 1) as "expr", (2 + 2) as "expr2" from "one"', $builder->toSql());
    }

    public function testRawSelectionsAndGroupsKeepEachExpressionsBindings(): void
    {
        $expression = new Raw('sum(score + ?)');
        $builder = $this->getBuilder()->from('scores')
            ->selectRaw($expression, [1])
            ->selectRaw($expression, [2])
            ->groupByRaw(new Raw('score % ?'), [3]);

        $this->assertSame('select sum(score + ?), sum(score + ?) from "scores" group by score % ?', $builder->toSql());
        $this->assertSame([1, 2, 3], $builder->getBindings());
    }

    public function testSelectionAliasesAreSingleIdentifiers(): void
    {
        foreach (['a.b', 'x as y', 'data->x'] as $alias) {
            $builder = $this->getPostgresBuilder('prefix_');
            $builder->from('one')->selectSub(function ($query): void {
                $query->select('value')->from('two')->where('id', 1);
            }, $alias);

            $this->assertSame('select (select "value" from "prefix_two" where "id" = ?) as "' . $alias . '" from "prefix_one"', $builder->toSql());
            $this->assertSame([1], $builder->getBindings());

            $builder = $this->getPostgresBuilder('prefix_');
            $builder->from('one')->selectExpression(new Raw('1 + 1'), $alias);

            $this->assertSame('select (1 + 1) as "' . $alias . '" from "prefix_one"', $builder->toSql());
            $this->assertSame([], $builder->getBindings());
        }
    }

    public function testSelectPreservesKeyedRawExpressions(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->select(['is_admin' => new Raw('role = 1 as is_admin')]);

        $this->assertSame('select role = 1 as is_admin from "users"', $builder->toSql());
    }

    public function testAddSelectPreservesKeyedRawExpressions(): void
    {
        $builder = $this->getBuilder();
        $builder->from('users')->addSelect(['is_admin' => new Raw('role = 1 as is_admin')]);

        $this->assertSame('select role = 1 as is_admin from "users"', $builder->toSql());
    }

    public function testSelect(): void
    {
        $builder = $this->getBuilder();
        $builder->from('one')->select([
            'two',
            'three' => 'threee as threeee',
            'four' => $this->getBuilder()->from('tbl')->select('col'),
            'five' => new Raw('1 + 1'),
        ]);

        $this->assertSame('select "two", "threee" as "threeee", (select "col" from "tbl") as "four", 1 + 1 from "one"', $builder->toSql());
    }

    public function testUppercaseLeadingBooleansAreRemoved(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('name', '=', 'Taylor', 'AND');
        $this->assertSame('select * from "users" where "name" = ?', $builder->toSql());
    }

    public function testLowercaseLeadingBooleansAreRemoved(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('name', '=', 'Taylor', 'and');
        $this->assertSame('select * from "users" where "name" = ?', $builder->toSql());
    }

    public function testCaseInsensitiveLeadingBooleansAreRemoved(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('name', '=', 'Taylor', 'And');
        $this->assertSame('select * from "users" where "name" = ?', $builder->toSql());
    }

    public function testChunkWithLastChunkComplete(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect(['foo1', 'foo2']);
        $chunk2 = collect(['foo3', 'foo4']);
        $chunk3 = collect([]);

        $builder->expects('getOffset')->returns(null);
        $builder->expects('getLimit')->returns(null);
        $builder->expects('offset')->with(0)->returns($builder);
        $builder->expects('offset')->with(2)->returns($builder);
        $builder->expects('offset')->with(4)->returns($builder);
        $builder->expects('limit')->times(3)->with(2)->returns($builder);
        $builder->expects('get')->times(3)->returns($chunk1, $chunk2, $chunk3);

        $seen = [];

        $builder->chunk(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        });

        $this->assertSame([$chunk1, $chunk2], $seen);
    }

    public function testChunkWithLastChunkPartial(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect(['foo1', 'foo2']);
        $chunk2 = collect(['foo3']);

        $builder->expects('getOffset')->returns(null);
        $builder->expects('getLimit')->returns(null);
        $builder->expects('offset')->with(0)->returns($builder);
        $builder->expects('offset')->with(2)->returns($builder);
        $builder->expects('limit')->times(2)->with(2)->returns($builder);
        $builder->expects('get')->times(2)->returns($chunk1, $chunk2);

        $seen = [];

        $builder->chunk(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        });

        $this->assertSame([$chunk1, $chunk2], $seen);
    }

    public function testChunkCanBeStoppedByReturningFalse(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect(['foo1', 'foo2']);
        $builder->expects('getOffset')->returns(null);
        $builder->expects('getLimit')->returns(null);
        $builder->expects('offset')->with(0)->returns($builder);
        $builder->expects('limit')->with(2)->returns($builder);
        $builder->expects('get')->returns($chunk1);

        $seen = [];

        $builder->chunk(2, function (Collection $results) use (&$seen): false {
            $seen[] = $results;

            return false;
        });

        $this->assertSame([$chunk1], $seen);
    }

    public function testChunkWithCountZero(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $builder->expects('getOffset')->never();
        $builder->expects('getLimit')->never();
        $builder->expects('offset')->never();
        $builder->expects('limit')->never();
        $builder->expects('get')->never();

        foreach ([0, -1] as $count) {
            try {
                $builder->chunk($count, function (): never {
                    $this->fail('Should never be called.');
                });
                $this->fail('The nonpositive chunk size was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('The chunk size should be at least 1', $exception->getMessage());
            }
        }
    }

    public function testChunkByIdOnArrays(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect([['someIdField' => 1], ['someIdField' => 2]]);
        $chunk2 = collect([['someIdField' => 10], ['someIdField' => 11]]);
        $chunk3 = collect([]);
        $builder->expects('forPageAfterId')->with(2, null, 'someIdField')->returns($builder);
        $builder->expects('forPageAfterId')->with(2, 2, 'someIdField')->returns($builder);
        $builder->expects('forPageAfterId')->with(2, 11, 'someIdField')->returns($builder);
        $builder->expects('get')->times(3)->returns($chunk1, $chunk2, $chunk3);

        $seen = [];

        $builder->chunkById(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        }, 'someIdField');

        $this->assertSame([$chunk1, $chunk2], $seen);
    }

    public function testChunkPaginatesUsingIdWithLastChunkComplete(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect([(object) ['someIdField' => 1], (object) ['someIdField' => 2]]);
        $chunk2 = collect([(object) ['someIdField' => 10], (object) ['someIdField' => 11]]);
        $chunk3 = collect([]);
        $builder->expects('forPageAfterId')->with(2, null, 'someIdField')->returns($builder);
        $builder->expects('forPageAfterId')->with(2, 2, 'someIdField')->returns($builder);
        $builder->expects('forPageAfterId')->with(2, 11, 'someIdField')->returns($builder);
        $builder->expects('get')->times(3)->returns($chunk1, $chunk2, $chunk3);

        $seen = [];

        $builder->chunkById(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        }, 'someIdField');

        $this->assertSame([$chunk1, $chunk2], $seen);
    }

    public function testChunkPaginatesUsingIdWithLastChunkPartial(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect([(object) ['someIdField' => 1], (object) ['someIdField' => 2]]);
        $chunk2 = collect([(object) ['someIdField' => 10]]);
        $builder->expects('forPageAfterId')->with(2, null, 'someIdField')->returns($builder);
        $builder->expects('forPageAfterId')->with(2, 2, 'someIdField')->returns($builder);
        $builder->expects('get')->times(2)->returns($chunk1, $chunk2);

        $seen = [];

        $builder->chunkById(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        }, 'someIdField');

        $this->assertSame([$chunk1, $chunk2], $seen);
    }

    public function testChunkPaginatesUsingIdWithCountZero(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $builder->expects('getOffset')->never();
        $builder->expects('getLimit')->never();
        $builder->expects('forPageAfterId')->never();
        $builder->expects('get')->never();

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
    }

    public function testChunkPaginatesUsingIdWithAlias(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk1 = collect([(object) ['table_id' => 1], (object) ['table_id' => 10]]);
        $chunk2 = collect([]);
        $builder->expects('forPageAfterId')->with(2, null, 'table.id')->returns($builder);
        $builder->expects('forPageAfterId')->with(2, 10, 'table.id')->returns($builder);
        $builder->expects('get')->times(2)->returns($chunk1, $chunk2);

        $seen = [];

        $builder->chunkById(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        }, 'table.id', 'table_id');

        $this->assertSame([$chunk1], $seen);
    }

    public function testOrderedChunkByIdAcceptsAscendingSortDirection(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk = collect([(object) ['someIdField' => 1]]);
        $builder->expects('forPageAfterId')->with(2, null, 'someIdField')->returns($builder);
        $builder->expects('forPageBeforeId')->never();
        $builder->expects('get')->returns($chunk);

        $seen = [];

        $builder->orderedChunkById(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        }, 'someIdField', descending: SortDirection::Ascending);

        $this->assertSame([$chunk], $seen);
    }

    public function testChunkPaginatesUsingIdDesc(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'desc'];

        $chunk1 = collect([(object) ['someIdField' => 10], (object) ['someIdField' => 1]]);
        $chunk2 = collect([]);
        $builder->expects('forPageBeforeId')->with(2, null, 'someIdField')->returns($builder);
        $builder->expects('forPageBeforeId')->with(2, 1, 'someIdField')->returns($builder);
        $builder->expects('get')->times(2)->returns($chunk1, $chunk2);

        $seen = [];

        $builder->chunkByIdDesc(2, function (Collection $results) use (&$seen): void {
            $seen[] = $results;
        }, 'someIdField');

        $this->assertSame([$chunk1], $seen);
    }

    public function testOrderedLazyByIdAcceptsAscendingSortDirection(): void
    {
        $builder = $this->getMockQueryBuilder();
        $builder->orders[] = ['column' => 'foobar', 'direction' => 'asc'];

        $chunk = collect([(object) ['someIdField' => 1]]);
        $builder->expects('forPageAfterId')->with(2, null, 'someIdField')->returns($builder);
        $builder->expects('forPageBeforeId')->never();
        $builder->expects('get')->returns($chunk);

        $method = new ReflectionMethod($builder, 'orderedLazyById');

        $this->assertEquals(
            [(object) ['someIdField' => 1]],
            $method->invoke($builder, 2, 'someIdField', null, SortDirection::Ascending)->all()
        );
    }

    public function testPaginate(): void
    {
        $perPage = 16;
        $columns = ['test'];
        $pageName = 'page-name';
        $page = 1;
        $builder = $this->getMockQueryBuilder();
        $path = 'http://foo.bar?page=3';

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->expects('getCountForPagination')->returns(2);
        $builder->expects('forPage')->with($page, $perPage)->returns($builder);
        $builder->expects('get')->returns($results);

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->paginate($perPage, $columns, $pageName, $page);

        $this->assertEquals(new LengthAwarePaginator($results, 2, $perPage, $page, [
            'path' => $path,
            'pageName' => $pageName,
        ]), $result);
    }

    public function testPaginateWithDefaultArguments(): void
    {
        $perPage = 15;
        $pageName = 'page';
        $page = 1;
        $builder = $this->getMockQueryBuilder();
        $path = 'http://foo.bar?page=3';

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->expects('getCountForPagination')->returns(2);
        $builder->expects('forPage')->with($page, $perPage)->returns($builder);
        $builder->expects('get')->returns($results);

        Paginator::currentPageResolver(function () {
            return 1;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->paginate();

        $this->assertEquals(new LengthAwarePaginator($results, 2, $perPage, $page, [
            'path' => $path,
            'pageName' => $pageName,
        ]), $result);
    }

    public function testPaginateWithExplicitZeroPageDoesNotConsultResolver(): void
    {
        $builder = $this->getMockQueryBuilder();
        $results = collect([['test' => 'foo']]);

        Paginator::currentPageResolver(fn () => 9);

        $builder->expects('getCountForPagination')->returns(1);
        $builder->expects('forPage')->with(0, 15)->returns($builder);
        $builder->expects('get')->returns($results);

        $this->assertSame(1, $builder->paginate(page: 0)->currentPage());
    }

    public function testSimplePaginateWithExplicitZeroPageDoesNotConsultResolver(): void
    {
        $builder = $this->getMockQueryBuilder();

        Paginator::currentPageResolver(fn () => 9);

        $builder->expects('get')->returns(collect([['test' => 'foo']]));

        $this->assertSame(1, $builder->simplePaginate(page: 0)->currentPage());
        $this->assertSame(0, $builder->offset);
    }

    public function testPaginateWhenNoResults(): void
    {
        $perPage = 15;
        $pageName = 'page';
        $page = 1;
        $builder = $this->getMockQueryBuilder();
        $path = 'http://foo.bar?page=3';

        $results = [];

        $builder->expects('getCountForPagination')->returns(0);
        $builder->expects('forPage')->never();
        $builder->expects('get')->never();

        Paginator::currentPageResolver(function () {
            return 1;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->paginate();

        $this->assertEquals(new LengthAwarePaginator($results, 0, $perPage, $page, [
            'path' => $path,
            'pageName' => $pageName,
        ]), $result);
    }

    public function testPaginateWithSpecificColumns(): void
    {
        $perPage = 16;
        $columns = ['id', 'name'];
        $pageName = 'page-name';
        $page = 1;
        $builder = $this->getMockQueryBuilder();
        $path = 'http://foo.bar?page=3';

        $results = collect([['id' => 3, 'name' => 'Taylor'], ['id' => 5, 'name' => 'Mohamed']]);

        $builder->expects('getCountForPagination')->returns(2);
        $builder->expects('forPage')->with($page, $perPage)->returns($builder);
        $builder->expects('get')->returns($results);

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->paginate($perPage, $columns, $pageName, $page);

        $this->assertEquals(new LengthAwarePaginator($results, 2, $perPage, $page, [
            'path' => $path,
            'pageName' => $pageName,
        ]), $result);
    }

    public function testPaginateWithTotalOverride(): void
    {
        $perPage = 16;
        $columns = ['id', 'name'];
        $pageName = 'page-name';
        $page = 1;
        $builder = $this->getMockQueryBuilder();
        $path = 'http://foo.bar?page=3';

        $results = collect([['id' => 3, 'name' => 'Taylor'], ['id' => 5, 'name' => 'Mohamed']]);

        $builder->expects('getCountForPagination')->never();
        $builder->expects('forPage')->with($page, $perPage)->returns($builder);
        $builder->expects('get')->returns($results);

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->paginate($perPage, $columns, $pageName, $page, 10);

        $this->assertEquals(10, $result->total());
    }

    public function testCursorPaginateTruthfullyDeclaresItsIntegerPerPageBoundary(): void
    {
        // The shared cursor paginator requires an integer, so nullable metadata would promise an input that fails internally.
        $parameter = (new ReflectionMethod(Builder::class, 'cursorPaginate'))->getParameters()[0];

        $this->assertSame('int', (string) $parameter->getType());
    }

    public function testCursorPaginate(): void
    {
        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['test' => 'bar']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->orderBy('test');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select * from "foobar" where ("test" > ?) order by "test" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals(['bar'], $builder->bindings['where']);

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateMultipleOrderColumns(): void
    {
        $perPage = 16;
        $columns = ['test', 'another'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['test' => 'bar', 'another' => 'foo']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->orderBy('test')->orderBy('another');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['test' => 'foo', 'another' => 1], ['test' => 'bar', 'another' => 2]]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select * from "foobar" where ("test" > ? or ("test" = ? and ("another" > ?))) order by "test" asc, "another" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals(['bar', 'bar', 'foo'], $builder->bindings['where']);

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test', 'another'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWrapsOrderColumnsContainingParentheses(): void
    {
        $perPage = 16;
        $columns = ['*'];
        $cursorName = 'cursor-name';
        $column = 'id) or 1=1 or (id';
        $cursor = new Cursor([$column => 'bar', 'id' => 'foo']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->orderBy($column)->orderBy('id');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([[$column => 'baz', 'id' => 1], [$column => 'qux', 'id' => 2]]);

        $builder->onGet(function () use ($builder, $results): Collection {
            $this->assertSame(
                'select * from "foobar" where ("id) or 1=1 or (id" > ? or ("id) or 1=1 or (id" = ? and ("id" > ?))) order by "id) or 1=1 or (id" asc, "id" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals(['bar', 'bar', 'foo'], $builder->bindings['where']);

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path): string {
            return $path;
        });

        $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testKeysetIsolationDiscardsUnneededInnerOrdering(): void
    {
        $connection = $this->getConnection();
        $builder = new class($connection, new Grammar($connection), new Processor) extends Builder {
            /**
             * Require paging outside a custom SELECT clause.
             */
            protected function requiresKeysetIsolation(bool $limitSelectsRows): bool
            {
                return true;
            }
        };
        $builder->from('events')->orderBy('id')->orderByRaw('id + ?', [7])->orderBy('sequence')
            ->forPageBeforeId(2, 5)->setBindings([8], 'order');

        $this->assertSame(
            'select * from (select * from "events") as "cursor_table" where "id" < ? order by "id" desc limit 2',
            $builder->toSql()
        );
        $this->assertSame([5], $builder->getBindings());
        $builder->forPageBeforeId(2, 10, 'sequence');
        $this->assertSame(
            'select * from (select * from "events") as "cursor_table" where "id" < ? and "sequence" < ? order by "id" desc, "sequence" desc limit 2',
            $builder->toSql()
        );
        $this->assertSame([5, 10], $builder->getBindings());
    }

    public function testCursorPaginateWithDefaultArguments(): void
    {
        $perPage = 15;
        $cursorName = 'cursor';
        $cursor = new Cursor(['test' => 'bar']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->orderBy('test');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select * from "foobar" where ("test" > ?) order by "test" asc limit 16',
                $builder->toSql()
            );
            $this->assertEquals(['bar'], $builder->bindings['where']);

            return $results;
        });

        CursorPaginator::currentCursorResolver(function () use ($cursor) {
            return $cursor;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate();

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWhenNoResults(): void
    {
        $perPage = 15;
        $cursorName = 'cursor';
        $builder = $this->getMockQueryBuilder()->orderBy('test');
        $path = 'http://foo.bar?cursor=3';

        $results = [];

        $builder->expects('get')->returns(new Collection($results));

        CursorPaginator::currentCursorResolver(function () {
            return null;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate();

        $this->assertEquals(new CursorPaginator($results, $perPage, null, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test'],
        ]), $result);
    }

    public function testCursorPaginateWithSpecificColumns(): void
    {
        $perPage = 16;
        $columns = ['id', 'name'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['id' => 2]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->orderBy('id');

        $path = 'http://foo.bar?cursor=3';

        $results = collect([['id' => 3, 'name' => 'Taylor'], ['id' => 5, 'name' => 'Mohamed']]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select * from "foobar" where ("id" > ?) order by "id" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([2], $builder->bindings['where']);

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['id'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithMixedOrders(): void
    {
        $perPage = 16;
        $columns = ['foo', 'bar', 'baz'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['foo' => 1, 'bar' => 2, 'baz' => 3]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->orderBy('foo')->orderByDesc('bar')->orderBy('baz');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['foo' => 1, 'bar' => 2, 'baz' => 4], ['foo' => 1, 'bar' => 1, 'baz' => 1]]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select * from "foobar" where ("foo" > ? or ("foo" = ? and ("bar" < ? or ("bar" = ? and ("baz" > ?))))) order by "foo" asc, "bar" desc, "baz" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([1, 1, 2, 2, 3], $builder->bindings['where']);

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['foo', 'bar', 'baz'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithDynamicColumnInSelectRaw(): void
    {
        $perPage = 15;
        $cursorName = 'cursor';
        $cursor = new Cursor(['test' => 'bar']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->select('*')->selectRaw('(CONCAT(firstname, \' \', lastname)) as test')->orderBy('test');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select *, (CONCAT(firstname, \' \', lastname)) as test from "foobar" where ((CONCAT(firstname, \' \', lastname)) > ?) order by "test" asc limit 16',
                $builder->toSql()
            );
            $this->assertEquals(['bar'], $builder->bindings['where']);

            return $results;
        });

        CursorPaginator::currentCursorResolver(function () use ($cursor) {
            return $cursor;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate();

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithDynamicColumnWithCastInSelectRaw(): void
    {
        $perPage = 15;
        $cursorName = 'cursor';
        $cursor = new Cursor(['test' => 'bar']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->select('*')->selectRaw('(CAST(CONCAT(firstname, \' \', lastname) as VARCHAR)) as test')->orderBy('test');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select *, (CAST(CONCAT(firstname, \' \', lastname) as VARCHAR)) as test from "foobar" where ((CAST(CONCAT(firstname, \' \', lastname) as VARCHAR)) > ?) order by "test" asc limit 16',
                $builder->toSql()
            );
            $this->assertEquals(['bar'], $builder->bindings['where']);

            return $results;
        });

        CursorPaginator::currentCursorResolver(function () use ($cursor) {
            return $cursor;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate();

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithDynamicColumnInSelectSub(): void
    {
        $perPage = 15;
        $cursorName = 'cursor';
        $cursor = new Cursor(['test' => 'bar']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('foobar')->select('*')->selectSub('CONCAT(firstname, \' \', lastname)', 'test')->orderBy('test');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([['test' => 'foo'], ['test' => 'bar']]);

        $builder->onGet(function () use ($builder, $results) {
            $this->assertSame(
                'select *, (CONCAT(firstname, \' \', lastname)) as "test" from "foobar" where ((CONCAT(firstname, \' \', lastname)) > ?) order by "test" asc limit 16',
                $builder->toSql()
            );
            $this->assertEquals(['bar'], $builder->bindings['where']);

            return $results;
        });

        CursorPaginator::currentCursorResolver(function () use ($cursor) {
            return $cursor;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate();

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['test'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithUnionWheres(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $ts]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'start_time as created_at')->selectRaw("'video' as type")->from('videos');
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw("'news' as type")->from('news'));
        $builder->orderBy('created_at');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "start_time" as "created_at", \'video\' as type from "videos" where ("start_time" > ?)) union (select "id", "created_at", \'news\' as type from "news" where ("created_at" > ?)) order by "created_at" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([$ts], $builder->bindings['where']);
            $this->assertEquals([$ts, $ts], $builder->getBindings());
            $this->assertSame([], $builder->bindings['union']);

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateFiltersNestedUnionsAndRebuildsTheirBindings(): void
    {
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id')->from('videos')->where('active', 1)
            ->unionAll($this->getBuilder()->select('id')->from('news')->where('active', 2)
                ->unionAll($this->getBuilder()->select('id')->from('archives')->where('active', 3)))
            ->orderBy('id');
        $builder->onGet(function () use ($builder): Collection {
            $this->assertSame(
                '(select "id" from "videos" where "active" = ? and ("id" > ?)) union all ((select "id" from "news" where "active" = ? and ("id" > ?)) union all (select "id" from "archives" where "active" = ? and ("id" > ?))) order by "id" asc limit 11',
                $builder->toSql()
            );
            $this->assertSame([1, 2, 2, 2, 3, 2], $builder->getBindings());

            return new Collection;
        });
        $builder->cursorPaginate(10, cursor: new Cursor(['id' => 2]));

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithUnionSelectAndJoinBindings(): void
    {
        $timestamp = now()->toDateTimeString();
        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $timestamp]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'created_at')->selectRaw('? as type', ['video'])->from('videos');
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw('? as type', ['news'])->from('news')->join('authors', function (JoinClause $join): void {
            $join->on('authors.id', '=', 'news.author_id')->where('authors.active', true);
        }));
        $builder->orderBy('created_at');
        $path = 'http://foo.bar?cursor=' . $cursor->encode();
        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
        ]);
        $builder->onGet(function () use ($builder, $results, $timestamp): Collection {
            $this->assertSame(
                '(select "id", "created_at", ? as type from "videos" where ("created_at" > ?)) union (select "id", "created_at", ? as type from "news" inner join "authors" on "authors"."id" = "news"."author_id" and "authors"."active" = ? where ("created_at" > ?)) order by "created_at" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals(['video', $timestamp, 'news', true, $timestamp], $builder->getBindings());

            return $results;
        });
        Paginator::currentPathResolver(function () use ($path): string {
            return $path;
        });
        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);
        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithMultipleUnionsAndMultipleWheres(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $ts]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'start_time as created_at')->selectRaw("'video' as type")->from('videos');
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw("'news' as type")->from('news')->where('extra', 'first'));
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw("'podcast' as type")->from('podcasts')->where('extra', 'second'));
        $builder->orderBy('created_at');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
            ['id' => 3, 'created_at' => now()->toDateTimeString(), 'type' => 'podcasts'],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "start_time" as "created_at", \'video\' as type from "videos" where ("start_time" > ?)) union (select "id", "created_at", \'news\' as type from "news" where "extra" = ? and ("created_at" > ?)) union (select "id", "created_at", \'podcast\' as type from "podcasts" where "extra" = ? and ("created_at" > ?)) order by "created_at" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([$ts], $builder->bindings['where']);
            $this->assertEquals([$ts, 'first', $ts, 'second', $ts], $builder->getBindings());

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithUnionMultipleWheresMultipleOrders(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['id', 'created_at', 'type'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['id' => 1, 'created_at' => $ts, 'type' => 'news']);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'start_time as created_at', 'type')->from('videos')->where('extra', 'first');
        $builder->union($this->getBuilder()->select('id', 'created_at', 'type')->from('news')->where('extra', 'second'));
        $builder->union($this->getBuilder()->select('id', 'created_at', 'type')->from('podcasts')->where('extra', 'third'));
        $builder->orderBy('id')->orderByDesc('created_at')->orderBy('type');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->addDay()->toDateTimeString(), 'type' => 'video'],
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'podcast'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'podcast'],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "start_time" as "created_at", "type" from "videos" where "extra" = ? and ("id" > ? or ("id" = ? and ("start_time" < ? or ("start_time" = ? and ("type" > ?)))))) union (select "id", "created_at", "type" from "news" where "extra" = ? and ("id" > ? or ("id" = ? and ("created_at" < ? or ("created_at" = ? and ("type" > ?)))))) union (select "id", "created_at", "type" from "podcasts" where "extra" = ? and ("id" > ? or ("id" = ? and ("created_at" < ? or ("created_at" = ? and ("type" > ?)))))) order by "id" asc, "created_at" desc, "type" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals(['first', 1, 1, $ts, $ts, 'news'], $builder->bindings['where']);
            $this->assertEquals(['first', 1, 1, $ts, $ts, 'news', 'second', 1, 1, $ts, $ts, 'news', 'third', 1, 1, $ts, $ts, 'news'], $builder->getBindings());

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['id', 'created_at', 'type'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithWheresOnEveryUnionMember(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $ts]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'is_published', 'start_time as created_at')->selectRaw("'video' as type")->where('is_published', true)->from('videos');
        $builder->union($this->getBuilder()->select('id', 'is_published', 'created_at')->selectRaw("'news' as type")->where('is_published', true)->from('news'));
        $builder->orderBy('created_at');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video', 'is_published' => true],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news', 'is_published' => true],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "is_published", "start_time" as "created_at", \'video\' as type from "videos" where "is_published" = ? and ("start_time" > ?)) union (select "id", "is_published", "created_at", \'news\' as type from "news" where "is_published" = ? and ("created_at" > ?)) order by "created_at" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([true, $ts], $builder->bindings['where']);
            $this->assertEquals([true, $ts, true, $ts], $builder->getBindings());

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    /**
     * @param Closure(Builder): mixed $order
     */
    #[DataProvider('ordersACursorCannotRepresent')]
    public function testCursorPaginateRejectsAnOrderItCannotRepresentBeforeQuerying(Closure $order): void
    {
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'created_at')->from('news');
        $builder->union($this->getBuilder()->select('id', 'created_at')->from('archive'));
        $order($builder);
        $builder->orderBy('created_at');
        $builder->onGet(fn () => $this->fail('The query must not run.'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('order by that alias');

        $builder->cursorPaginate(16, cursor: new Cursor(['created_at' => '2027-01-01 00:00:00']));
    }

    /**
     * @return iterable<string, array{Closure(Builder): mixed}>
     */
    public static function ordersACursorCannotRepresent(): iterable
    {
        yield 'raw expression' => [static fn (Builder $query) => $query->orderByRaw('case when id = 3 then 0 else 1 end')];
        yield 'fixed list' => [static fn (Builder $query) => $query->inOrderOf('id', [3, 1, 2])];
        yield 'random' => [static fn (Builder $query) => $query->inRandomOrder()];
        yield 'expression with a direction' => [static fn (Builder $query) => $query->orderBy(new Raw('lower(title)'))];
    }

    #[TestWith([['id' => 5]])]
    #[TestWith([['created_at' => null]])]
    public function testCursorPaginateRejectsAClientCursorThatDoesNotMatchTheOrderBeforeQuerying(array $parameters): void
    {
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('news')->orderBy('created_at');
        $builder->onGet(fn () => $this->fail('The query must not run.'));

        $this->expectException(InvalidCursorException::class);

        try {
            $builder->cursorPaginate(16, cursor: (new Cursor($parameters))->encode());
        } finally {
            $this->assertSame([['column' => 'created_at', 'direction' => 'asc']], $builder->orders);
            $this->assertNull($builder->limit);
        }
    }

    public function testCursorPaginateRejectsAMismatchedCursorFromTheRequestResolver(): void
    {
        CursorPaginator::currentCursorResolver(static fn (): Cursor => new Cursor(['id' => 5]));
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('news')->orderBy('created_at');
        $builder->onGet(fn () => $this->fail('The query must not run.'));

        $this->expectException(InvalidCursorException::class);

        $builder->cursorPaginate(16);
    }

    public function testCursorPaginateKeepsTheProgrammerErrorForACursorBuiltInCode(): void
    {
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('news')->orderBy('created_at');

        $this->expectException(UnexpectedValueException::class);

        $builder->cursorPaginate(16, cursor: new Cursor(['id' => 5]));
    }

    #[TestWith([0])]
    #[TestWith([false])]
    public function testCursorPaginateAcceptsFalsyClientCursorValues(int|bool $value): void
    {
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->from('news')->orderBy('position');
        $builder->onGet(fn () => collect());

        $builder->cursorPaginate(16, cursor: (new Cursor(['position' => $value]))->encode());

        $this->assertSame([$value], $builder->getBindings());
    }

    public function testCursorPaginateWithUnionWheresReverseOrder(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $ts], false);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'start_time as created_at')->selectRaw("'video' as type")->from('videos');
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw("'news' as type")->from('news'));
        $builder->orderBy('created_at');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "start_time" as "created_at", \'video\' as type from "videos" where ("start_time" < ?)) union (select "id", "created_at", \'news\' as type from "news" where ("created_at" < ?)) order by "created_at" desc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([$ts], $builder->bindings['where']);
            $this->assertEquals([$ts, $ts], $builder->getBindings());

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithUnionWheresMultipleOrders(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $ts, 'id' => 1]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'start_time as created_at')->selectRaw("'video' as type")->from('videos');
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw("'news' as type")->from('news'));
        $builder->orderByDesc('created_at')->orderBy('id');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "start_time" as "created_at", \'video\' as type from "videos" where ("start_time" < ? or ("start_time" = ? and ("id" > ?)))) union (select "id", "created_at", \'news\' as type from "news" where ("created_at" < ? or ("created_at" = ? and ("id" > ?)))) order by "created_at" desc, "id" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([$ts, $ts, 1], $builder->bindings['where']);
            $this->assertEquals([$ts, $ts, 1, $ts, $ts, 1], $builder->getBindings());

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at', 'id'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testCursorPaginateWithUnionWheresAndAliassedOrderColumns(): void
    {
        $ts = now()->toDateTimeString();

        $perPage = 16;
        $columns = ['test'];
        $cursorName = 'cursor-name';
        $cursor = new Cursor(['created_at' => $ts]);
        $builder = $this->getQueryBuilderWithCapturedGet();
        $builder->select('id', 'start_time as created_at')->selectRaw("'video' as type")->from('videos');
        $builder->union($this->getBuilder()->select('id', 'created_at')->selectRaw("'news' as type")->from('news'));
        $builder->union($this->getBuilder()->select('id', 'init_at as created_at')->selectRaw("'podcast' as type")->from('podcasts'));
        $builder->orderBy('created_at');

        $path = 'http://foo.bar?cursor=' . $cursor->encode();

        $results = collect([
            ['id' => 1, 'created_at' => now()->toDateTimeString(), 'type' => 'video'],
            ['id' => 2, 'created_at' => now()->toDateTimeString(), 'type' => 'news'],
            ['id' => 3, 'created_at' => now()->toDateTimeString(), 'type' => 'podcast'],
        ]);

        $builder->onGet(function () use ($builder, $results, $ts) {
            $this->assertSame(
                '(select "id", "start_time" as "created_at", \'video\' as type from "videos" where ("start_time" > ?)) union (select "id", "created_at", \'news\' as type from "news" where ("created_at" > ?)) union (select "id", "init_at" as "created_at", \'podcast\' as type from "podcasts" where ("init_at" > ?)) order by "created_at" asc limit 17',
                $builder->toSql()
            );
            $this->assertEquals([$ts], $builder->bindings['where']);
            $this->assertEquals([$ts, $ts, $ts], $builder->getBindings());

            return $results;
        });

        Paginator::currentPathResolver(function () use ($path) {
            return $path;
        });

        $result = $builder->cursorPaginate($perPage, $columns, $cursorName, $cursor);

        $this->assertEquals(new CursorPaginator($results, $perPage, $cursor, [
            'path' => $path,
            'cursorName' => $cursorName,
            'parameters' => ['created_at'],
        ]), $result);

        $this->assertSame(1, $builder->getCalls);
    }

    public function testWhereExpression(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->where(
            new class implements ConditionExpression {
                public function getValue(BaseGrammar $grammar): string|int|float
                {
                    return '1 = 1';
                }
            }
        );
        $this->assertSame('select * from "orders" where 1 = 1', $builder->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testWhereRowValues(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereRowValues(['last_update', 'order_number'], '<', [1, 2]);
        $this->assertSame('select * from "orders" where ("last_update", "order_number") < (?, ?)', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->where('company_id', 1)->orWhereRowValues(['last_update', 'order_number'], '<', [1, 2]);
        $this->assertSame('select * from "orders" where "company_id" = ? or ("last_update", "order_number") < (?, ?)', $builder->toSql());

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereRowValues(['last_update', 'order_number'], '<', [1, new Raw('2')]);
        $this->assertSame('select * from "orders" where ("last_update", "order_number") < (?, 2)', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereRowValuesArityMismatch(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The number of columns must match the number of values'));

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereRowValues(['last_update'], '<', [1, 2]);
    }

    public function testWhereRowValuesInvalidOperator(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Invalid operator passed to whereRowValues method.'));

        $builder = $this->getBuilder();
        $builder->select('*')->from('orders')->whereRowValues(['last_update', 'order_number'], '< (1, 2) or 1=1 or (1, 2) <', [1, 2]);
    }

    public function testWhereJsonContainsMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonContains('options', ['en']);
        $this->assertSame('select * from `users` where json_contains(`options`, ?)', $builder->toSql());
        $this->assertEquals(['["en"]'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonContains('users.options->languages', ['en']);
        $this->assertSame('select * from `users` where json_contains(`users`.`options`, ?, \'$."languages"\')', $builder->toSql());
        $this->assertEquals(['["en"]'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonContains('options->languages', new Raw("'[\"en\"]'"));
        $this->assertSame('select * from `users` where `id` = ? or json_contains(`options`, \'["en"]\', \'$."languages"\')', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonOverlapsMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonOverlaps('options', ['en', 'fr']);
        $this->assertSame('select * from `users` where json_overlaps(`options`, ?)', $builder->toSql());
        $this->assertEquals(['["en","fr"]'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonOverlaps('users.options->languages', ['en', 'fr']);
        $this->assertSame('select * from `users` where json_overlaps(json_extract(`users`.`options`, \'$."languages"\'), ?)', $builder->toSql());
        $this->assertEquals(['["en","fr"]'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonOverlaps('options->languages', new Raw("'[\"en\", \"fr\"]'"));
        $this->assertSame('select * from `users` where `id` = ? or json_overlaps(json_extract(`options`, \'$."languages"\'), \'["en", "fr"]\')', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonContainsPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonContains('options', ['en']);
        $this->assertSame('select * from "users" where ("options")::jsonb @> ?', $builder->toSql());
        $this->assertEquals(['["en"]'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonContains('users.options->languages', ['en']);
        $this->assertSame('select * from "users" where ("users"."options"->\'languages\')::jsonb @> ?', $builder->toSql());
        $this->assertEquals(['["en"]'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonContains('options->languages', new Raw("'[\"en\"]'"));
        $this->assertSame('select * from "users" where "id" = ? or ("options"->\'languages\')::jsonb @> \'["en"]\'', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonContainsSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonContains('options', 'en')->toSql();
        $this->assertSame('select * from "users" where exists (select 1 from json_each("options") where "json_each"."value" is ?)', $builder->toSql());
        $this->assertEquals(['en'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonContains('users.options->language', 'en')->toSql();
        $this->assertSame('select * from "users" where exists (select 1 from json_each("users"."options", \'$."language"\') where "json_each"."value" is ?)', $builder->toSql());
        $this->assertEquals(['en'], $builder->getBindings());
    }

    public function testWhereJsonContainsSqliteKeepsTheJsonEachAliasUnprefixed(): void
    {
        $builder = $this->getSQLiteBuilder(prefix: 'prefix_');
        $builder->select('*')->from('users')->whereJsonContains('users.options', 'en');

        $this->assertSame('select * from "prefix_users" where exists (select 1 from json_each("prefix_users"."options") where "json_each"."value" is ?)', $builder->toSql());
    }

    public function testWhereJsonDoesntContainMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContain('options->languages', ['en']);
        $this->assertSame('select * from `users` where not json_contains(`options`, ?, \'$."languages"\')', $builder->toSql());
        $this->assertEquals(['["en"]'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntContain('options->languages', new Raw("'[\"en\"]'"));
        $this->assertSame('select * from `users` where `id` = ? or not json_contains(`options`, \'["en"]\', \'$."languages"\')', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonDoesntOverlapMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntOverlap('options->languages', ['en', 'fr']);
        $this->assertSame('select * from `users` where not json_overlaps(json_extract(`options`, \'$."languages"\'), ?)', $builder->toSql());
        $this->assertEquals(['["en","fr"]'], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntOverlap('options->languages', new Raw("'[\"en\", \"fr\"]'"));
        $this->assertSame('select * from `users` where `id` = ? or not json_overlaps(json_extract(`options`, \'$."languages"\'), \'["en", "fr"]\')', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonDoesntContainPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContain('options->languages', ['en']);
        $this->assertSame('select * from "users" where not ("options"->\'languages\')::jsonb @> ?', $builder->toSql());
        $this->assertEquals(['["en"]'], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntContain('options->languages', new Raw("'[\"en\"]'"));
        $this->assertSame('select * from "users" where "id" = ? or not ("options"->\'languages\')::jsonb @> \'["en"]\'', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonDoesntContainSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContain('options', 'en')->toSql();
        $this->assertSame('select * from "users" where not exists (select 1 from json_each("options") where "json_each"."value" is ?)', $builder->toSql());
        $this->assertEquals(['en'], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContain('users.options->language', 'en')->toSql();
        $this->assertSame('select * from "users" where not exists (select 1 from json_each("users"."options", \'$."language"\') where "json_each"."value" is ?)', $builder->toSql());
        $this->assertEquals(['en'], $builder->getBindings());
    }

    public function testWhereJsonContainsKeyMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('users.options->languages');
        $this->assertSame('select * from `users` where ifnull(json_contains_path(`users`.`options`, \'one\', \'$."languages"\'), 0)', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->language->primary');
        $this->assertSame('select * from `users` where ifnull(json_contains_path(`options`, \'one\', \'$."language"."primary"\'), 0)', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonContainsKey('options->languages');
        $this->assertSame('select * from `users` where `id` = ? or ifnull(json_contains_path(`options`, \'one\', \'$."languages"\'), 0)', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->languages[0][1]');
        $this->assertSame('select * from `users` where ifnull(json_contains_path(`options`, \'one\', \'$."languages"[0][1]\'), 0)', $builder->toSql());
    }

    public function testWhereJsonContainsKeyPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('users.options->languages');
        $this->assertSame('select * from "users" where coalesce(("users"."options")::jsonb ?? \'languages\', false)', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->language->primary');
        $this->assertSame('select * from "users" where coalesce(("options"->\'language\')::jsonb ?? \'primary\', false)', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonContainsKey('options->languages');
        $this->assertSame('select * from "users" where "id" = ? or coalesce(("options")::jsonb ?? \'languages\', false)', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->languages[0][1]');
        $this->assertSame('select * from "users" where case when jsonb_typeof(("options"->\'languages\'->0)::jsonb) = \'array\' then jsonb_array_length(("options"->\'languages\'->0)::jsonb) >= 2 else false end', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->languages[-1]');
        $this->assertSame('select * from "users" where case when jsonb_typeof(("options"->\'languages\')::jsonb) = \'array\' then jsonb_array_length(("options"->\'languages\')::jsonb) >= 1 else false end', $builder->toSql());
    }

    public function testWhereJsonContainsKeySqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('users.options->languages');
        $this->assertSame('select * from "users" where json_type("users"."options", \'$."languages"\') is not null', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->language->primary');
        $this->assertSame('select * from "users" where json_type("options", \'$."language"."primary"\') is not null', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonContainsKey('options->languages');
        $this->assertSame('select * from "users" where "id" = ? or json_type("options", \'$."languages"\') is not null', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonContainsKey('options->languages[0][1]');
        $this->assertSame('select * from "users" where json_type("options", \'$."languages"[0][1]\') is not null', $builder->toSql());
    }

    public function testWhereJsonDoesntContainKeyMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContainKey('options->languages');
        $this->assertSame('select * from `users` where not ifnull(json_contains_path(`options`, \'one\', \'$."languages"\'), 0)', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntContainKey('options->languages');
        $this->assertSame('select * from `users` where `id` = ? or not ifnull(json_contains_path(`options`, \'one\', \'$."languages"\'), 0)', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContainKey('options->languages[0][1]');
        $this->assertSame('select * from `users` where not ifnull(json_contains_path(`options`, \'one\', \'$."languages"[0][1]\'), 0)', $builder->toSql());
    }

    public function testWhereJsonDoesntContainKeyPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContainKey('options->languages');
        $this->assertSame('select * from "users" where not coalesce(("options")::jsonb ?? \'languages\', false)', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntContainKey('options->languages');
        $this->assertSame('select * from "users" where "id" = ? or not coalesce(("options")::jsonb ?? \'languages\', false)', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContainKey('options->languages[0][1]');
        $this->assertSame('select * from "users" where not case when jsonb_typeof(("options"->\'languages\'->0)::jsonb) = \'array\' then jsonb_array_length(("options"->\'languages\'->0)::jsonb) >= 2 else false end', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContainKey('options->languages[-1]');
        $this->assertSame('select * from "users" where not case when jsonb_typeof(("options"->\'languages\')::jsonb) = \'array\' then jsonb_array_length(("options"->\'languages\')::jsonb) >= 1 else false end', $builder->toSql());
    }

    public function testWhereJsonDoesntContainKeySqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonDoesntContainKey('options->languages');
        $this->assertSame('select * from "users" where not json_type("options", \'$."languages"\') is not null', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntContainKey('options->languages');
        $this->assertSame('select * from "users" where "id" = ? or not json_type("options", \'$."languages"\') is not null', $builder->toSql());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonDoesntContainKey('options->languages[0][1]');
        $this->assertSame('select * from "users" where "id" = ? or not json_type("options", \'$."languages"[0][1]\') is not null', $builder->toSql());
    }

    public function testWhereJsonLengthMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonLength('options', 0);
        $this->assertSame('select * from `users` where json_length(`options`) = ?', $builder->toSql());
        $this->assertEquals([0], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->whereJsonLength('users.options->languages', '>', 0);
        $this->assertSame('select * from `users` where json_length(`users`.`options`, \'$."languages"\') > ?', $builder->toSql());
        $this->assertEquals([0], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonLength('options->languages', new Raw('0'));
        $this->assertSame('select * from `users` where `id` = ? or json_length(`options`, \'$."languages"\') = 0', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonLength('options->languages', '>', new Raw('0'));
        $this->assertSame('select * from `users` where `id` = ? or json_length(`options`, \'$."languages"\') > 0', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonLengthPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonLength('options', 0);
        $this->assertSame('select * from "users" where jsonb_array_length(("options")::jsonb) = ?', $builder->toSql());
        $this->assertEquals([0], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereJsonLength('users.options->languages', '>', 0);
        $this->assertSame('select * from "users" where jsonb_array_length(("users"."options"->\'languages\')::jsonb) > ?', $builder->toSql());
        $this->assertEquals([0], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonLength('options->languages', new Raw('0'));
        $this->assertSame('select * from "users" where "id" = ? or jsonb_array_length(("options"->\'languages\')::jsonb) = 0', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonLength('options->languages', '>', new Raw('0'));
        $this->assertSame('select * from "users" where "id" = ? or jsonb_array_length(("options"->\'languages\')::jsonb) > 0', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testWhereJsonLengthSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonLength('options', 0);
        $this->assertSame('select * from "users" where json_array_length("options") = ?', $builder->toSql());
        $this->assertEquals([0], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->whereJsonLength('users.options->languages', '>', 0);
        $this->assertSame('select * from "users" where json_array_length("users"."options", \'$."languages"\') > ?', $builder->toSql());
        $this->assertEquals([0], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonLength('options->languages', new Raw('0'));
        $this->assertSame('select * from "users" where "id" = ? or json_array_length("options", \'$."languages"\') = 0', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());

        $builder = $this->getSQLiteBuilder();
        $builder->select('*')->from('users')->where('id', '=', 1)->orWhereJsonLength('options->languages', '>', new Raw('0'));
        $this->assertSame('select * from "users" where "id" = ? or json_array_length("options", \'$."languages"\') > 0', $builder->toSql());
        $this->assertEquals([1], $builder->getBindings());
    }

    public function testFrom(): void
    {
        $builder = $this->getBuilder();
        $builder->from($this->getBuilder()->from('users'), 'u');
        $this->assertSame('select * from (select * from "users") as "u"', $builder->toSql());

        $builder = $this->getBuilder();
        $eloquentBuilder = new EloquentBuilder($this->getBuilder());
        $builder->from($eloquentBuilder->from('users'), 'u');
        $this->assertSame('select * from (select * from "users") as "u"', $builder->toSql());
    }

    public function testFromSubWithoutAlias(): void
    {
        $errorReporting = error_reporting(E_ALL);

        set_error_handler(function (int $level, string $message, string $file = '', int $line = 0): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });

        try {
            $builder = $this->getBuilder();
            $builder->selectRaw('1')->from(function ($query) {
                $query->selectRaw('1 as a');
            });
            $this->assertSame('select 1 from (select 1 as a) as "hypervel_table"', $builder->toSql());

            $builder = $this->getMySqlBuilder();
            $builder->selectRaw('1')->from($this->getMySqlBuilder()->selectRaw('1 as a'));
            $this->assertSame('select 1 from (select 1 as a) as `hypervel_table`', $builder->toSql());
        } finally {
            restore_error_handler();

            error_reporting($errorReporting);
        }
    }

    public function testFromSub(): void
    {
        $builder = $this->getBuilder();
        $builder->fromSub(function ($query) {
            $query->select(new Raw('max(last_seen_at) as last_seen_at'))->from('user_sessions')->where('foo', '=', '1');
        }, 'sessions')->where('bar', '<', '10');
        $this->assertSame('select * from (select max(last_seen_at) as last_seen_at from "user_sessions" where "foo" = ?) as "sessions" where "bar" < ?', $builder->toSql());
        $this->assertEquals(['1', '10'], $builder->getBindings());

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->fromSub(['invalid'], 'sessions')->where('bar', '<', '10');
    }

    public function testFromSubWithPrefix(): void
    {
        $builder = $this->getBuilder(prefix: 'prefix_');
        $builder->fromSub(function ($query) {
            $query->select(new Raw('max(last_seen_at) as last_seen_at'))->from('user_sessions')->where('foo', '=', '1');
        }, 'sessions')->where('bar', '<', '10');
        $this->assertSame('select * from (select max(last_seen_at) as last_seen_at from "prefix_user_sessions" where "foo" = ?) as "prefix_sessions" where "bar" < ?', $builder->toSql());
        $this->assertEquals(['1', '10'], $builder->getBindings());
    }

    public function testFromSubWithoutBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->fromSub(function ($query) {
            $query->select(new Raw('max(last_seen_at) as last_seen_at'))->from('user_sessions');
        }, 'sessions');
        $this->assertSame('select * from (select max(last_seen_at) as last_seen_at from "user_sessions") as "sessions"', $builder->toSql());

        $this->expectException(TypeError::class);
        $builder = $this->getBuilder();
        $builder->fromSub(['invalid'], 'sessions');
    }

    public function testFromRaw(): void
    {
        $builder = $this->getBuilder();
        $builder->fromRaw(new Raw('(select max(last_seen_at) as last_seen_at from "user_sessions") as "sessions"'));
        $this->assertSame('select * from (select max(last_seen_at) as last_seen_at from "user_sessions") as "sessions"', $builder->toSql());
    }

    public function testFromRawWithWhereOnTheMainQuery(): void
    {
        $builder = $this->getBuilder();
        $builder->fromRaw(new Raw('(select max(last_seen_at) as last_seen_at from "sessions") as "last_seen_at"'))->where('last_seen_at', '>', '1520652582');
        $this->assertSame('select * from (select max(last_seen_at) as last_seen_at from "sessions") as "last_seen_at" where "last_seen_at" > ?', $builder->toSql());
        $this->assertEquals(['1520652582'], $builder->getBindings());
    }

    public function testFromQuestionMarkOperatorOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('roles', '?', 'superuser');
        $this->assertSame('select * from "users" where "roles" ?? ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('roles', '?|', 'superuser');
        $this->assertSame('select * from "users" where "roles" ??| ?', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->where('roles', '?&', 'superuser');
        $this->assertSame('select * from "users" where "roles" ??& ?', $builder->toSql());
    }

    public function testWhereColumnQuestionMarkOperatorOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereColumn('foo', '?', '_foo');
        $this->assertSame('select * from "users" where "foo" ?? "_foo"', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereColumn('foo', '?|', '_foo');
        $this->assertSame('select * from "users" where "foo" ??| "_foo"', $builder->toSql());

        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('users')->whereColumn('foo', '?&', '_foo');
        $this->assertSame('select * from "users" where "foo" ??& "_foo"', $builder->toSql());
    }

    public function testJoinQuestionMarkOperatorOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select(['countries.*', new Raw('count(users.*) as "users"')])->from('countries')->join('users', 'users.country_codes', '?', 'countries.code');
        $this->assertSame('select "countries".*, count(users.*) as "users" from "countries" inner join "users" on "users"."country_codes" ?? "countries"."code"', $builder->toSql());
    }

    public function testUseIndexMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('foo')->from('users')->useIndex('test_index');
        $this->assertSame('select `foo` from `users` use index (test_index)', $builder->toSql());

        $builder = $this->getMySqlBuilder();
        $builder->select('foo')->from('users')->useIndex('test_index, second_index');
        $this->assertSame('select `foo` from `users` use index (test_index, second_index)', $builder->toSql());
    }

    public function testForceIndexMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('foo')->from('users')->forceIndex('test_index');
        $this->assertSame('select `foo` from `users` force index (test_index)', $builder->toSql());
    }

    public function testIgnoreIndexMySql(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->select('foo')->from('users')->ignoreIndex('test_index');
        $this->assertSame('select `foo` from `users` ignore index (test_index)', $builder->toSql());
    }

    public function testIndexHintsOnMySqlUpdates(): void
    {
        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` use index (test_index) set `email` = ? where `id` = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->useIndex('test_index')->where('id', 1)->update(['email' => 'foo']));

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` ignore index (test_index) set `email` = ? where `id` = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->ignoreIndex('test_index')->where('id', 1)->update(['email' => 'foo']));

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` force index (primary) set `email` = ? where `id` in (?, ?) order by `id` asc limit 2', ['foo', 1, 2])->returns(2);
        $this->assertSame(2, $builder->from('users')->forceIndex('primary')->whereIn('id', [1, 2])->orderBy('id')->limit(2)->update(['email' => 'foo']));

        $builder = $this->getMySqlBuilder(prefix: 'prefix_');
        $builder->getConnection()->expects('update')->with('update `prefix_users` as `prefix_u` force index (primary) set `email` = ? where `prefix_u`.`id` = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users as u')->forceIndex('primary')->where('u.id', 1)->update(['email' => 'foo']));

        $builder = $this->getMySqlBuilder();
        $builder->getConnection()->expects('update')->with('update `users` force index (primary) inner join `orders` on `users`.`id` = `orders`.`user_id` set `email` = ? where `users`.`id` = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('primary')->join('orders', 'users.id', '=', 'orders.user_id')->where('users.id', 1)->update(['email' => 'foo']));

        $builder = $this->getMariaDbBuilder();
        $builder->getConnection()->expects('update')->with('update `users` force index (primary) set `email` = ? where `id` = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('primary')->where('id', 1)->update(['email' => 'foo']));
    }

    public function testIndexHintsOnMySqlDeletes(): void
    {
        foreach (['useIndex' => 'use', 'forceIndex' => 'force', 'ignoreIndex' => 'ignore'] as $method => $hint) {
            $builder = $this->getMySqlBuilder();
            $builder->getConnection()->expects('delete')->with("delete `users` from `users` {$hint} index (test_index) where `id` = ?", [1])->returns(1);
            $this->assertSame(1, $builder->from('users')->{$method}('test_index')->where('id', 1)->delete());
        }

        $builder = $this->getMySqlBuilder(prefix: 'prefix_');
        $builder->getConnection()->expects('delete')->with('delete `prefix_u` from `prefix_users` as `prefix_u` force index (primary) where `prefix_u`.`id` = ?', [1])->returns(1);
        $this->assertSame(1, $builder->from('users as u')->forceIndex('primary')->where('u.id', 1)->delete());

        $builder = $this->getMySqlBuilder(prefix: 'prefix_');
        $builder->getConnection()->expects('delete')->with('delete `prefix_u` from `prefix_users` as `prefix_u` force index (primary) inner join `prefix_orders` on `prefix_u`.`id` = `prefix_orders`.`user_id` and `prefix_orders`.`status` = ? where `prefix_u`.`id` = ?', ['paid', 1])->returns(1);
        $this->assertSame(1, $builder->from('users as u')->forceIndex('primary')->join('orders', static function (JoinClause $join): void {
            $join->on('u.id', '=', 'orders.user_id')->where('orders.status', 'paid');
        })->where('u.id', 1)->delete());

        $builder = $this->getMariaDbBuilder();
        $builder->getConnection()->expects('delete')->with('delete from `users` as `u` force index (primary) where `u`.`id` = ? order by `u`.`id` asc limit 1', [1])->returns(1);
        $this->assertSame(1, $builder->from('users as u')->forceIndex('primary')->where('u.id', 1)->orderBy('u.id')->limit(1)->delete());
    }

    #[TestWith(['forceIndex', 'orderBy', 'id'])]
    #[TestWith(['useIndex', 'limit', 1])]
    #[TestWith(['ignoreIndex', 'limit', 1])]
    public function testMySqlRejectsHintsOnOrderedOrLimitedDeletes(string $hint, string $modifier, int|string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MySQL cannot combine index hints with ORDER BY or LIMIT');

        $this->getMySqlBuilder()->from('users')->{$hint}('primary')->{$modifier}($value)->delete();
    }

    public function testUseIndexSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('foo')->from('users')->useIndex('test_index');
        $this->assertSame('select "foo" from "users"', $builder->toSql());
    }

    public function testForceIndexSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('foo')->from('users')->forceIndex('test_index');
        $this->assertSame('select "foo" from "users" indexed by test_index', $builder->toSql());
    }

    public function testForceIndexSqliteIgnoresPrimaryKey(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('foo')->from('users')->forceIndex('PRIMARY');
        $this->assertSame('select "foo" from "users"', $builder->toSql());
    }

    public function testForceIndexSqliteIgnoresMultipleIndexes(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('foo')->from('users')->forceIndex('test_index, other_index');
        $this->assertSame('select "foo" from "users"', $builder->toSql());
    }

    public function testForceIndexSqliteRejectsInvalidIndexNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Index name contains invalid characters.');

        $builder = $this->getSQLiteBuilder();
        $builder->select('foo')->from('users')->forceIndex('test_index, other index')->toSql();
    }

    public function testIgnoreIndexSqlite(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->select('foo')->from('users')->ignoreIndex('test_index');
        $this->assertSame('select "foo" from "users"', $builder->toSql());
    }

    public function testIndexHintsOnSqliteUpdates(): void
    {
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" indexed by test_index set "email" = ? where "id" = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('test_index')->where('id', 1)->update(['email' => 'foo']));

        // SQLite has no other hints, so they leave an update as it is.
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ? where "id" = ?', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->useIndex('test_index')->where('id', 1)->update(['email' => 'foo']));

        // A limited update selects its rows in a subquery, which takes the hint.
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ? where "rowid" in (select "users"."rowid" from "users" indexed by test_index where "id" > ? order by "id" asc limit 3)', ['foo', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('test_index')->where('id', '>', 1)->orderBy('id')->limit(3)->update(['email' => 'foo']));

        // So does a joined update, whose join bindings come before its where bindings.
        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('update')->with('update "users" set "email" = ? where "rowid" in (select "users"."rowid" from "users" indexed by test_index inner join "orders" on "users"."id" = "orders"."user_id" and "orders"."status" = ? where "users"."id" = ?)', ['foo', 'paid', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('test_index')->join('orders', static function (JoinClause $join): void {
            $join->on('users.id', '=', 'orders.user_id')->where('orders.status', '=', 'paid');
        })->where('users.id', 1)->update(['email' => 'foo']));
    }

    public function testIndexHintsOnSqliteDeletes(): void
    {
        $builder = $this->getSQLiteBuilder(prefix: 'prefix_');
        $builder->getConnection()->expects('delete')->with('delete from "prefix_users" as "prefix_u" indexed by test_index where "prefix_u"."id" = ?', [1])->returns(1);
        $this->assertSame(1, $builder->from('users as u')->forceIndex('test_index')->where('u.id', 1)->delete());

        foreach (['useIndex', 'ignoreIndex'] as $method) {
            $builder = $this->getSQLiteBuilder();
            $builder->getConnection()->expects('delete')->with('delete from "users" where "id" = ?', [1])->returns(1);
            $this->assertSame(1, $builder->from('users')->{$method}('test_index')->where('id', 1)->delete());
        }

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "rowid" in (select "users"."rowid" from "users" indexed by test_index where "id" > ? order by "id" asc limit 3)', [1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('test_index')->where('id', '>', 1)->orderBy('id')->limit(3)->delete());

        $builder = $this->getSQLiteBuilder();
        $builder->getConnection()->expects('delete')->with('delete from "users" where "rowid" in (select "users"."rowid" from "users" indexed by test_index inner join "orders" on "users"."id" = "orders"."user_id" and "orders"."status" = ? where "users"."id" = ?)', ['paid', 1])->returns(1);
        $this->assertSame(1, $builder->from('users')->forceIndex('test_index')->join('orders', static function (JoinClause $join): void {
            $join->on('users.id', '=', 'orders.user_id')->where('orders.status', 'paid');
        })->where('users.id', 1)->delete());
    }

    public function testClone(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users');
        $clone = $builder->clone()->where('email', 'foo');

        $this->assertNotSame($builder, $clone);
        $this->assertSame('select * from "users"', $builder->toSql());
        $this->assertSame('select * from "users" where "email" = ?', $clone->toSql());
    }

    public function testCloneWithout(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', 'foo')->orderBy('email');
        $clone = $builder->cloneWithout(['orders']);

        $this->assertSame('select * from "users" where "email" = ? order by "email" asc', $builder->toSql());
        $this->assertSame('select * from "users" where "email" = ?', $clone->toSql());

        $builder->select('id')->distinct()->useWritePdo();
        $clone = $builder->cloneWithout(['columns', 'distinct', 'useWritePdo']);

        $this->assertSame('select * from "users" where "email" = ? order by "email" asc', $clone->toSql());
        $this->assertNull($clone->columns);
        $this->assertFalse($clone->distinct);
        $this->assertFalse($clone->useWritePdo);
        $this->assertSame('select distinct "id" from "users" where "email" = ? order by "email" asc', $builder->toSql());
        $this->assertTrue($builder->useWritePdo);

        $connection = $this->getConnection();
        $builder = new class($connection, new Grammar($connection), new Processor) extends Builder {
            public ?int $limit = 10;
        };

        $this->assertNull($builder->cloneWithout(['limit'])->limit);
        $this->assertSame(10, $builder->limit);
    }

    public function testCloneWithoutResetsEachPropertyToNullOrItsDeclaredDefault(): void
    {
        $builder = $this->getBuilder();

        foreach ((new ReflectionClass(Builder::class))->getProperties() as $property) {
            $nullable = $property->getType()?->allowsNull() ?? true;

            if ($property->isStatic() || ! ($nullable || $property->hasDefaultValue())) {
                continue;
            }

            $this->assertSame(
                $nullable ? null : $property->getDefaultValue(),
                $property->getValue($builder->cloneWithout([$property->getName()])),
                $property->getName()
            );
        }
    }

    public function testCloneWithoutBindings(): void
    {
        $builder = $this->getBuilder();
        $builder->select('*')->from('users')->where('email', 'foo')->orderBy('email');
        $clone = $builder->cloneWithout(['wheres'])->cloneWithoutBindings(['where']);

        $this->assertSame('select * from "users" where "email" = ? order by "email" asc', $builder->toSql());
        $this->assertEquals([0 => 'foo'], $builder->getBindings());

        $this->assertSame('select * from "users" order by "email" asc', $clone->toSql());
        $this->assertSame([], $clone->getBindings());
    }

    public function testWhereVectorSimilarToOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('documents')->whereVectorSimilarTo('embedding', [1, 2, 3], minSimilarity: 0.4)->limit(10);

        $this->assertSame(
            'select * from "documents" where ("embedding" <=> ?) <= ? order by ("embedding" <=> ?) asc limit 10',
            $builder->toSql()
        );
        $this->assertSame(['[1,2,3]', 0.6, '[1,2,3]'], $builder->getBindings());
    }

    public function testWhereVectorSimilarToOnMariaDb(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->select('*')->from('documents')->whereVectorSimilarTo('embedding', [1, 2, 3], minSimilarity: 0.4)->limit(10);

        $this->assertSame(
            'select * from `documents` where vec_distance_cosine(`embedding`, vec_fromtext(?)) <= ? order by vec_distance_cosine(`embedding`, vec_fromtext(?)) asc limit 10',
            $builder->toSql()
        );
        $this->assertSame(['[1,2,3]', 0.6, '[1,2,3]'], $builder->getBindings());
    }

    public function testWhereVectorSimilarToThrowsOnUnsupportedGrammar(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Vector distance queries are only supported by Postgres and MariaDB.');

        $builder = $this->getMySqlBuilder();
        $builder->select('*')->from('documents')->whereVectorSimilarTo('embedding', [1, 2, 3]);
    }

    public function testWhereVectorSimilarToRejectsUnsupportedGrammarBeforeGeneratingEmbeddings(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Vector distance queries are only supported by Postgres and MariaDB.');

        $builder = $this->getMySqlBuilder();
        $builder->from('documents')->whereVectorSimilarTo('embedding', 'best wineries in Napa Valley');
    }

    public function testWhereVectorDistanceLessThanOnPostgres(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->select('*')->from('documents')->whereVectorDistanceLessThan('embedding', [1, 2, 3], 0.5);

        $this->assertSame('select * from "documents" where ("embedding" <=> ?) <= ?', $builder->toSql());
        $this->assertSame(['[1,2,3]', 0.5], $builder->getBindings());
    }

    public function testWhereVectorDistanceLessThanOnMariaDb(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->select('*')->from('documents')->whereVectorDistanceLessThan('embedding', [1, 2, 3], 0.5);

        $this->assertSame('select * from `documents` where vec_distance_cosine(`embedding`, vec_fromtext(?)) <= ?', $builder->toSql());
        $this->assertSame(['[1,2,3]', 0.5], $builder->getBindings());
    }

    public function testOrderByVectorDistanceOnMariaDb(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->select('*')->from('documents')->orderByVectorDistance('embedding', [1, 2, 3]);

        $this->assertSame('select * from `documents` order by vec_distance_cosine(`embedding`, vec_fromtext(?)) asc', $builder->toSql());
        $this->assertSame(['[1,2,3]'], $builder->getBindings());
    }

    public function testSelectVectorDistanceOnMariaDb(): void
    {
        $builder = $this->getMariaDbBuilder();
        $builder->from('documents')->selectVectorDistance('embedding', [1, 2, 3]);

        $this->assertSame('select vec_distance_cosine(`embedding`, vec_fromtext(?)) as `embedding_distance` from `documents`', $builder->toSql());
        $this->assertSame(['[1,2,3]'], $builder->getBindings());
    }

    public function testSelectVectorDistanceWithQualifiedColumnsAndExpressions(): void
    {
        foreach ([
            ['documents.embedding', '"documents"."embedding"', '`documents`.`embedding`'],
            [new Raw('embedding'), 'embedding', 'embedding'],
            [new Raw('documents.embedding'), 'documents.embedding', 'documents.embedding'],
        ] as [$column, $postgresColumn, $mariaDbColumn]) {
            $builder = $this->getPostgresBuilder();
            $builder->from('documents')->selectVectorDistance($column, [1, 2, 3]);

            $this->assertSame('select (' . $postgresColumn . ' <=> ?) as "embedding_distance" from "documents"', $builder->toSql());
            $this->assertSame(['[1,2,3]'], $builder->getBindings());

            $builder = $this->getMariaDbBuilder();
            $builder->from('documents')->selectVectorDistance($column, [1, 2, 3]);

            $this->assertSame('select vec_distance_cosine(' . $mariaDbColumn . ', vec_fromtext(?)) as `embedding_distance` from `documents`', $builder->toSql());
            $this->assertSame(['[1,2,3]'], $builder->getBindings());
        }
    }

    public function testSelectVectorDistanceWithCastExpression(): void
    {
        $builder = $this->getPostgresBuilder();
        $builder->from('documents')->selectVectorDistance(new Raw('CAST(documents.embedding AS vector)'), [1, 2, 3]);

        $this->assertSame('select (CAST(documents.embedding AS vector) <=> ?) as "embedding AS vector)_distance" from "documents"', $builder->toSql());
        $this->assertSame(['[1,2,3]'], $builder->getBindings());
    }

    public function testSelectVectorDistanceWithExplicitAlias(): void
    {
        $builder = $this->getPostgresBuilder('prefix_');
        $builder->from('documents')->selectVectorDistance('embedding', [1, 2, 3], 'a.b');

        $this->assertSame('select ("embedding" <=> ?) as "a.b" from "prefix_documents"', $builder->toSql());
        $this->assertSame(['[1,2,3]'], $builder->getBindings());

        $builder = $this->getMariaDbBuilder('prefix_');
        $builder->from('documents')->selectVectorDistance('embedding', [1, 2, 3], 'a.b');

        $this->assertSame('select vec_distance_cosine(`embedding`, vec_fromtext(?)) as `a.b` from `prefix_documents`', $builder->toSql());
        $this->assertSame(['[1,2,3]'], $builder->getBindings());
    }

    public function testToRawSql(): void
    {
        $connection = $this->getConnection();
        $connection->expects('prepareBindings')
            ->with(['foo'])
            ->returns(['foo']);
        $grammar = Double::for(new Grammar($connection))->passthru();
        $grammar->expects('substituteBindingsIntoRawSql')
            ->with('select * from "users" where "email" = ?', ['foo'])
            ->returns('select * from "users" where "email" = \'foo\'');
        $builder = new Builder($connection, $grammar, new Processor);
        $builder->select('*')->from('users')->where('email', 'foo');

        $this->assertSame('select * from "users" where "email" = \'foo\'', $builder->toRawSql());
    }

    /**
     * Create a connection mock for query compilation.
     *
     * @param class-string<Connection> $connectionClass
     */
    protected function getConnection(string $prefix = '', string $connectionClass = Connection::class): Connection&DoubleInterface
    {
        $connection = Double::for($connectionClass)->strict();
        $connection->allows('getDatabaseName')->returns('database');
        $connection->allows('getTablePrefix')->returns($prefix);

        if ($connection instanceof MySqlConnection) {
            $connection->allows('usesBackslashEscapes')->returns(true);
        }

        return $connection;
    }

    /**
     * Get a real relation backed by a query builder on the given database.
     *
     * @param class-string<Grammar> $grammarClass
     */
    protected function getRelationSubquery(string $database = 'database', string $grammarClass = Grammar::class): HasMany
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getDatabaseName')->returns($database);
        $connection->allows('getTablePrefix')->returns('');

        $query = new EloquentBuilder(new Builder(
            $connection,
            new $grammarClass($connection),
            Double::for(Processor::class)->strict(),
        ));
        $query->setModel(new QueryableSubqueryRelatedModel);

        $parent = new QueryableSubqueryParentModel;
        $parent->id = 7;
        $parent->exists = true;

        $relation = new HasMany(
            $query,
            $parent,
            'queryable_subquery_related.parent_id',
            'id',
        );
        $relation->select('score');

        return $relation;
    }

    /**
     * Assert retained subqueries carry only the outer statement's timeout.
     *
     * @param Closure(): Builder $newBuilder
     */
    protected function assertRetainedSubqueriesUseOuterStatementTimeout(
        Closure $newBuilder,
        string $outerSql,
        string $whereSql,
        string $existsSql,
        string $unionSql,
    ): void {
        $where = $newBuilder()->select('score')->from('scores')->where('active', true);
        $exists = $newBuilder()->selectRaw('1')->from('flags')->where('active', true);
        $union = $newBuilder()->from('archived_users')->where('active', true);

        $outer = $newBuilder()
            ->from('users')
            ->where('score', '>', $where)
            ->whereExists($exists)
            ->unionAll($union)
            ->timeout(5);

        $where->timeout(2);
        $exists->timeout(2);
        $union->timeout(2);

        $this->assertSame($outerSql, $outer->toSql());
        $this->assertSame($whereSql, $where->toSql());
        $this->assertSame($existsSql, $exists->toSql());
        $this->assertSame($unionSql, $union->toSql());
        $this->assertSame([true, true, true], $outer->getBindings());
    }

    /**
     * Assert that a timed embedded query is rejected before it is embedded.
     */
    protected function assertTimedEmbeddingRejectedBeforeQueryIsEmbedded(Builder $outer, Builder $embedded, Closure $accept): void
    {
        $outerSql = $outer->toSql();
        $outerBindings = $outer->getBindings();
        $embeddedSql = $embedded->toSql();
        $embeddedBindings = $embedded->getBindings();

        try {
            $accept();
            $this->fail('Expected the embedded query timeout to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'An embedded query cannot define its own timeout. Apply the timeout to the outer query instead.',
                $exception->getMessage()
            );
        }

        $this->assertSame($outerSql, $outer->toSql());
        $this->assertSame($outerBindings, $outer->getBindings());
        $this->assertSame($embeddedSql, $embedded->toSql());
        $this->assertSame($embeddedBindings, $embedded->getBindings());
    }

    /**
     * Create a query builder with the base grammar.
     */
    protected function getBuilder(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix);
        $grammar = new Grammar($connection);
        $processor = Double::for(Processor::class)->strict();

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a PostgreSQL query builder.
     */
    protected function getPostgresBuilder(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix);
        $grammar = new PostgresGrammar($connection);
        $processor = Double::for(Processor::class)->strict();

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a MySQL query builder.
     */
    protected function getMySqlBuilder(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix, connectionClass: MySqlConnection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = Double::for(Processor::class)->strict();

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a MariaDB query builder.
     */
    protected function getMariaDbBuilder(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix, connectionClass: MariaDbConnection::class);
        $grammar = new MariaDbGrammar($connection);
        $processor = Double::for(Processor::class)->strict();

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a SQLite query builder.
     */
    protected function getSQLiteBuilder(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix);
        $grammar = new SQLiteGrammar($connection);
        $processor = Double::for(Processor::class)->strict();

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a SQLite query builder for a schema with an auto-increment sequence.
     */
    protected function getSQLiteTruncateBuilder(?string $schema = null, string $prefix = ''): Builder
    {
        $builder = $this->getSQLiteBuilder($prefix);
        $connection = $builder->getConnection();
        $schemaBuilder = Double::for(SchemaBuilder::class)->strict();
        $schemaBuilder->expects('parseSchemaAndTable')->returns([$schema, 'users']);
        $connection->expects('getSchemaBuilder')->returns($schemaBuilder);
        $connection->expects('withoutPretending')->resolves(static fn (Closure $callback): mixed => $callback());
        $connection->expects('scalar')->with(Argument::any(), [$schema, $prefix . 'users'], false)->returns($schema ?? 'main');

        return $builder->from($schema === null ? 'users' : $schema . '.users');
    }

    /**
     * Create a MySQL query builder with its processor.
     */
    protected function getMySqlBuilderWithProcessor(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix, connectionClass: MySqlConnection::class);
        $grammar = new MySqlGrammar($connection);
        $processor = new MySqlProcessor;

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a PostgreSQL query builder with its processor.
     */
    protected function getPostgresBuilderWithProcessor(string $prefix = ''): Builder
    {
        $connection = $this->getConnection(prefix: $prefix);
        $grammar = new PostgresGrammar($connection);
        $processor = new PostgresProcessor;

        return new Builder($connection, $grammar, $processor);
    }

    /**
     * Create a real builder whose query execution can be inspected.
     */
    protected function getQueryBuilderWithCapturedGet(): QueryBuilderTestGetStub
    {
        // Nested queries use new static, which must construct an initialized builder.
        return new QueryBuilderTestGetStub(
            $connection = $this->getConnection(),
            new Grammar($connection),
            new Processor,
        );
    }

    /**
     * Create a connection that records its select and cursor statements and returns the same rows for each.
     */
    protected function getRecordingConnection(): PdoConnection
    {
        return new class(static fn () => throw new RuntimeException('This connection has no PDO.'), 'database') extends PdoConnection {
            /**
             * The rows every statement returns.
             *
             * @var list<array<string, mixed>>
             */
            public array $rows = [
                ['id' => 1, 'name' => 'taylor', 'aggregate' => 2],
                ['id' => 2, 'name' => 'dayle', 'aggregate' => 2],
            ];

            /**
             * The statements run, each with its bindings, read flag and fetch arguments.
             *
             * @var list<array{string, string, array<mixed>, bool, array<mixed>}>
             */
            public array $statements = [];

            /**
             * The exception a select throws in place of returning rows.
             */
            public ?RuntimeException $failure = null;

            public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->statements[] = ['select', $query, $bindings, $useReadPdo, $fetchUsing];

                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $this->rows;
            }

            public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
            {
                $this->statements[] = ['cursor', $query, $bindings, $useReadPdo, $fetchUsing];

                yield from $this->rows;
            }
        };
    }

    /**
     * Create a partially mocked query builder.
     */
    protected function getMockQueryBuilder(): Builder&DoubleInterface
    {
        return Double::for(new Builder(
            $connection = $this->getConnection(),
            new Grammar($connection),
            new Processor,
        ))->passthru();
    }
}

class QueryBuilderTestGetStub extends Builder
{
    protected Closure $getCallback;

    public int $getCalls = 0;

    /**
     * Set the callback that inspects query execution.
     */
    public function onGet(Closure $callback): void
    {
        $this->getCallback = $callback;
    }

    /**
     * Capture query execution without contacting the database.
     */
    public function get(ExpressionContract|array|string $columns = ['*']): Collection
    {
        ++$this->getCalls;

        return ($this->getCallback)($columns);
    }
}

class DatabaseQueryBuilderWithCustomBindings extends Builder
{
    /**
     * Create a query builder with an additional binding slot.
     */
    public function __construct(ConnectionInterface $connection, ?Grammar $grammar = null, ?Processor $processor = null)
    {
        parent::__construct($connection, $grammar, $processor);

        $this->bindings = ['expressions' => []] + $this->bindings;
    }
}

class QueryableSubqueryParentModel extends Model
{
    protected ?string $table = 'queryable_subquery_parents';

    public bool $timestamps = false;
}

class QueryableSubqueryRelatedModel extends Model
{
    protected ?string $table = 'queryable_subquery_related';

    public bool $timestamps = false;
}
