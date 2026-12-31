<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures;

use Hypervel\Database\BinaryParameter;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSQLiteNumbers;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Testbench\TestCase;

use function in_array;
use function ksort;

abstract class TenantArchiveRowCodecTestCase extends TestCase
{
    use InteractsWithTenancyDatabases;

    private const string BINARY_VALUE = "portable\0binary";

    protected function assertArchiveRoundTrip(ConnectionInterface $source, ConnectionInterface $destination): void
    {
        $sourceDriver = $source->getDriverName();
        $destinationDriver = $destination->getDriverName();
        $this->assertTenancyDatabaseEngine($source, $sourceDriver);
        $this->assertTenancyDatabaseEngine(
            $destination,
            $destinationDriver,
        );

        $pair = "{$sourceDriver}_to_{$destinationDriver}";
        $sourceTable = "tenancy_codec_{$pair}_source";
        $destinationTable = "tenancy_codec_{$pair}_destination";
        $sourceSchema = $source->getSchemaBuilder();
        $destinationSchema = $destination->getSchemaBuilder();

        $sourceSchema->dropIfExists($sourceTable);
        $destinationSchema->dropIfExists($destinationTable);

        try {
            $this->createSemanticTable($sourceSchema, $sourceTable);
            $this->createSemanticTable(
                $destinationSchema,
                $destinationTable,
            );

            $sourceNode = $this->node(
                $source,
                $sourceDriver,
                $sourceTable,
            );
            $destinationNode = $this->node(
                $destination,
                $destinationDriver,
                $destinationTable,
            );
            $codec = new TenantArchiveRowCodec;

            $this->assertSame(
                $codec->schemaColumns($sourceNode),
                $codec->schemaColumns($destinationNode),
            );

            $source->table($sourceTable)->insert($this->corpus());
            $sourceRow = $source->table($sourceTable)->first();

            $this->assertNotNull($sourceRow);

            $archiveRow = $codec->export(
                $sourceNode,
                (array) $sourceRow,
            );

            $this->assertSame($codec->encodeBinary(self::BINARY_VALUE), $archiveRow['binary_value']);

            $destination->table($destinationTable)->insert(
                $codec->importColumnBindings(
                    $destinationNode->driver,
                    $destinationNode->columns,
                    $archiveRow,
                    $destinationNode->table,
                ),
            );
            $destinationRow = $destination
                ->table($destinationTable)
                ->first();

            $this->assertNotNull($destinationRow);

            $destinationArchiveRow = $codec->export(
                $destinationNode,
                (array) $destinationRow,
            );

            $expected = $destinationDriver === 'sqlite'
                ? TenantArchiveSQLiteNumbers::project($destination, $codec, $destinationNode->columns, [$archiveRow], $destinationTable)[0]
                : $archiveRow;
            $this->assertTrue($codec->matches(
                $destinationNode,
                $expected,
                $destinationArchiveRow,
            ));
            $this->assertDestinationNormalization(
                $sourceDriver,
                $destinationDriver,
                $archiveRow,
                $destinationArchiveRow,
            );
        } finally {
            $destinationSchema->dropIfExists($destinationTable);
            $sourceSchema->dropIfExists($sourceTable);
        }
    }

    /**
     * Create the shared portable schema on one connection.
     */
    protected function createSemanticTable(
        Builder $schema,
        string $table,
    ): void {
        $schema->create($table, static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->boolean('boolean_value');
            $table->integer('integer_value');
            $table->bigInteger('big_integer_value');
            $table->decimal('decimal_value', 30, 10);
            $table->float('float_value');
            $table->jsonb('json_value');
            $table->jsonb('json_number');
            $table->uuid('uuid_value');
            $table->ipAddress('ip_value');
            $table->macAddress('mac_value');
            $table->binary('binary_value');
            $table->string('string_value');
            $table->text('text_value');
            $table->text('nullable_value')->nullable();
            $table->timestamp('timestamp_value');
        });
    }

    /**
     * Return the boundary-value row shared by every pair.
     *
     * @return array<string, mixed>
     */
    protected function corpus(): array
    {
        return [
            'id' => '01890f7e-7b5a-7000-8000-000000000001',
            'boolean_value' => true,
            'integer_value' => -2147483648,
            'big_integer_value' => '9223372036854775807',
            'decimal_value' => '9223372036854775809.0000000000',
            'float_value' => '9007199254740993',
            'json_value' => '{"b":2,"a":[true,null,1]}',
            'json_number' => '9223372036854775809',
            'uuid_value' => '550E8400-E29B-41D4-A716-446655440000',
            'ip_value' => '2001:0DB8:0000:0000:0000:0000:0000:0001',
            'mac_value' => '08-00-2B-01-02-03',
            'binary_value' => new BinaryParameter(self::BINARY_VALUE),
            'string_value' => 'Tēnā koe',
            'text_value' => 'portable text',
            'nullable_value' => null,
            'timestamp_value' => '2026-01-02 03:04:05',
        ];
    }

    /**
     * Assert the destination-specific normalization exercised by the pair.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $destination
     */
    protected function assertDestinationNormalization(
        string $sourceDriver,
        string $destinationDriver,
        array $source,
        array $destination,
    ): void {
        $this->assertSame(
            $source['float_value'],
            $destination['float_value'],
        );
        $this->assertNotSame(
            '9007199254740993',
            $destination['float_value'],
        );

        if ($sourceDriver !== 'sqlite' && $destinationDriver === 'sqlite') {
            $this->assertNotSame(
                $source['decimal_value'],
                $destination['decimal_value'],
            );
        }

        if (in_array($destinationDriver, ['mariadb', 'pgsql'], true)) {
            $this->assertSame(
                '550e8400-e29b-41d4-a716-446655440000',
                $destination['uuid_value'],
            );
        }

        if ($sourceDriver !== 'pgsql' && $destinationDriver === 'pgsql') {
            $this->assertNotSame(
                $source['ip_value'],
                $destination['ip_value'],
            );
            $this->assertNotSame(
                $source['mac_value'],
                $destination['mac_value'],
            );
        }

        $this->assertSame(
            $source['binary_value'],
            $destination['binary_value'],
        );
        $this->assertSame(
            $source['nullable_value'],
            $destination['nullable_value'],
        );
    }

    /**
     * Build one node from the exact schema metadata returned by its connection.
     */
    protected function node(
        ConnectionInterface $connection,
        string $driver,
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
            driver: $driver,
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
}
