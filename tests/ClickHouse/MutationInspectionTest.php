<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Mutations\MutationInfo;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\Support\Collection;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

use function array_map;
use function array_replace;
use function usleep;

class MutationInspectionTest extends TestCase
{
    use VerifiesDoubles;

    public function testListingAndCancellationHonorAndClearTheSchemaTimeout(): void
    {
        $schema = $this->schema();

        foreach ([7, null] as $timeout) {
            $schema->timeout($timeout);
            $schema->getConnection()->expects('selectResult')->with(
                $schema->getConnection()->getSchemaGrammar()->compileMutations(),
                ['analytics', 'prefix_events'],
                false,
                Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $timeout && $options->retryOnConnectionLoss === false),
            )->returns($this->queryResult());
            $schema->getConnection()->expects('statementResult')->with(
                'kill mutation where database = ? and table = ? and mutation_id = ?',
                ['analytics', 'prefix_events', 'id'],
                Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $timeout && $options->settings === ['kill_throw_if_noop' => 0]),
            )->returns($this->queryResult());

            $this->assertSame([], $schema->mutations('events'));
            $this->assertTrue($schema->killMutation('events', 'id')->isEmpty());
        }
    }

    #[DataProvider('pollTimeouts')]
    public function testPollingUsesTheTighterSchemaAndWaitTimeout(?int $schemaTimeout, int $waitTimeout, int $expected): void
    {
        $schema = $this->schema()->timeout($schemaTimeout);
        $schema->getConnection()->expects('selectResult')->with(
            $schema->getConnection()->getSchemaGrammar()->compileMutations(true),
            ['analytics', 'prefix_events', 'mutation_7.txt'],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $expected && $options->retryOnConnectionLoss === false),
        )->returns($this->queryResult($this->row(['is_done' => 1])));
        $schema->waitForMutation('events', 'mutation_7.txt', $waitTimeout);
    }

    public static function pollTimeouts(): iterable
    {
        yield 'schema bounds polling' => [2, 30, 2];
        yield 'wait bounds polling' => [30, 2, 2];
        yield 'no schema override' => [null, 30, 30];
    }

    public function testListingMapsNativeStatusAndQualifiesOnlyTheTargetTable(): void
    {
        $schema = $this->schema();
        $schema->getConnection()->expects('selectResult')->with(
            $schema->getConnection()->getSchemaGrammar()->compileMutations(),
            ['other', 'prefix_events'],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => ! $options->retryOnConnectionLoss && $options->timeout === null),
        )->returns($this->queryResult($this->row(['database' => 'other', 'is_done' => 1, 'finish_time' => '2026-09-07 15:00:01'])));
        $records = $schema->mutations('other.events');
        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame('mutation_7.txt', $record->id);
        $this->assertSame('other', $record->database);
        $this->assertSame('prefix_events', $record->table);
        $this->assertSame('UPDATE score = 42', $record->command);
        $this->assertSame('2026-09-07 15:00:00', $record->createdAt);
        $this->assertSame('2026-09-07 15:00:01', $record->finishedAt);
        $this->assertSame(0, $record->partsToDo);
        $this->assertTrue($record->isDone);
        $this->assertFalse($record->isKilled);
    }

    public function testPollingUsesExactIdentityAndCappedBackoffUntilExplicitCompletion(): void
    {
        Sleep::fake();

        try {
            $schema = $this->schema();
            $pending = $this->queryResult($this->row());
            $schema->getConnection()->expects('selectResult')->times(8)->with(
                $schema->getConnection()->getSchemaGrammar()->compileMutations(true),
                ['analytics', 'prefix_events', 'mutation_7.txt'],
                false,
                Argument::satisfies(static fn (QueryOptions $options): bool => ! $options->retryOnConnectionLoss && $options->timeout > 0 && $options->timeout <= 30),
            )->returns($pending, $pending, $pending, $pending, $pending, $pending, $pending, $this->queryResult($this->row(['is_done' => 1, 'latest_fail_reason' => 'old error'])));
            $schema->waitForMutation('events', 'mutation_7.txt', 30);
            Sleep::assertSequence(array_map(Sleep::usleep(...), [100_000, 200_000, 400_000, 800_000, 1_600_000, 2_000_000, 2_000_000]));
        } finally {
            Sleep::fake(false);
        }
    }

    public function testCompleteSnapshotReturnsWithoutQueryingHistoricalFailures(): void
    {
        $schema = $this->schema();
        $schema->getConnection()->expects('selectResult')->never();

        $schema->waitForMutation('events', $this->snapshot(isDone: true, reason: 'historical error'), 5);
    }

    #[DataProvider('invalidSnapshots')]
    public function testForeignSnapshotFailsBeforeReading(string $database, string $table): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->schema()->waitForMutation('events', $this->snapshot(database: $database, table: $table, isDone: true), 5);
    }

    public static function invalidSnapshots(): iterable
    {
        yield ['elsewhere', 'prefix_events'];
        yield ['analytics', 'other_events'];
    }

    #[DataProvider('failedStatuses')]
    public function testPendingFailureAndKilledStateRemainDistinct(array $overrides, string $message): void
    {
        $schema = $this->schema();
        $schema->getConnection()->expects('selectResult')->returns($this->queryResult($this->row($overrides)));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $schema->waitForMutation('events', 'mutation_7.txt', 5);
    }

    public static function failedStatuses(): iterable
    {
        yield 'killed before done' => [['is_killed' => 1, 'is_done' => 1], 'Mutation [mutation_7.txt] was canceled'];
        yield 'current failure' => [['latest_fail_reason' => 'invalid value', 'latest_fail_error_code_name' => 'CANNOT_PARSE_TEXT'], 'Mutation [mutation_7.txt] failed [CANNOT_PARSE_TEXT]: invalid value'];
    }

    public function testKilledSnapshotCannotClaimCompletion(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('was canceled');
        $this->schema()->waitForMutation('events', $this->snapshot(isDone: true, isKilled: true), 5);
    }

    public function testPendingSnapshotRefreshesItsHistoricalFailureBeforeDeciding(): void
    {
        $schema = $this->schema();
        $schema->getConnection()->expects('selectResult')->returns($this->queryResult($this->row(['is_done' => 1])));
        $schema->waitForMutation('events', $this->snapshot(reason: 'old failure'), 5);
    }

    public function testUnknownRawIdDoesNotMeanSuccess(): void
    {
        $schema = $this->schema();
        $schema->getConnection()->expects('selectResult')->returns($this->queryResult());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mutation [missing] was not found in [analytics.prefix_events]');
        $schema->waitForMutation('events', 'missing', 5);
    }

    public function testMissingPendingSnapshotIsIndeterminate(): void
    {
        $schema = $this->schema();
        $schema->getConnection()->expects('selectResult')->returns($this->queryResult());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mutation [mutation_7.txt] is no longer retained; its completion cannot be determined');
        $schema->waitForMutation('events', $this->snapshot(), 5);
    }

    public function testDisappearanceAfterPollingIsNotSuccessfulCompletion(): void
    {
        Sleep::fake();

        try {
            $schema = $this->schema();
            $schema->getConnection()->expects('selectResult')->times(2)->returns($this->queryResult($this->row()), $this->queryResult());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('is no longer retained');
            $schema->waitForMutation('events', 'mutation_7.txt', 5);
        } finally {
            Sleep::fake(false);
        }
    }

    public function testPollConnectionFailurePropagatesWithoutRetry(): void
    {
        $schema = $this->schema();
        $failure = new ConnectionException('connection lost', 'http://writer:8123', code: CURLE_RECV_ERROR);
        $schema->getConnection()->expects('selectResult')->with(Argument::type('string'), Argument::type('array'), false, Argument::satisfies(static fn (QueryOptions $options): bool => ! $options->retryOnConnectionLoss))->throws($failure);
        $this->expectExceptionObject($failure);
        $schema->waitForMutation('events', 'mutation_7.txt', 5);
    }

    #[DataProvider('invalidTimeouts')]
    public function testTimeoutMustBePositive(int $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->schema()->waitForMutation('events', 'mutation_7.txt', $timeout);
    }

    public static function invalidTimeouts(): iterable
    {
        yield [0];
        yield [-1];
    }

    public function testElapsedQueryTimeConsumesThePollingBudget(): void
    {
        Sleep::fake();

        try {
            $schema = $this->schema();
            $schema->getConnection()->expects('selectResult')->resolves(function (): Result {
                usleep(1_010_000);

                return $this->queryResult($this->row());
            });

            try {
                $schema->waitForMutation('events', 'mutation_7.txt', 1);
                $this->fail('Pending work must not outlive the polling budget.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Timed out waiting for mutation [mutation_7.txt]', $exception->getMessage());
                Sleep::assertNeverSlept();
            }
        } finally {
            Sleep::fake(false);
        }
    }

    public function testExactKillReturnsNativeStatusRowsIncludingAnEmptyMatch(): void
    {
        $schema = $this->schema();
        $rows = new Collection([(object) ['kill_status' => 'waiting', 'mutation_id' => "id'0"]]);
        $schema->getConnection()->expects('statementResult')->times(2)->with(
            'kill mutation where database = ? and table = ? and mutation_id = ?',
            ['other', 'prefix_events', "id'0"],
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === null && $options->settings === ['kill_throw_if_noop' => 0]),
        )->returns(new Result($rows, [], 'kill-id'), $this->queryResult());
        $this->assertSame($rows, $schema->killMutation('other.events', "id'0"));
        $this->assertTrue($schema->killMutation('other.events', "id'0")->isEmpty());
    }

    /**
     * Use the real schema with only the connection's execution boundary mocked.
     */
    protected function schema(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getConfig')->with('cluster')->returns(null);
        $connection->allows('getDatabaseName')->returns('analytics');
        $connection->allows('getTablePrefix')->returns('prefix_');
        $connection->allows('getSchemaGrammar')->returns(new Grammar($connection));

        return new Builder($connection);
    }

    /**
     * Provide the native metadata fields used by the schema mapper.
     */
    protected function row(array $overrides = []): stdClass
    {
        return (object) array_replace([
            'mutation_id' => 'mutation_7.txt', 'database' => 'analytics', 'table' => 'prefix_events',
            'command' => 'UPDATE score = 42', 'create_time' => '2026-09-07 15:00:00',
            'finish_time' => '1970-01-01 00:00:00', 'parts_to_do' => 0, 'is_done' => 0, 'is_killed' => 0,
            'latest_failed_part' => '', 'latest_fail_time' => '1970-01-01 00:00:00',
            'latest_fail_reason' => '', 'latest_fail_error_code_name' => '',
        ], $overrides);
    }

    protected function queryResult(stdClass ...$rows): Result
    {
        return new Result(new Collection($rows), [], 'metadata-id');
    }

    protected function snapshot(string $database = 'analytics', string $table = 'prefix_events', bool $isDone = false, bool $isKilled = false, string $reason = ''): MutationInfo
    {
        return new MutationInfo('mutation_7.txt', $database, $table, 'UPDATE score = 42', '2026-09-07 15:00:00', '1970-01-01 00:00:00', 0, $isDone, $isKilled, '', '1970-01-01 00:00:00', $reason, '');
    }
}
