<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Closure;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

class DatabaseQueryBuilderEmbeddingTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('attachmentPaths')]
    public function testEmbeddingValidationCanRejectBeforeChangingTheOuterQuery(Closure $attach): void
    {
        $outer = $this->builder()->from('users')->where('active', true);
        $child = $this->builder()->select('id')->from('memberships')->where('enabled', true);
        $failure = new InvalidArgumentException('Apply statement options to the outer query.');
        $outer->embeddingFailure = $failure;
        $sql = $outer->toSql();
        $bindings = $outer->getBindings();

        try {
            $attach($outer, $child);
            $this->fail('The attachment must invoke the embedding validation override.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([$child], $outer->validatedQueries);
        $this->assertSame($sql, $outer->toSql());
        $this->assertSame($bindings, $outer->getBindings());
        $this->assertSame('select "id" from "memberships" where "enabled" = ?', $child->toSql());
        $this->assertSame([true], $child->getBindings());
    }

    #[DataProvider('attachmentPaths')]
    public function testEmbeddingValidationRunsOnlyWhenTheChildIsAttached(Closure $attach): void
    {
        $outer = $this->builder()->from('users');
        $child = $this->builder()->select('id')->from('memberships')->where('enabled', true);
        $callbackCalls = 0;
        $child->beforeQuery(static function (Builder $query) use (&$callbackCalls): void {
            ++$callbackCalls;
            $query->where('team_id', 2);
        });
        $attach($outer, $child);
        $sql = $outer->toSql();
        $bindings = $outer->getBindings();

        $outer->embeddingFailure = new InvalidArgumentException('This must not run during compilation.');
        $child->timeout(5);

        $this->assertSame($sql, $outer->toSql());
        $this->assertSame($bindings, $outer->getBindings());
        $this->assertSame([$child], $outer->validatedQueries);
        $this->assertSame(5, $child->timeout);
        $this->assertSame([true, 2], $bindings);
        $this->assertStringContainsString('"enabled" = ? and "team_id" = ?', $sql);
        $this->assertSame(1, $callbackCalls);
    }

    public function testCrossDatabaseQualificationIsLocalToTheOuterQuery(): void
    {
        $child = $this->builder('archive')->select('id')->from('events');
        $child->beforeQuery(static fn (Builder $query): Builder => $query->where('active', true));

        $outer = $this->builder()->from('users')->whereIn('id', $child);

        $this->assertStringContainsString('from "archive"."events" where "active" = ?', $outer->toSql());
        $this->assertSame('select "id" from "events" where "active" = ?', $child->toSql());
    }

    #[DataProvider('attachmentPaths')]
    public function testEmbeddingRejectsStatementOptionsAddedByCallbacks(Closure $attach): void
    {
        $outer = $this->builder()->from('users');
        $child = $this->builder()->select('id')->from('memberships');
        $child->beforeQuery(static fn (Builder $query): Builder => $query->timeout(5));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An embedded query cannot define its own timeout.');

        $attach($outer, $child);
    }

    /**
     * Exercise each distinct attachment-time validation site.
     */
    public static function attachmentPaths(): iterable
    {
        yield 'parsed subquery' => [static fn (Builder $outer, Builder $child): Builder => $outer->selectSub($child, 'member_id')];
        yield 'scalar subquery' => [static fn (Builder $outer, Builder $child): Builder => $outer->where('id', '=', $child)];
        yield 'exists subquery' => [static fn (Builder $outer, Builder $child): Builder => $outer->whereExists($child)];
        yield 'union member' => [static fn (Builder $outer, Builder $child): Builder => $outer->union($child)];
    }

    /**
     * Construct a builder without opening a database connection.
     */
    protected function builder(string $database = 'database'): EmbeddingAwareQueryBuilder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns($database);

        return new EmbeddingAwareQueryBuilder($connection, new Grammar($connection), new Processor);
    }
}

class EmbeddingAwareQueryBuilder extends Builder
{
    /**
     * @var list<Builder>
     */
    public array $validatedQueries = [];

    public ?InvalidArgumentException $embeddingFailure = null;

    /**
     * Extend embedding validation while retaining the framework timeout rule.
     */
    protected function prepareQueryForEmbedding(Builder $query): Builder
    {
        $query = parent::prepareQueryForEmbedding($query);

        $this->validatedQueries[] = $query;

        if ($this->embeddingFailure !== null) {
            throw $this->embeddingFailure;
        }

        return $query;
    }
}
