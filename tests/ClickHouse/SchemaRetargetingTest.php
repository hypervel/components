<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

use function array_keys;
use function array_pop;
use function implode;
use function json_decode;
use function json_encode;

class SchemaRetargetingTest extends TestCase
{
    public function testCreateTargetsColumnsAndValuesKeepTheirDistinctMeanings(): void
    {
        $definition = $this->node([
            'type' => 'CreateQuery', 'database' => 'analytics', 'table' => 'view',
            'database_ast' => self::identifier('Identifier', ['analytics']),
            'targets' => ['targets' => [['table_database' => 'analytics', 'table_name' => 'source']]],
            'select' => [
                self::identifier('TableIdentifier', ['analytics', 'source']),
                self::identifier('Identifier', ['analytics', 'source', 'id']),
                self::literal('analytics.source'),
                self::identifier('TableIdentifier', ['other', 'source']),
            ],
        ]);
        // An external table makes general column qualification ambiguous.
        $external = array_pop($definition->select);
        $result = $this->retarget($definition);
        $this->assertSame('__identifier__', $result->database);
        $this->assertSame('__identifier__', $result->database_ast->name);
        $this->assertSame('__identifier__', $result->targets->targets[0]->table_database);
        $this->assertSame(['__identifier__', 'source'], $result->select[0]->name_parts);
        $this->assertSame(['__identifier__', 'source', 'id'], $result->select[1]->name_parts);
        $this->assertSame('analytics.source', $result->select[2]->value->value);
        $this->assertSame('analytics', $definition->database);
        $this->assertSame('analytics.source', $definition->select[0]->name);
        $this->assertSame('other.source', $this->retarget($external)->name);
    }

    #[DataProvider('functions')]
    public function testReferenceArgumentsUseTheirOwnEscapingContext(array $function, int $offset, string $expected): void
    {
        $original = $this->node($function);
        $changes = ['stale' => true];
        $result = (new Processor(new BinaryJsonDecoder))->processSchemaDefinitions(
            ['definition' => $original],
            $this->objects(),
            'analytics',
            ['local'],
            '__identifier__',
            '__string__',
            $changes,
        )['definition'];
        $argument = $result->arguments->children[$offset];
        $originalArgument = $original->arguments->children[$offset];
        $this->assertSame($expected === ($originalArgument->value->value ?? $originalArgument->name) ? [] : ['definition' => true], $changes);
        $this->assertSame($expected, $argument->value->value ?? $argument->name);
        $this->assertNotSame($result, $original);
        $this->assertSame($function, json_decode(json_encode($original, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Exercise shared native reference positions, including separate database arguments.
     */
    public static function functions(): iterable
    {
        foreach (['dictGet', 'dictHas', 'joinGet', 'dictionary', 'naiveBayesClassifier'] as $name) {
            yield $name => [self::call($name, [self::literal('analytics.source')]), 0, '__string__.source'];
            yield $name . ' identifier' => [self::call($name, [self::identifier('Identifier', ['analytics', 'source'])]), 0, '__identifier__.source'];
            yield $name . ' unqualified' => [self::call($name, [self::literal('source')]), 0, 'source'];
        }

        foreach (['in', 'notIn', 'globalIn', 'globalNotNullIn'] as $name) {
            yield $name => [self::call($name, [self::literal('value'), self::identifier('Identifier', ['analytics', 'source'])]), 1, '__identifier__.source'];
        }

        yield 'Dictionary engine' => [self::call('Dictionary', [self::literal('analytics.source')], true), 0, '__string__.source'];
        yield 'Alias engine single name' => [self::call('Alias', [self::literal('analytics.source')], true), 0, '__string__.source'];
        yield 'Alias engine separate names' => [self::call('Alias', [self::literal('analytics'), self::literal('source')], true), 0, '__string__'];
        yield 'Buffer' => [self::call('Buffer', [self::identifier('Identifier', ['analytics']), self::literal('source')], true), 0, '__identifier__'];
        yield 'Distributed local' => [self::call('Distributed', [self::literal('local'), self::literal('analytics'), self::literal('source')], true), 1, '__string__'];
        yield 'Distributed remote' => [self::call('Distributed', [self::literal('remote'), self::literal('analytics'), self::literal('source')], true), 1, 'analytics'];
        yield 'cluster qualified' => [self::call('cluster', [self::literal('local'), self::literal('analytics.source')]), 1, '__string__.source'];
        yield 'cluster separate' => [self::call('clusterAllReplicas', [self::literal('local'), self::literal('analytics'), self::literal('source')]), 1, '__string__'];
        yield 'Merge engine' => [self::call('Merge', [self::literal('analytics'), self::literal('^source')], true), 0, '__string__'];
        yield 'merge database' => [self::call('merge', [self::literal('analytics'), self::literal('^source')]), 0, '__string__'];
        yield 'merge table pattern only' => [self::call('merge', [self::literal('analytics')]), 0, 'analytics'];
        yield 'ordinary function string' => [self::call('concat', [self::literal('analytics.source')]), 0, 'analytics.source'];
    }

    #[DataProvider('ambiguousSources')]
    public function testAmbiguousGeneralColumnReferencesFailWithoutAColumnResolver(array $extra): void
    {
        $definition = $this->node(['select' => [self::identifier('Identifier', ['analytics', 'source', 'id']), $extra]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Use table.column or an explicit table alias.');
        $this->retarget($definition);
    }

    /**
     * Pin the bounded shadowing and unresolved-source checks.
     */
    public static function ambiguousSources(): iterable
    {
        yield 'alias' => [['type' => 'Identifier', 'name' => 'something', 'alias' => 'analytics']];
        yield 'CTE' => [['type' => 'WithElement', 'name' => 'analytics']];
        yield 'lambda' => [self::call('lambda', [self::call('tuple', [self::identifier('Identifier', ['analytics'])])])];
        yield 'unqualified source' => [self::identifier('TableIdentifier', ['source'])];
        yield 'external source' => [self::identifier('TableIdentifier', ['external', 'source'])];
        yield 'missing source' => [self::identifier('TableIdentifier', ['analytics', 'missing'])];
        yield 'derived source' => [['type' => 'TableExpression', 'subquery' => ['type' => 'Subquery']]];
        yield 'remote table function' => [['type' => 'TableExpression', 'table_function' => self::call('remote', [self::literal('host')])]];
    }

    public function testSnapshotColumnsCanShadowTheDatabaseName(): void
    {
        $objects = $this->objects();
        $objects[0]['definition'] = $this->node(['columns' => [['type' => 'ColumnDeclaration', 'name' => 'analytics']]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ambiguous column');
        $this->retarget($this->node(self::identifier('Identifier', ['analytics', 'source', 'id'])), $objects);
    }

    public function testOwnedStorageReferencesNameThePublicViewInstead(): void
    {
        $objects = $this->objects();
        $objects[] = [
            'name' => 'owner', 'engine' => 'MaterializedView', 'target_database' => 'analytics', 'target_table' => '.inner_id.uuid',
            'definition' => $this->node(['targets' => ['targets' => [['inner_engine' => self::call('Memory', [], true)]]]]),
        ];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Reference materialized view [owner] instead.');
        $this->retarget($this->node(self::identifier('TableIdentifier', ['analytics', '.inner_id.uuid'])), $objects);
    }

    public function testDictionarySourceAndRemoteSubtreesAreNotImplicitlyRetargeted(): void
    {
        $source = $this->node(['type' => 'Dictionary', 'source' => self::identifier('TableIdentifier', ['analytics', 'source'])]);
        $this->assertSame('analytics.source', $this->retarget($source)->source->name);

        foreach (['remote', 'remoteSecure', 'cluster', 'clusterAllReplicas'] as $name) {
            $node = $this->node(self::call($name, [self::literal('remote'), self::identifier('TableIdentifier', ['analytics', 'source'])]));
            $this->assertSame($node, $this->retarget($node));
        }
    }

    public function testChangesReportOnlyActualReplacementsWithTheOriginalDefinitionKeys(): void
    {
        $definitions = [
            'root' => $this->node(['type' => 'CreateQuery', 'database' => 'analytics']),
            'target' => $this->node(['type' => 'CreateQuery', 'database' => 'other', 'targets' => ['targets' => [['table_database' => 'analytics', 'table_name' => 'source']]]]),
            'as' => $this->node(['type' => 'CreateQuery', 'database' => 'other', 'as_database' => 'analytics', 'as_table' => 'source']),
            'nested' => $this->node(['select' => [self::identifier('TableIdentifier', ['analytics', 'source'])]]),
            'ordinary' => $this->node(self::literal('analytics.source')),
            'source' => $this->node(['type' => 'Dictionary', 'source' => self::identifier('TableIdentifier', ['analytics', 'source'])]),
            'remote' => $this->node(self::call('remote', [self::literal('host'), self::identifier('TableIdentifier', ['analytics', 'source'])])),
        ];
        $changes = [];
        $rewritten = (new Processor(new BinaryJsonDecoder))->processSchemaDefinitions(
            $definitions,
            $this->objects(),
            'analytics',
            [],
            '__identifier__',
            '__string__',
            $changes,
        );

        $this->assertSame(['root' => true, 'target' => true, 'as' => true, 'nested' => true], $changes);
        $this->assertSame(array_keys($definitions), array_keys($rewritten));
        $this->assertSame('analytics', $definitions['root']->database);
    }

    /**
     * Retarget an isolated native node against a single known table.
     */
    protected function retarget(stdClass $definition, ?array $objects = null): stdClass
    {
        return (new Processor(new BinaryJsonDecoder))->processSchemaDefinitions(
            [$definition],
            $objects ?? $this->objects(),
            'analytics',
            ['local'],
            '__identifier__',
            '__string__'
        )[0];
    }

    /**
     * Supply the operation's immutable object snapshot.
     */
    protected function objects(): array
    {
        return [['name' => 'source', 'engine' => 'Memory', 'definition' => new stdClass]];
    }

    /**
     * Preserve identifier component boundaries in the native representation.
     */
    protected static function identifier(string $type, array $parts): array
    {
        return ['type' => $type, 'name' => implode('.', $parts), 'name_parts' => $parts];
    }

    /**
     * Build a native String literal.
     */
    protected static function literal(string $value): array
    {
        return ['type' => 'Literal', 'value' => ['field_type' => 'String', 'value' => $value]];
    }

    /**
     * Build a function without executing or compiling application SQL.
     */
    protected static function call(string $name, array $arguments, bool $engine = false): array
    {
        return ['type' => 'Function', 'name' => $name, 'arguments' => ['children' => $arguments], 'kind' => $engine ? 'TABLE_ENGINE' : 'ORDINARY_FUNCTION'];
    }

    /**
     * Use the native decoder's object shape for fixtures.
     */
    protected function node(array $value): stdClass
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    }
}
