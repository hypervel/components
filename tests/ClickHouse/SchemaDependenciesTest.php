<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\JsonNumber;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function array_reverse;
use function implode;
use function json_encode;

class SchemaDependenciesTest extends TestCase
{
    public function testJoinedAndChainedViewsFollowAllLocalSourcesDeterministically(): void
    {
        $rows = [
            $this->object('a_view', ['select' => [self::identifier('TableIdentifier', ['analytics', 'z_source']), self::identifier('TableIdentifier', ['analytics', 'y_source'])]]),
            $this->object('z_source'),
            $this->object('b_view', ['select' => self::identifier('TableIdentifier', ['analytics', 'a_view'])]),
            $this->object('y_source'),
            $this->object('0'),
        ];
        $this->assertSame(['0', 'y_source', 'z_source', 'a_view', 'b_view'], array_column($this->orderObjects($rows), 'name'));
        $this->assertSame(['0', 'y_source', 'z_source', 'a_view', 'b_view'], array_column($this->orderObjects(array_reverse($rows)), 'name'));
        $this->assertIsString($rows[0]['definition']);
    }

    #[DataProvider('referenceNodes')]
    public function testNativeReferencePositions(array $node, bool $local): void
    {
        $rows = [$this->object('a_consumer', ['select' => $node]), $this->object('z_source')];
        $this->assertSame($local ? ['z_source', 'a_consumer'] : ['a_consumer', 'z_source'], array_column(
            $this->orderObjects($rows, ['local']),
            'name'
        ));
    }

    /**
     * Cover native reference forms and expressions that must not create local edges.
     */
    public static function referenceNodes(): iterable
    {
        foreach (['dictGet', 'dictGetOrDefault', 'dictHas', 'dictIsIn', 'joinGet', 'joinGetOrNull', 'naiveBayesClassifier', 'dictionary'] as $name) {
            yield $name . ' literal' => [self::call($name, [self::literal('z_source')]), true];
            yield $name . ' identifier' => [self::call($name, [self::identifier('Identifier', ['analytics', 'z_source'])]), true];
        }

        foreach (['in', 'notIn', 'nullIn', 'notNullIn', 'globalIn', 'globalNotIn', 'globalNullIn', 'globalNotNullIn'] as $name) {
            yield $name => [self::call($name, [self::identifier('Identifier', ['id']), self::identifier('Identifier', ['analytics', 'z_source'])]), true];
            yield $name . ' CTE' => [self::call($name, [self::identifier('Identifier', ['id']), self::identifier('Identifier', ['z_source'])]), false];
        }

        yield 'qualified table' => [self::identifier('TableIdentifier', ['analytics', 'z_source']), true];
        yield 'external table' => [self::identifier('TableIdentifier', ['external', 'z_source']), false];
        yield 'CTE table' => [self::identifier('TableIdentifier', ['z_source']), false];
        yield 'ordinary literal' => [self::literal('analytics.z_source'), false];
        yield 'ordinary identifier' => [self::identifier('Identifier', ['analytics', 'z_source']), false];
        yield 'computed lookup' => [self::call('dictGet', [self::call('concat', [self::literal('analytics.'), self::literal('z_source')])]), false];
        yield 'external lookup' => [self::call('dictGet', [self::literal('external.z_source')]), false];
        yield 'three-part string' => [self::call('dictGet', [self::literal('analytics.z_source.field')]), false];
        yield 'quoted single identifier containing a dot' => [self::call('dictGet', [self::identifier('Identifier', ['analytics.z_source'])]), false];
        yield 'Dictionary engine' => [self::call('Dictionary', [self::literal('analytics.z_source')], 'TABLE_ENGINE'), true];
        yield 'Buffer engine' => [self::call('Buffer', [self::identifier('Identifier', ['analytics']), self::literal('z_source')], 'TABLE_ENGINE'), true];
        yield 'Alias engine one argument' => [self::call('Alias', [self::literal('z_source')], 'TABLE_ENGINE'), true];
        yield 'Alias engine two arguments' => [self::call('Alias', [self::literal('analytics'), self::literal('z_source')], 'TABLE_ENGINE'), true];
        yield 'Distributed local' => [self::call('Distributed', [self::literal('local'), self::literal('analytics'), self::literal('z_source')], 'TABLE_ENGINE'), true];
        yield 'Distributed remote' => [self::call('Distributed', [self::literal('remote'), self::literal('analytics'), self::literal('z_source')], 'TABLE_ENGINE'), false];

        foreach (['cluster', 'clusterAllReplicas'] as $name) {
            yield $name . ' qualified' => [self::call($name, [self::literal('local'), self::literal('analytics.z_source')]), true];
            yield $name . ' separate' => [self::call($name, [self::identifier('Identifier', ['local']), self::literal('analytics'), self::literal('z_source')]), true];
            yield $name . ' remote' => [self::call($name, [self::literal('remote'), self::literal('analytics'), self::literal('z_source')]), false];
            yield $name . ' remote subtree' => [self::call($name, [self::literal('remote'), self::call('dictionary', [self::literal('analytics.z_source')])]), false];
            yield $name . ' local subtree' => [self::call($name, [self::literal('local'), self::call('dictionary', [self::literal('analytics.z_source')])]), true];
        }

        foreach (['remote', 'remoteSecure'] as $name) {
            yield $name . ' subtree' => [self::call($name, [self::literal('host'), self::call('dictionary', [self::literal('analytics.z_source')])]), false];
        }
    }

    public function testNativeLoadingAndReverseSubscriptionEdgesJoinTheAstReferences(): void
    {
        $dictionary = $this->object('b_dictionary');
        $dictionary['loading_dependencies_database'] = ['analytics', 'external'];
        $dictionary['loading_dependencies_table'] = ['z_source', 'missing'];
        $source = $this->object('z_source');
        $source['dependencies_database'] = ['analytics', 'external'];
        $source['dependencies_table'] = ['a_materialized', 'b_dictionary'];

        $this->assertSame(['z_source', 'a_materialized', 'b_dictionary'], array_column(
            $this->orderObjects([$this->object('a_materialized'), $dictionary, $source]),
            'name'
        ));
    }

    public function testOwnedStorageIsExcludedAndReferencesPointToItsView(): void
    {
        $view = $this->object('y_owned', ['targets' => ['targets' => [['inner_engine' => self::call('Memory', [], 'TABLE_ENGINE')]]]]);
        $view['engine'] = 'MaterializedView';
        $view['target_database'] = 'analytics';
        $view['target_table'] = '.inner_id.owned';
        $reader = $this->object('a_reader', ['select' => self::identifier('TableIdentifier', ['analytics', '.inner_id.owned'])]);
        $explicit = $this->object('b_explicit', ['targets' => ['targets' => [['table_database' => 'analytics', 'table_name' => 'z_target']]]]);
        $explicit['engine'] = 'MaterializedView';
        $explicit['target_database'] = 'analytics';
        $explicit['target_table'] = 'z_target';

        $this->assertSame(['y_owned', 'a_reader', 'z_target', 'b_explicit'], array_column(
            $this->orderObjects([$reader, $explicit, $view, $this->object('.inner_id.owned'), $this->object('z_target')]),
            'name'
        ));
    }

    public function testUnqualifiedViewTargetsUseTheOwningDatabase(): void
    {
        $view = $this->object('a_view', ['targets' => ['targets' => [['table_name' => 'z_target']]]]);
        $this->assertSame(['z_target', 'a_view'], array_column(
            $this->orderObjects([$view, $this->object('z_target')]),
            'name'
        ));
    }

    public function testSelfAndMissingDependenciesDoNotCreateCycles(): void
    {
        $object = $this->object('a_view', ['select' => [
            self::identifier('TableIdentifier', ['analytics', 'a_view']),
            self::identifier('TableIdentifier', ['analytics', 'missing']),
        ]]);
        $this->assertSame(['a_view'], array_column($this->orderObjects([$object]), 'name'));
    }

    public function testCyclesFailBeforeReturningAnExecutionOrder(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cyclic schema dependencies include [analytics.a_view].');
        $this->orderObjects([
            $this->object('a_view', ['select' => self::identifier('TableIdentifier', ['analytics', 'b_view'])]),
            $this->object('b_view', ['select' => self::identifier('TableIdentifier', ['analytics', 'a_view'])]),
        ], []);
    }

    public function testLosslessDefinitionsAreOptInAndEmptySnapshotsAreValid(): void
    {
        $row = $this->object('numbers');
        $row['definition'] = '{"type":"CreateQuery","value":18446744073709551615}';
        $processor = new Processor(new BinaryJsonDecoder);
        $ordinary = $processor->processSchemaObjects([$row]);
        $lossless = $processor->processSchemaObjects([$row], preserveNumbers: true);
        $this->assertSame('18446744073709551615', $ordinary[0]['definition']->value);
        $this->assertInstanceOf(JsonNumber::class, $lossless[0]['definition']->value);
        $this->assertSame('18446744073709551615', $lossless[0]['definition']->value->value);
        $this->assertSame([], $processor->processSchemaObjects([]));
        $this->assertSame([], $processor->orderSchemaObjects([], []));
    }

    public function testDecodingPreservesOrderInnerStorageAndNativeEdges(): void
    {
        $view = $this->object('z_view', ['targets' => ['targets' => [['inner_engine' => self::call('Memory', [], 'TABLE_ENGINE')]]]]);
        $view['engine'] = 'MaterializedView';
        $view['target_database'] = 'analytics';
        $view['target_table'] = '.inner_id.owned';
        $view['loading_dependencies_database'] = ['analytics'];
        $view['loading_dependencies_table'] = ['source'];
        $rows = [$view, $this->object('.inner_id.owned'), $this->object('source')];
        $decoded = (new Processor(new BinaryJsonDecoder))->processSchemaObjects($rows);

        $this->assertSame(array_column($rows, 'name'), array_column($decoded, 'name'));
        $this->assertSame(['analytics'], $decoded[0]['loading_dependencies_database']);
        $this->assertSame(['source'], $decoded[0]['loading_dependencies_table']);
        $this->assertSame('CreateQuery', $decoded[0]['definition']->type);
    }

    #[DataProvider('referenceNodes')]
    public function testPreparedSourceNodesUseTheSameReferenceAndRemotePruningRules(array $node, bool $local): void
    {
        // Source sessions have no inferred default database; qualify the shared lookup fixtures.
        if (($node['arguments']['children'][0]['value']['value'] ?? null) === 'z_source') {
            $node['arguments']['children'][0]['value']['value'] = 'analytics.z_source';
        }

        $rows = [$this->object('a_dictionary'), $this->object('z_source')];
        $nested = ['a_dictionary' => [(new BinaryJsonDecoder)->decode(json_encode($node, JSON_THROW_ON_ERROR))]];

        $this->assertSame($local ? ['z_source', 'a_dictionary'] : ['a_dictionary', 'z_source'], array_column(
            $this->orderObjects($rows, ['local'], $nested),
            'name'
        ));
    }

    public function testSourceQueriesInferOnlyQualifiedDependenciesAndRetainNativeEdges(): void
    {
        $dictionary = $this->object('a_dictionary');
        $dictionary['loading_dependencies_database'] = ['analytics'];
        $dictionary['loading_dependencies_table'] = ['z_native'];
        $node = ['select' => [
            self::call('dictGet', [self::literal('z_unqualified')]),
            self::call('joinGet', [self::identifier('Identifier', ['z_unqualified'])]),
            self::call('dictionary', [self::literal('z_unqualified')]),
            self::call('in', [self::identifier('Identifier', ['id']), self::identifier('Identifier', ['z_unqualified'])]),
            self::identifier('TableIdentifier', ['z_unqualified']),
            self::call('dictGet', [self::literal('analytics.z_lookup')]),
            self::call('in', [self::identifier('Identifier', ['id']), self::identifier('Identifier', ['analytics', 'z_set'])]),
            self::identifier('TableIdentifier', ['analytics', 'z_table']),
        ]];
        $nested = ['a_dictionary' => [(new BinaryJsonDecoder)->decode(json_encode($node, JSON_THROW_ON_ERROR))]];

        $this->assertSame(['z_lookup', 'z_native', 'z_set', 'z_table', 'a_dictionary', 'z_unqualified'], array_column(
            $this->orderObjects([
                $dictionary, $this->object('z_unqualified'), $this->object('z_lookup'),
                $this->object('z_set'), $this->object('z_table'), $this->object('z_native'),
            ], [], $nested),
            'name'
        ));
    }

    public function testPreparedDefinitionsAndNestedNodesStayWithTheirNamesAfterInnerRemovalAndReordering(): void
    {
        $view = $this->object('y_view', ['targets' => ['targets' => [['inner_engine' => self::call('Memory', [], 'TABLE_ENGINE')]]]]);
        $view['engine'] = 'MaterializedView';
        $view['target_database'] = 'analytics';
        $view['target_table'] = '.inner_id.owned';
        $processor = new Processor(new BinaryJsonDecoder);
        $rows = $processor->processSchemaObjects([
            $this->object('.inner_id.owned'), $this->object('a_dictionary'), $view, $this->object('z_filter'),
        ]);
        $prepared = (object) ['type' => 'CreateQuery', 'prepared' => 'a_dictionary'];
        $rows[1]['definition'] = $prepared;
        $nested = ['a_dictionary' => [(new BinaryJsonDecoder)->decode(json_encode(['select' => [
            self::identifier('TableIdentifier', ['analytics', '.inner_id.owned']),
            self::identifier('TableIdentifier', ['analytics', 'z_filter']),
        ]], JSON_THROW_ON_ERROR))]];
        $ordered = $processor->orderSchemaObjects($rows, [], $nested);

        $this->assertSame(['y_view', 'z_filter', 'a_dictionary'], array_column($ordered, 'name'));
        $this->assertSame($prepared, $ordered[2]['definition']);
    }

    /**
     * Decode each fixture once before exercising the shared ordering pass.
     */
    protected function orderObjects(array $rows, array $clusters = [], array $nested = []): array
    {
        $processor = new Processor(new BinaryJsonDecoder);

        return $processor->orderSchemaObjects($processor->processSchemaObjects($rows), $clusters, $nested);
    }

    /**
     * Build one persistent-object snapshot row with native metadata fields.
     */
    protected function object(string $name, array $definition = []): array
    {
        return [
            'database' => 'analytics', 'name' => $name, 'engine' => 'Memory',
            'definition' => json_encode(['type' => 'CreateQuery', ...$definition], JSON_THROW_ON_ERROR),
            'create_table_query' => 'CREATE TABLE ' . $name,
            'loading_dependencies_database' => [], 'loading_dependencies_table' => [],
            'dependencies_database' => [], 'dependencies_table' => [],
            'target_database' => '', 'target_table' => '',
        ];
    }

    /**
     * Preserve the distinction between a single quoted name and multiple components.
     */
    protected static function identifier(string $type, array $parts): array
    {
        return ['type' => $type, 'name' => implode('.', $parts), 'name_parts' => $parts];
    }

    /**
     * Represent a native String field without interpreting its contents.
     */
    protected static function literal(string $value): array
    {
        return ['type' => 'Literal', 'value' => ['field_type' => 'String', 'value' => $value]];
    }

    /**
     * Build the native argument list used by functions and storage engines.
     */
    protected static function call(string $name, array $arguments, string $kind = 'ORDINARY_FUNCTION'): array
    {
        return ['type' => 'Function', 'name' => $name, 'kind' => $kind, 'arguments' => ['type' => 'ExpressionList', 'children' => $arguments]];
    }
}
