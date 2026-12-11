<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;
use RuntimeException;

use function array_column;
use function strtolower;

class MutationInspectionTest extends TestCase
{
    public function testCompletedMutationMetadataUsesExactNativeIdentity(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $this->assertInstanceOf(Builder::class, $schema);
        $table = 'mutation_info_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64) ENGINE = MergeTree ORDER BY id");
            $connection->table($table)->insertRows([['id' => 1, 'score' => 0]], options: InsertOptions::make()->synchronous());
            $command = $connection->table($table)->updateMutation(['score' => 42]);
            $mutations = $schema->mutations($table);
            $this->assertCount(1, $mutations);
            $mutation = $mutations[0];
            $this->assertNotSame($command->queryId(), $mutation->id);
            $this->assertSame($connection->getDatabaseName(), $mutation->database);
            $this->assertSame($table, $mutation->table);
            $this->assertStringContainsString('score', $mutation->command);
            $this->assertTrue($mutation->isDone);
            $this->assertFalse($mutation->isKilled);
            $this->assertSame(0, $mutation->partsToDo);
            $this->assertSame('', $mutation->latestFailReason);
            $this->assertNotEmpty($mutation->createdAt);
            $schema->waitForMutation($table, $mutation, 5);
            $schema->waitForMutation($connection->getDatabaseName() . '.' . $table, $mutation->id, 5);
            $this->assertSame('42', $connection->table($table)->value('score'));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('was not found');
            $schema->waitForMutation($table, 'mutation_missing.txt', 5);
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testExactCancellationLeavesAnIdenticalSiblingAndCannotBecomeFalseCompletion(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'mutation_kill_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64) ENGINE = MergeTree ORDER BY id");
            $connection->table($table)->insertRows([['id' => 1, 'score' => 0]], options: InsertOptions::make()->synchronous());
            // Table-local suspension makes both commands observably pending without a race.
            $connection->statement("SYSTEM STOP MERGES {$identifier}");
            $connection->table($table)->updateMutation(['score' => new Expression('score + 1')], MutationSync::Async);
            $connection->table($table)->updateMutation(['score' => new Expression('score + 1')], MutationSync::Async);
            $mutations = $schema->mutations($table);
            $this->assertCount(2, $mutations);
            $this->assertNotSame($mutations[0]->id, $mutations[1]->id);
            $this->assertSame($mutations[0]->command, $mutations[1]->command);
            $this->assertFalse($mutations[0]->isDone);
            $this->assertFalse($mutations[1]->isDone);
            $canceled = $mutations[0];
            $retained = $mutations[1];
            $statuses = $schema->killMutation($table, $canceled->id);
            $this->assertCount(1, $statuses);
            $this->assertSame($canceled->id, $statuses->first()->mutation_id);
            $this->assertSame('waiting', $statuses->first()->kill_status);
            $this->assertSame([$retained->id], array_column($schema->mutations($table), 'id'));
            $this->assertTrue($schema->killMutation($table, $canceled->id)->isEmpty());

            try {
                $schema->waitForMutation($table, $canceled, 5);
                $this->fail('Removing a canceled mutation must not claim successful application.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('completion cannot be determined', $exception->getMessage());
            }

            $connection->statement("SYSTEM START MERGES {$identifier}");
            $schema->waitForMutation($table, $retained, 5);
            $this->assertSame('1', $connection->table($table)->value('score'));
            $this->assertTrue($schema->mutations($table)[0]->isDone);
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testBackgroundFailureSurfacesItsNativeIdAndDiagnostics(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'mutation_fail_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, label String, score UInt64) ENGINE = MergeTree ORDER BY id");
            $connection->table($table)->insertRows([['id' => 1, 'label' => 'not-a-number', 'score' => 0]], options: InsertOptions::make()->synchronous());
            $connection->table($table)->updateMutation(['score' => new Expression('toUInt64(label)')], MutationSync::Async);
            $mutation = $schema->mutations($table)[0];

            try {
                $schema->waitForMutation($table, $mutation, 5);
                $this->fail('A failed background rewrite must surface its native failure.');
            } catch (RuntimeException $exception) {
                $current = $schema->mutations($table)[0];
                $this->assertNotEmpty($current->latestFailReason);
                $this->assertNotEmpty($current->latestFailErrorCodeName);
                $this->assertStringContainsString($mutation->id, $exception->getMessage());
                $this->assertStringContainsString($current->latestFailErrorCodeName, $exception->getMessage());
                $this->assertStringContainsString('failed', $exception->getMessage());
            }
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
