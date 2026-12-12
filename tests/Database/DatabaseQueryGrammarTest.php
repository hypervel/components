<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Connection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PDO;
use ReflectionClass;

use function array_fill;
use function count;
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
            public function parameter(mixed $value): string|int|float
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
}
