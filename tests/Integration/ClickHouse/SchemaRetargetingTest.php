<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;

use function strtolower;
use function strtr;

class SchemaRetargetingTest extends TestCase
{
    public function testNativeRenderingRetainsExactValuesAndRetargetsQualifiedViewColumns(): void
    {
        $bootstrap = ClickHouse::connection();
        $databaseName = 'retarget_' . strtolower(Str::random(16));
        $bootstrap->getSchemaBuilder()->createDatabase($databaseName);
        $this->beforeApplicationDestroyed(fn () => $this->runInCoroutine(function () use ($bootstrap, $databaseName): void {
            DB::purge('retarget_fixture');
            $bootstrap->getSchemaBuilder()->dropDatabaseIfExists($databaseName);
        }));
        $configuration = config('database.connections.clickhouse');
        $configuration['database'] = $databaseName;
        config(['database.connections.retarget_fixture' => $configuration]);
        $connection = ClickHouse::connection('retarget_fixture');
        $decoder = new BinaryJsonDecoder;
        $encoder = new BinaryJsonEncoder;
        $processor = new Processor($decoder);
        $sql = [
            "CREATE TABLE source_schema.source (id UInt64 DEFAULT 18446744073709551615, precise Float64 DEFAULT 1.2345678901234567, label String DEFAULT 'source_schema.source') ENGINE=Memory",
            'CREATE VIEW source_schema.reader AS SELECT source_schema.source.id, label FROM source_schema.source',
        ];
        $definitions = [];

        foreach ($sql as $statement) {
            $definitions[] = $decoder->decode($connection->scalar('SELECT parseQueryToJSON(?)', [$statement], false), preserveNumbers: true);
        }

        $objects = [['name' => 'source', 'engine' => 'Memory', 'definition' => $definitions[0]]];
        $rewritten = $processor->processSchemaDefinitions($definitions, $objects, 'source_schema', [], '__identifier__', '__string__');
        $external = ExternalTable::fromRows('definitions', ['position' => 'UInt64', 'definition' => 'String'], [
            ['position' => 0, 'definition' => $encoder->encode($rewritten[0])],
            ['position' => 1, 'definition' => $encoder->encode($rewritten[1])],
        ]);
        $rows = $connection->selectResult(
            'SELECT formatQueryFromJSON(definition) AS sql FROM definitions ORDER BY position',
            [],
            false,
            QueryOptions::make()->externalTable($external)->retryOnConnectionLoss(false)
        )->rows();
        $this->assertStringContainsString('18446744073709551615', $rows[0]->sql);
        $this->assertStringContainsString('1.2345678901234567', $rows[0]->sql);
        $this->assertStringContainsString("'source_schema.source'", $rows[0]->sql);
        $this->assertStringContainsString('__identifier__.source.id', $rows[1]->sql);
        $database = $connection->getQueryGrammar()->wrapIdentifier($connection->getDatabaseName());

        foreach ($rows as $row) {
            $connection->unprepared(strtr($row->sql, ['__identifier__' => $database]));
        }

        $connection->unprepared('INSERT INTO source (label) VALUES (\'row\')');
        $this->assertSame('18446744073709551615', $connection->scalar('SELECT id FROM reader', [], false));
        $this->assertSame('source_schema', $definitions[0]->database);
    }

    public function testNativeEngineAndLookupArgumentsKeepIdentifierAndStringMarkersSeparate(): void
    {
        $connection = ClickHouse::connection();
        $decoder = new BinaryJsonDecoder;
        $processor = new Processor($decoder);
        $statements = [
            'CREATE TABLE source_schema.buffer (id UInt64) ENGINE=Buffer(source_schema, source, 1, 1, 10, 1, 10, 1, 10)',
            "CREATE TABLE source_schema.merged (id UInt64) ENGINE=Merge('source_schema', '^source$')",
            "CREATE VIEW source_schema.reader AS SELECT dictGet('source_schema.lookup', 'label', toUInt64(1)) AS label",
        ];
        $definitions = [];

        foreach ($statements as $statement) {
            $definitions[] = $decoder->decode($connection->scalar('SELECT parseQueryToJSON(?)', [$statement], false), preserveNumbers: true);
        }

        $rewritten = $processor->processSchemaDefinitions($definitions, [], 'source_schema', [], '__identifier__', '__string__');
        $encoder = new BinaryJsonEncoder;
        $rendered = [];

        foreach ($rewritten as $definition) {
            $rendered[] = $connection->scalar('SELECT formatQueryFromJSON(?)', [$encoder->encode($definition)], false);
        }

        $this->assertStringContainsString('Buffer(__identifier__, source,', $rendered[0]);
        $this->assertStringContainsString("Merge('__string__',", $rendered[1]);
        $this->assertStringContainsString("dictGet('__string__.lookup',", $rendered[2]);
    }
}
