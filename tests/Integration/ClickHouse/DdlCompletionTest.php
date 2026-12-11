<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;

use function array_replace;
use function strtolower;

class DdlCompletionTest extends TestCase
{
    public function testNativeAccountProfileCannotDefeatExplicitCommandCompletion(): void
    {
        $admin = ClickHouse::connection();
        $name = 'completion_' . strtolower(Str::random(16));
        $grammar = $admin->getQueryGrammar();
        $identifier = $grammar->wrapIdentifier($name);
        $database = $grammar->wrapIdentifier($admin->getDatabaseName());
        $password = Str::random(32);
        $conflicts = [
            'distributed_ddl_output_mode' => 'never_throw',
            'distributed_ddl_task_timeout' => 0,
            'database_replicated_enforce_synchronous_settings' => 0,
            'alter_sync' => 0,
            'mutations_sync' => 0,
        ];

        try {
            $admin->statement("CREATE SETTINGS PROFILE {$identifier} SETTINGS distributed_ddl_output_mode = 'never_throw', distributed_ddl_task_timeout = 0, database_replicated_enforce_synchronous_settings = 0, alter_sync = 0, mutations_sync = 0");
            $admin->statement("CREATE USER {$identifier} IDENTIFIED WITH plaintext_password BY " . $admin->escape($password) . " SETTINGS PROFILE {$identifier}");
            $admin->statement("GRANT SELECT, INSERT, ALTER, TRUNCATE ON {$database}.* TO {$identifier}");
            $admin->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64) ENGINE = MergeTree ORDER BY id");
            config()->set('database.connections.' . $name, array_replace(config('database.connections.clickhouse'), [
                'username' => $name, 'password' => $password, 'read' => [], 'write' => [], 'settings' => [],
            ]));
            /** @var Connection $connection */
            $connection = DB::connection($name);

            foreach ($conflicts as $setting => $expected) {
                $this->assertSame($setting === 'database_replicated_enforce_synchronous_settings' ? 'false' : (string) $expected, $connection->scalar('SELECT toString(getSetting(?))', [$setting]));
            }

            $connection->table($name)->insertRows([['id' => 1, 'score' => 0]], options: InsertOptions::make()->synchronous());
            $settings = $conflicts + ['log_queries' => 1, 'log_query_settings' => 1];
            $result = $connection->table($name)->queryId($name . '-mutation')->timeout(5)->settings($settings)->updateMutation(['score' => 42]);
            $this->assertTrue($result->waited());
            $this->assertSame('42', $connection->table($name)->value('score'));
            $connection->table($name)->queryId($name . '-truncate')->timeout(5)->settings($settings)->truncate();
            $this->assertSame(0, $connection->table($name)->count());

            // Observe the submitted command, not getSetting() inside background part rewriting.
            $admin->statement('SYSTEM FLUSH LOGS query_log');

            foreach (['mutation' => ['mutations_sync' => 2], 'truncate' => ['alter_sync' => 2]] as $operation => $pins) {
                $record = $admin->table('system.query_log')->where('type', 'QueryFinish')->where('query_id', $name . '-' . $operation)->first(['Settings']);
                $this->assertNotNull($record);

                foreach (Connection::DDL_COMPLETION_SETTINGS + $pins as $setting => $expected) {
                    $this->assertSame((string) $expected, $record->Settings[$setting]);
                }
            }
        } finally {
            DB::purge($name);

            try {
                $admin->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
            } finally {
                try {
                    $admin->statement("DROP USER IF EXISTS {$identifier}");
                } finally {
                    $admin->statement("DROP SETTINGS PROFILE IF EXISTS {$identifier}");
                }
            }
        }
    }
}
