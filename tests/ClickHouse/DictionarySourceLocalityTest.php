<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_column;
use function json_decode;
use function json_encode;
use function str_starts_with;

class DictionarySourceLocalityTest extends TestCase
{
    #[DataProvider('sources')]
    public function testSourceLocality(array $fields, array $edges, string $expected, string $source = 'clickhouse'): void
    {
        $processor = new Processor(new BinaryJsonDecoder);
        $this->assertSame($expected, $processor->getDictionarySourceLocality($this->object($fields, $edges, $source), null, []));
    }

    /**
     * Keep endpoint defaults separate from potentially confounded loading edges.
     */
    public static function sources(): iterable
    {
        yield 'default endpoint' => [['db' => 'analytics', 'table' => 'source'], [['analytics', 'source']], 'local'];
        yield 'default database' => [['table' => 'source'], [['analytics', 'source']], 'local'];
        yield 'missing table still has an edge' => [['table' => 'missing'], [['analytics', 'missing']], 'local'];
        yield 'default endpoint with missing edge' => [['table' => 'source'], [], 'unknown'];
        yield 'default constant query' => [['query' => 'SELECT 1', 'invalidate_query' => 'SELECT count() FROM analytics.source'], [], 'local'];
        yield 'secure default endpoint' => [['table' => 'source', 'secure' => '1'], [['analytics', 'source']], 'local'];
        yield 'nonlocal loopback' => [['host' => '127.0.0.2', 'table' => 'source'], [], 'remote'];
        yield 'remote host' => [['host' => '10.255.255.1', 'table' => 'source'], [], 'remote'];
        yield 'foreign port' => [['port' => '9999', 'table' => 'source'], [], 'remote'];
        yield 'zero port is still explicit' => [['port' => '0', 'table' => 'source'], [], 'remote'];
        yield 'explicit local host is not proved by an edge' => [['host' => 'localhost', 'table' => 'source'], [['analytics', 'source']], 'unknown'];
        yield 'attribute IN or lookup can supply the edge' => [['host' => '127.0.0.2', 'table' => 'source'], [['analytics', 'source']], 'unknown'];
        yield 'unrelated attribute edge does not hide a missing source edge' => [['host' => 'remote', 'table' => 'source'], [['analytics', 'other']], 'remote'];
        yield 'database identity matters' => [['host' => 'remote', 'table' => 'source'], [['external', 'source']], 'remote'];
        yield 'overridden constant query' => [['host' => 'remote', 'query' => 'SELECT 1'], [], 'unknown'];
        yield 'named collection literal edge is not proof' => [['name' => 'credentials', 'db' => 'analytics', 'table' => 'source'], [['analytics', 'source']], 'unknown'];
        yield 'named collection without database' => [['name' => 'credentials', 'table' => 'source'], [], 'unknown'];
        yield 'self edge is removed natively' => [['host' => 'remote', 'table' => 'lookup'], [], 'unknown'];
        yield 'other source kind' => [['db' => 'analytics', 'table' => 'source'], [['analytics', 'source']], 'remote', 'mysql'];
    }

    public function testQualifiedQueryTablesSupplyCandidatesWithoutInspectingAttributeContributors(): void
    {
        $processor = new Processor(new BinaryJsonDecoder);
        $query = $this->node(['type' => 'SelectQuery', 'tables' => [self::table('analytics', 'source'), self::table('analytics', 'other')]]);
        $object = $this->object(['host' => 'remote', 'query' => 'SELECT ...'], [['analytics', 'source']]);
        $this->assertSame('remote', $processor->getDictionarySourceLocality($object, $query, []));
        $object = $this->object(['query' => 'SELECT ...'], [['analytics', 'source'], ['analytics', 'other']]);
        $this->assertSame('local', $processor->getDictionarySourceLocality($object, $query, []));
        $object = $this->object(['query' => 'SELECT ...'], [['analytics', 'source']]);
        $this->assertSame('unknown', $processor->getDictionarySourceLocality($object, $query, []));
    }

    public function testRemoteQuerySubtreesAndSelfReferencesCannotProveTheSourceRemote(): void
    {
        $processor = new Processor(new BinaryJsonDecoder);
        $object = $this->object(['host' => 'remote', 'query' => 'SELECT ...'], []);

        foreach (['remote', 'remoteSecure', 'cluster', 'clusterAllReplicas'] as $function) {
            $query = $this->node(['type' => 'Function', 'name' => $function, 'arguments' => ['children' => [
                self::literal('remote'), self::table('analytics', 'source'),
            ]]]);
            $this->assertSame('unknown', $processor->getDictionarySourceLocality($object, $query, []));

            if (str_starts_with($function, 'cluster')) {
                $this->assertSame('remote', $processor->getDictionarySourceLocality($object, $query, ['remote' => true]));
            }
        }

        $this->assertSame('unknown', $processor->getDictionarySourceLocality($object, $this->node(self::table('analytics', 'lookup')), []));
        $this->assertSame('unknown', $processor->getDictionarySourceLocality($object, $this->node(['type' => 'TableIdentifier', 'name_parts' => ['source']]), []));
    }

    /**
     * Build the source and native loading metadata without contacting a database.
     */
    protected function object(array $fields, array $edges, string $source = 'clickhouse'): array
    {
        $pairs = [];

        foreach ($fields as $name => $value) {
            $pairs[] = ['type' => 'Pair', 'first' => $name, 'second' => self::literal($value)];
        }

        return [
            'database' => 'analytics',
            'name' => 'lookup',
            'definition' => $this->node(['dictionary' => ['source' => ['name' => $source, 'elements' => ['children' => $pairs]]]]),
            'loading_dependencies_database' => array_column($edges, 0),
            'loading_dependencies_table' => array_column($edges, 1),
        ];
    }

    /**
     * Match the native JSON shape of a qualified table reference.
     */
    protected static function table(string $database, string $table): array
    {
        return ['type' => 'TableIdentifier', 'name' => $database . '.' . $table, 'name_parts' => [$database, $table]];
    }

    /**
     * Match the native String literal shape.
     */
    protected static function literal(string $value): array
    {
        return ['type' => 'Literal', 'value' => ['field_type' => 'String', 'value' => $value]];
    }

    /**
     * Convert fixture arrays to the decoder's object representation.
     */
    protected function node(array $value): stdClass
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    }
}
