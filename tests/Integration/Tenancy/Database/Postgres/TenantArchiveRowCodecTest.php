<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database\Postgres;

use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;

use function base64_encode;
use function ksort;

#[RequiresDatabase('pgsql')]
class TenantArchiveRowCodecTest extends TestCase
{
    use InteractsWithTenancyDatabases;

    /**
     * Use PostgreSQL bound-hex bytea input for inserts, updates, and predicates.
     */
    public function testBinaryInputWorksAcrossEveryDatabaseConsumer(): void
    {
        $connection = $this->postgresConnection();
        $table = 'tenancy_codec_bytea';
        $schema = $connection->getSchemaBuilder();

        $schema->dropIfExists($table);

        try {
            $schema->create($table, static function (Blueprint $table): void {
                $table->integer('id')->primary();
                $table->binary('payload');
            });

            $node = $this->node($connection, $table);
            $codec = new TenantArchiveRowCodec;
            $inserted = "insert\0\\binary";
            $updated = "updated\0\\binary";

            $connection->table($table)->insert($codec->importColumnBindings(
                $node->driver,
                $node->columns,
                [
                    'id' => '1',
                    'payload' => $this->binary($inserted),
                ],
                $node->table,
            ));

            $insertedRow = $connection->table($table)->first();

            $this->assertNotNull($insertedRow);
            $this->assertSame(
                $this->binary($inserted),
                $codec->export($node, (array) $insertedRow)['payload'],
            );

            $payload = ['payload' => $node->columns['payload']];
            $imported = $codec->importColumnBindings(
                'pgsql',
                $payload,
                ['payload' => $this->binary($updated)],
                "{$table}.payload",
            );

            $this->assertSame(1, $connection->table($table)
                ->where('id', 1)
                ->update($imported));
            $this->assertSame(1, $connection->table($table)
                ->where('payload', $imported['payload'])
                ->count());

            $updatedRow = $connection->table($table)->first();

            $this->assertNotNull($updatedRow);
            $this->assertSame(
                $this->binary($updated),
                $codec->export($node, (array) $updatedRow)['payload'],
            );
        } finally {
            $schema->dropIfExists($table);
        }
    }

    /**
     * Return the configured PostgreSQL connection.
     */
    protected function postgresConnection(): ConnectionInterface
    {
        $database = $this->app->make(DatabaseManager::class)->connection();

        $this->assertTenancyDatabaseEngine($database, 'pgsql');

        return $database;
    }

    /**
     * Build one node from PostgreSQL schema metadata.
     */
    protected function node(
        ConnectionInterface $connection,
        string $table,
    ): TenantTableNode {
        $columns = [];

        foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
            $columns[$column['name']] = [
                'name' => $column['name'],
                'type' => $column['type'],
                'type_name' => $column['type_name'],
                'nullable' => $column['nullable'],
            ];
        }

        ksort($columns);

        return new TenantTableNode(
            driver: 'pgsql',
            table: $table,
            columns: $columns,
            rlsExempt: false,
            exportExcluded: false,
            portableKey: ['id'],
            transformer: null,
            transformerVersion: null,
            purge: PurgeStrategy::Raw,
            purgeModel: null,
            foreignKeys: [],
            deferredReferences: [],
            globalReferences: [],
            globalMorphs: [],
        );
    }

    /**
     * Wrap one binary string for the archive.
     *
     * @return array{__hypervel_binary: array{version: 1, base64: string}}
     */
    protected function binary(string $value): array
    {
        return [
            '__hypervel_binary' => [
                'version' => 1,
                'base64' => base64_encode($value),
            ],
        ];
    }
}
