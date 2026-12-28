<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Connection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\Grammars\PostgresGrammar;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\Str;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PDO;
use ReflectionClass;
use Stringable;
use TypeError;

use function array_fill;
use function count;
use function fclose;
use function implode;
use function is_int;
use function range;
use function strtolower;

class DatabaseQueryGrammarTest extends TestCase
{
    use VerifiesDoubles;

    public function testJsonContainsBindingRejectsUnencodableValues(): void
    {
        $this->expectException(JsonException::class);

        (new Grammar(Double::for(Connection::class)->strict()))->prepareBindingForJsonContains(NAN);
    }

    public function testWrapIdentifierEscapesOneIdentifierWithoutApplyingTheTablePrefix(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getTablePrefix')->never();

        $grammar = new Grammar($connection);

        $this->assertSame('"a""b"', $grammar->wrapIdentifier('a"b'));
        $this->assertSame('"users"', $grammar->wrapIdentifier('users'));
        $this->assertSame('`a``b`', (new MySqlGrammar($connection))->wrapIdentifier('a`b'));
    }

    public function testQualifiedColumnsPrefixOnlyTheTableSegment(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('app_');
        $grammar = new Grammar($connection);

        $this->assertSame('"id"', $grammar->wrap('id'));
        $this->assertSame('"app_users"."id"', $grammar->wrap('users.id'));
        $this->assertSame('"main"."app_users"."id"', $grammar->wrap('main.users.id'));
        $this->assertSame('"main"."app_users".*', $grammar->wrap('main.users.*'));
    }

    public function testWrapPassesUnqualifiedColumnsToAnOverriddenWrapSegments(): void
    {
        $grammar = new class(Double::for(Connection::class)->strict()) extends Grammar {
            /**
             * Wrap the given value segments.
             */
            protected function wrapSegments(array $segments): string
            {
                return 'custom.' . parent::wrapSegments($segments);
            }
        };

        $this->assertSame('custom."id"', $grammar->wrap('id'));
    }

    public function testParameterizeUsesPlaceHoldersAndExpressionValues(): void
    {
        $grammar = new Grammar(Double::for(Connection::class)->strict());

        $this->assertSame('?, ?, now(), 5, ?', $grammar->parameterize([1, 'a', new Expression('now()'), new Expression(5), null]));
        $this->assertSame('?, ?', $grammar->parameterize(['first' => 1, 'second' => 2]));
        $this->assertSame('', $grammar->parameterize([]));
    }

    public function testParameterizeCallsAnOverriddenParameterForEveryValue(): void
    {
        $grammar = new class(Double::for(Connection::class)->strict()) extends Grammar {
            public function parameter(mixed $value): string
            {
                return is_int($value) ? '?::int' : parent::parameter($value);
            }
        };

        $this->assertSame('?::int, ?, now()', $grammar->parameterize([1, 'a', new Expression('now()')]));
        $this->assertSame('?, ?::int', $grammar->parameterize(['a', 2]));
    }

    public function testParameterizeUsesAnOverriddenIsExpressionForEveryValue(): void
    {
        $grammar = new class(Double::for(Connection::class)->strict()) extends Grammar {
            public function isExpression(mixed $value): bool
            {
                return parent::isExpression($value) && $value->getValue($this) !== 'bound';
            }
        };

        $this->assertSame('?, now()', $grammar->parameterize([new Expression('bound'), new Expression('now()')]));
        $this->assertSame('now(), ?', $grammar->parameterize([new Expression('now()'), new Expression('bound')]));
    }

    public function testWhereRawReturnsStringWhenExpressionPassed(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $grammar = new Grammar($connection);
        $builder = new Builder($connection, $grammar);
        $reflection = new ReflectionClass($grammar);
        $method = $reflection->getMethod('whereRaw');
        $expressionArray = ['sql' => new Expression('select * from "users"')];

        $rawQuery = $method->invoke($grammar, $builder, $expressionArray);

        $this->assertSame('select * from "users"', $rawQuery);
    }

    public function testWhereRawReturnsStringWhenStringPassed(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $grammar = new Grammar($connection);
        $builder = new Builder($connection, $grammar);
        $reflection = new ReflectionClass($grammar);
        $method = $reflection->getMethod('whereRaw');
        $stringArray = ['sql' => 'select * from "users"'];

        $rawQuery = $method->invoke($grammar, $builder, $stringArray);

        $this->assertSame('select * from "users"', $rawQuery);
    }

    public function testCompileOrdersAcceptsExpression(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $grammar = new Grammar($connection);
        $builder = new Builder($connection, $grammar);

        $orders = [
            ['sql' => new Expression('length("name") desc')], // mimics orderByRaw(DB::raw(...))
        ];

        $ref = new ReflectionClass($grammar);
        $method = $ref->getMethod('compileOrders'); // protected
        $sql = $method->invoke($grammar, $builder, $orders);

        $this->assertSame('order by length("name") desc', strtolower($sql));
    }

    public function testCompileOrdersAcceptsExpressionWithPlaceholders(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $grammar = new Grammar($connection);
        $builder = new Builder($connection, $grammar);

        $orders = [
            ['sql' => new Expression('field(status, ?, ?) asc')],
        ];

        $ref = new ReflectionClass($grammar);
        $method = $ref->getMethod('compileOrders');
        $sql = $method->invoke($grammar, $builder, $orders);

        $this->assertSame('order by field(status, ?, ?) asc', strtolower($sql));
    }

    public function testRawSqlBindingSubstitutionPreservesParserSemantics(): void
    {
        $resource = fopen('php://memory', 'r');
        $resourceIdentity = (string) $resource;

        try {
            $connection = Double::for(Connection::class)->strict();
            $connection->expects('escape')->with('first', false)->returns("'first'");
            $connection->expects('escape')->with($resourceIdentity, false)->returns("'resource'");

            $sql = (new Grammar($connection))->substituteBindingsIntoRawSql(
                "select ?, '?', ??, ?, ?",
                ['first', $resource]
            );

            $this->assertSame("select 'first', '?', ??, 'resource', ?", $sql);
        } finally {
            fclose($resource);
        }
    }

    public function testRawSqlBindingSubstitutionRendersLiveAndClosedResourceIdentities(): void
    {
        $liveResource = fopen('php://memory', 'r');
        $closedResource = fopen('php://memory', 'r');
        $liveResourceIdentity = (string) $liveResource;
        $closedResourceIdentity = (string) $closedResource;

        fclose($closedResource);

        try {
            $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');

            $sql = $connection->getQueryGrammar()->substituteBindingsIntoRawSql(
                'select ?, ?',
                [$liveResource, $closedResource]
            );

            $this->assertSame(
                "select '{$liveResourceIdentity}', '{$closedResourceIdentity}'",
                $sql
            );
        } finally {
            fclose($liveResource);
        }
    }

    public function testRawSqlBindingSubstitutionUsesDriverBinaryEscapingForBinaryParameters(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');
        $binary = new BinaryParameter("\x00\xFF");

        $this->assertSame(
            "select x'00ff'",
            $connection->getQueryGrammar()->substituteBindingsIntoRawSql('select ?', [$binary])
        );
        $this->assertSame(
            "select * from \"records\" where \"payload\" = x'00ff'",
            $connection->table('records')->where('payload', $binary)->toRawSql()
        );
    }

    public function testRawSqlBindingSubstitutionPreservesGrammarEscapeOverrideSignatureForBinaryParameters(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');
        $grammar = new class($connection) extends Grammar {
            public bool $usedBinaryEscape = false;

            public function escape(string|float|int|bool|null $value, bool $binary = false): string
            {
                $this->usedBinaryEscape = $binary;

                return parent::escape($value, $binary);
            }
        };

        $this->assertSame(
            "select x'00ff'",
            $grammar->substituteBindingsIntoRawSql('select ?', [new BinaryParameter("\x00\xFF")])
        );
        $this->assertTrue($grammar->usedBinaryEscape);
    }

    public function testRawSqlBindingSubstitutionHandlesLongBindingLists(): void
    {
        $bindings = range(1, 250);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('escape')
            ->times(count($bindings))
            ->resolves(static fn (int $value, bool $binary): string => (string) $value);

        $sql = (new Grammar($connection))->substituteBindingsIntoRawSql(
            implode(', ', array_fill(0, count($bindings), '?')),
            $bindings
        );

        $this->assertSame(implode(', ', $bindings), $sql);
    }

    public function testRawSqlBindingSubstitutionCopiesTheTextAroundItsMarks(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('escape')->resolves(static fn (string $value, bool $binary): string => "<{$value}>");
        $grammar = new Grammar($connection);

        $queries = [
            'select 1' => 'select 1',
            '?' => '<a>',
            'select ? from dual' => 'select <a> from dual',
            // A backslash that escapes nothing is copied, at the end of the query too.
            "select 'a\\b', ?\\" => "select 'a\\b', <a>\\",
            "select 'it''s ?', ?, '\\'?'" => "select 'it''s ?', <a>, '\\'?'",
            'select ??, ?' => 'select ??, <a>',
            "select ?, '" => "select <a>, '",
        ];

        foreach ($queries as $sql => $expected) {
            $this->assertSame($expected, $grammar->substituteBindingsIntoRawSql($sql, ['a']), $sql);
        }
    }

    public function testPlainUpdateColumnsCompileTheSameThroughAGrammarThatGroupsThem(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');

        $columns = ['name' => 'Taylor', 'options' => ['a' => 1], 'votes' => new Expression('(select 30)')];
        $values = ['name' => 'Taylor', 'options' => ['a' => 1], 'votes' => fn () => [30]];

        // The stock grammars skip the grouping for plain column names. MySQL groups for a joined update only.
        $grammars = [
            [new PostgresGrammar($connection), new class($connection) extends PostgresGrammar {
                use GroupsEveryUpdateColumn;
            }, false],
            [new SQLiteGrammar($connection), new class($connection) extends SQLiteGrammar {
                use GroupsEveryUpdateColumn;
            }, false],
            [new MySqlGrammar($connection), new class($connection) extends MySqlGrammar {
                use GroupsEveryUpdateColumn;
            }, true],
        ];

        foreach ($grammars as [$stock, $grouping, $joined]) {
            $query = (new Builder($connection, $stock, Double::for(Processor::class)->strict()))->from('users')->where('id', 1);
            $prepare = 'prepareBindingsForUpdate';

            if ($joined) {
                $query->join('contacts', 'users.id', '=', 'contacts.user_id');
                $prepare = 'prepareBindingsForUpdateWithJoins';
            }

            $this->assertSame($grouping->compileUpdate($query, $columns), $stock->compileUpdate($query, $columns), $stock::class);
            $this->assertSame(
                $grouping->{$prepare}($query->getRawBindings(), $values),
                $stock->{$prepare}($query->getRawBindings(), $values),
                $stock::class
            );
            $this->assertSame(2, $grouping->grouped, $stock::class);
        }
    }

    public function testColumnizeWrapsStringableColumnsPreservesStringableExpressionsAndRejectsNull(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $grammar = new Grammar($connection);

        $stringableExpression = new class('count(*)') extends Expression implements Stringable {
            /**
             * Return a string representation that would differ if coerced instead of treated as an expression.
             */
            public function __toString(): string
            {
                return 'coerced_name';
            }
        };

        $this->assertSame('"name", "2024", count(*)', $grammar->columnize([Str::of('name'), 2024, $stringableExpression]));

        $this->expectException(TypeError::class);
        $grammar->columnize([null]);
    }

    public function testGroupedJsonUpdateWithNumericColumnNameCompilesAcrossGrammars(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');

        $mysqlConnection = Double::for(MySqlConnection::class)->strict();
        $mysqlConnection->allows('getTablePrefix')->returns('');
        $mysqlConnection->allows('usesBackslashEscapes')->returns(true);

        $cases = [
            [
                $connection,
                new SQLiteGrammar($connection),
                false,
                'update "users" set "123" = json_set(ifnull("123", json(\'{}\')), \'$."a"\', json(?))',
            ],
            [
                $connection,
                new PostgresGrammar($connection),
                false,
                'update "users" set "123" = jsonb_set("123"::jsonb, \'{"a"}\', ?)',
            ],
            [
                $mysqlConnection,
                new MySqlGrammar($mysqlConnection),
                true,
                'update `users` inner join `contacts` on `users`.`id` = `contacts`.`user_id` set `123` = json_set(`123`, \'$."a"\', ?)',
            ],
        ];

        foreach ($cases as [$caseConnection, $grammar, $joined, $expected]) {
            $query = (new Builder($caseConnection, $grammar, Double::for(Processor::class)->strict()))->from('users');

            if ($joined) {
                $query->join('contacts', 'users.id', '=', 'contacts.user_id');
            }

            $this->assertSame($expected, $grammar->compileUpdate($query, ['123->a' => 1]), $grammar::class);
        }
    }

    public function testParameterizeUsesOnePlaceholderPerBoundValue(): void
    {
        $grammar = new Grammar(Double::for(Connection::class)->strict());

        $this->assertSame('', $grammar->parameterize([]));
        $this->assertSame('?', $grammar->parameterize([1]));
        $this->assertSame('?, ?, ?', $grammar->parameterize([1, 'two', null]));
        $this->assertSame('?, now(), ?', $grammar->parameterize([1, new Expression('now()'), 3]));
    }

    public function testParameterizeAsksAGrammarThatCustomizesItsParameters(): void
    {
        $connection = Double::for(Connection::class)->strict();

        $named = new class($connection) extends Grammar {
            /**
             * Get the appropriate query parameter place-holder for a value.
             */
            public function parameter(mixed $value): string
            {
                return ':value';
            }
        };

        $counting = new class($connection) extends Grammar {
            public int $asked = 0;

            /**
             * Determine if the given value is a raw expression.
             */
            public function isExpression(mixed $value): bool
            {
                ++$this->asked;

                return parent::isExpression($value);
            }
        };

        $this->assertSame(':value, :value', $named->parameterize([1, 2]));
        $this->assertSame('?, ?, ?', $counting->parameterize([1, 2, 3]));
        $this->assertSame(3, $counting->asked);
    }

    public function testLeadingBooleanIsRemovedInAnyCase(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $grammar = new Grammar($connection);
        $builder = new Builder($connection, $grammar, Double::for(Processor::class)->strict());

        $builder->from('users')->where('id', '=', 1, 'AND')->where('name', '=', 'a', 'OR');

        $this->assertSame('select * from "users" where "id" = ? or "name" = ?', $builder->toSql());
    }
}

trait GroupsEveryUpdateColumn
{
    public int $grouped = 0;

    /**
     * Group update values by column in order of first appearance.
     */
    protected function groupJsonColumnsForUpdate(array $values): ?array
    {
        ++$this->grouped;

        $groups = [];

        foreach ($values as $key => $value) {
            $groups[$key][$key] = $value;
        }

        return $groups;
    }
}
