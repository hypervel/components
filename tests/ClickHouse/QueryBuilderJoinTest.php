<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\JoinClause;
use Hypervel\ClickHouse\Query\JoinStrictness;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class QueryBuilderJoinTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('supportedJoins')]
    public function testSupportedJoinTypesRetainTheirMatchingAndDistributionOptions(string $type, ?JoinStrictness $strictness): void
    {
        $query = $this->query()->from('events')->join('targets', 'events.id', '=', 'targets.id', type: $type, strictness: $strictness, global: true);
        $header = 'global ' . $type . ($strictness === null ? '' : ' ' . $strictness->value);

        $this->assertSame("select * from `events` {$header} join `targets` on `events`.`id` = `targets`.`id`", $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    /**
     * Provide combinations supported by the minimum server version.
     */
    public static function supportedJoins(): iterable
    {
        foreach (['inner', 'left', 'right', 'full', 'cross'] as $type) {
            yield $type => [$type, null];
        }

        foreach ([
            'inner' => [JoinStrictness::Any, JoinStrictness::All, JoinStrictness::Asof],
            'left' => JoinStrictness::cases(),
            'right' => [JoinStrictness::Any, JoinStrictness::All, JoinStrictness::Semi, JoinStrictness::Anti],
            'full' => [JoinStrictness::Any, JoinStrictness::All],
        ] as $type => $strictnesses) {
            foreach ($strictnesses as $strictness) {
                yield $type . ' ' . $strictness->value => [$type, $strictness];
            }
        }
    }

    public function testJoinTypeSpellingKeepsSqlCaseAndOuterAliasesCompatible(): void
    {
        foreach (['INNER' => 'inner', 'LEFT OUTER' => 'left', 'Right Outer' => 'right', 'full outer' => 'full'] as $type => $expected) {
            $query = $this->query()->from('events')->join('targets', 'events.id', '=', 'targets.id', type: $type, strictness: JoinStrictness::All);

            $this->assertSame("select * from `events` {$expected} all join `targets` on `events`.`id` = `targets`.`id`", $query->toSql());
        }
    }

    public function testSubqueryJoinsForwardOptionsOnceAndKeepAllBindingsInOrder(): void
    {
        $query = $this->query()->from('events')->joinSub(
            $this->query()->from('targets')->where('tags', ['api']),
            'selected',
            function (JoinClause $join): void {
                $join->on('events.id', '=', 'selected.id')->where('selected.regions', ['eu']);
            },
            type: 'left',
            strictness: JoinStrictness::Any,
            global: true,
        )->where('tenant_id', 42);

        $this->assertSame('select * from `events` global left any join (select * from `targets` where `tags` = ?) as `selected` on `events`.`id` = `selected`.`id` and `selected`.`regions` = ? where `tenant_id` = ?', $query->toSql());
        $this->assertSame([['api'], ['eu'], 42], $query->getBindings());
    }

    public function testTwoOperandJoinsAcceptContractExpressionsAndRetainNativeOptions(): void
    {
        $first = Double::for(Expression::class)->strict();
        $first->allows('getValue')->returns('events.id');
        $second = Double::for(Expression::class)->strict();
        $second->allows('getValue')->returns('selected.id');

        $query = $this->query()->from('events')->join('selected', $first, $second, strictness: JoinStrictness::Any, global: true);
        $this->assertSame('select * from `events` global inner any join `selected` on events.id = selected.id', $query->toSql());
        $this->assertSame([], $query->getBindings());

        $query = $this->query()->from('events')->joinSub(
            $this->query()->from('targets')->where('tags', ['api']),
            'selected',
            $first,
            $second,
            strictness: JoinStrictness::Any,
            global: true,
        );
        $this->assertSame('select * from `events` global inner any join (select * from `targets` where `tags` = ?) as `selected` on events.id = selected.id', $query->toSql());
        $this->assertSame([['api']], $query->getBindings());
    }

    public function testSubqueryJoinWhereRetainsItsValueOperandAndNativeHelperDispatch(): void
    {
        $query = $this->query()->from('events')->joinSub(
            $this->query()->from('targets')->where('active', true),
            'selected',
            'selected.tags',
            '=',
            ['api'],
            where: true,
        );

        $this->assertSame('select * from `events` inner join (select * from `targets` where `active` = ?) as `selected` on `selected`.`tags` = ?', $query->toSql());
        $this->assertSame([true, ['api']], $query->getBindings());
        $this->assertSame('left', $this->query()->leftJoinSub($this->query()->from('targets'), 'selected', 'events.id', '=', 'selected.id')->joins[0]->type);
        $this->assertSame('right', $this->query()->rightJoinSub($this->query()->from('targets'), 'selected', 'events.id', '=', 'selected.id')->joins[0]->type);
    }

    #[DataProvider('unsupportedJoins')]
    public function testUnsupportedCombinationsFailBeforeAddingAJoin(string $type, ?JoinStrictness $strictness): void
    {
        $query = $this->query()->from('events');

        try {
            $query->join('targets', 'events.id', '=', 'targets.id', type: $type, strictness: $strictness);
            $this->fail('The unsupported join must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('ClickHouse', $exception->getMessage());
            $this->assertNull($query->joins);
            $this->assertSame([], $query->getBindings());
        }
    }

    /**
     * Provide invalid combinations without duplicating server algorithm validation.
     */
    public static function unsupportedJoins(): iterable
    {
        yield 'unknown type' => ['unknown', null];

        foreach (JoinStrictness::cases() as $strictness) {
            yield 'cross ' . $strictness->value => ['cross', $strictness];
        }

        foreach ([JoinStrictness::Semi, JoinStrictness::Anti] as $strictness) {
            yield 'inner ' . $strictness->value => ['inner', $strictness];
            yield 'full ' . $strictness->value => ['full', $strictness];
        }

        yield 'full asof' => ['full', JoinStrictness::Asof];
        yield 'right asof' => ['right', JoinStrictness::Asof];
    }

    public function testUnsupportedSubqueryStrictnessReachesTheSameValidation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('full asof');

        $this->query()->joinSub($this->query()->from('targets'), 'selected', 'events.id', '=', 'selected.id', type: 'full', strictness: JoinStrictness::Asof);
    }

    public function testStraightJoinRejectsUnsupportedSemantics(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('STRAIGHT_JOIN');

        $this->query()->straightJoin('targets', 'events.id', '=', 'targets.id');
    }

    /**
     * Construct a real query builder without opening a connection.
     */
    protected function query(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
