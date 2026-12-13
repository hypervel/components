<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\DictionaryAttributeDefinition;
use Hypervel\ClickHouse\Schema\DictionaryDefinition;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class DictionaryDefinitionTest extends TestCase
{
    public function testDefinitionRetainsNativeClausesAndDeclarationOrderedKeys(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);
        $connection->setTablePrefix('app_');
        $dictionary = new DictionaryDefinition($connection, 'tenant.services');
        $first = $dictionary->column('tenant.id', Type::uint64());
        $dictionary->primaryKey('id', Type::string());
        $first->primary();
        $attribute = $dictionary->column('label', Type::string())->default("owner's fallback")
            ->expression(new Expression('concat(name, ?)'), ['!'])->injective();
        $dictionary->column('start`date', Type::date());
        $dictionary->column('end', Type::date());
        $dictionary->source("CLICKHOUSE(TABLE 'services')")->layout('COMPLEX_KEY_RANGE_HASHED()')
            ->range('start`date', 'end')->lifetime(min: 60, max: 300)
            ->settings(['max_threads' => 8])->settings(['max_threads' => 2])->comment("owner's lookup");

        $this->assertInstanceOf(DictionaryAttributeDefinition::class, $attribute);
        $this->assertSame([$first, $dictionary->columns[1], $attribute, $dictionary->columns[3], $dictionary->columns[4]], $dictionary->columns);
        $this->assertSame(['!'], $dictionary->getBindings());
        $this->assertSame(
            "create dictionary `tenant`.`app_services` on cluster `configured` (`tenant.id` UInt64, `id` String, `label` String default 'owner\\'s fallback' expression concat(name, ?) injective, `start``date` Date, `end` Date) primary key `tenant.id`, `id` source(CLICKHOUSE(TABLE 'services')) lifetime(min 60 max 300) layout(COMPLEX_KEY_RANGE_HASHED()) range(min `start``date` max `end`) settings(`max_threads` = 2) comment 'owner\\'s lookup'",
            $connection->getSchemaGrammar()->compileCreateDictionary($dictionary),
        );
    }

    #[DataProvider('literalDefaults')]
    public function testDefaultsAreLiteralsNotParametersOrCasts(mixed $value, string $literal): void
    {
        $connection = $this->connection();
        $dictionary = (new DictionaryDefinition($connection, 'lookup'))->source("CLICKHOUSE(TABLE 'source')")->layout('HASHED()');
        $dictionary->primaryKey('id', Type::uint64());
        $dictionary->column('value', Type::string())->default($value);

        $this->assertSame(
            'create dictionary `lookup` (`id` UInt64, `value` String default ' . $literal . ") primary key `id` source(CLICKHOUSE(TABLE 'source')) layout(HASHED())",
            $connection->getSchemaGrammar()->compileCreateDictionary($dictionary),
        );
        $this->assertSame([], $dictionary->getBindings());
    }

    /**
     * Provide native literal forms, including precision and binary boundaries.
     */
    public static function literalDefaults(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'false' => [false, '0'];
        yield 'true' => [true, '1'];
        yield 'integer' => [-42, '-42'];
        yield 'whole float' => [1.0, '1.0'];
        yield 'precise float' => [1.2345678901234567, '1.2345678901234567'];
        yield 'nan' => [NAN, 'nan'];
        yield 'positive infinity' => [INF, 'inf'];
        yield 'negative infinity' => [-INF, '-inf'];
        yield 'wide integer' => ['18446744073709551615', "'18446744073709551615'"];
        yield 'empty array' => [[], '[]'];
        yield 'nested array' => [[[1, 2], [3, 4]], '[[1, 2], [3, 4]]'];
        yield 'literal array members' => [[null, "a'\\\0\xFF", 1.0], "[null, 'a\\'\\\\\\0\xFF', 1.0]"];
        yield 'trusted literal' => [new Expression('[1, 2]'), '[1, 2]'];
    }

    public function testAttributeFlagsAndExpressionsCanBeReplacedWithoutRetainingBindings(): void
    {
        $connection = $this->connection();
        $dictionary = (new DictionaryDefinition($connection, 'lookup'))->source("CLICKHOUSE(TABLE 'source')")->layout('HASHED()')->lifetime(0);
        $column = $dictionary->primaryKey('parent', Type::uint64())->default(0)->hierarchical()->bidirectional()->injective()->isObjectId()
            ->expression('old + ?', [1])->expression('parent');
        $sql = $connection->getSchemaGrammar()->compileCreateDictionary($dictionary);
        $this->assertStringContainsString('default 0 expression parent hierarchical bidirectional injective is_object_id', $sql);
        $this->assertStringContainsString('primary key `parent`', $sql);
        $this->assertStringContainsString('lifetime(0)', $sql);
        $this->assertSame([], $dictionary->getBindings());

        $this->assertSame($column, $column->primary(false)->hierarchical(false)->bidirectional(false)->injective(false)->isObjectId(false));
        $this->assertSame("create dictionary `lookup` (`parent` UInt64 default 0 expression parent) source(CLICKHOUSE(TABLE 'source')) lifetime(0) layout(HASHED())", $connection->getSchemaGrammar()->compileCreateDictionary($dictionary));
    }

    public function testExpressionBindingsKeepNumericOrderAndReuseIdenticalNamedValues(): void
    {
        $dictionary = new DictionaryDefinition($this->connection(), 'lookup');
        $dictionary->column('first', Type::uint64())->expression('? + {shared:UInt64}', [7 => 1, 'shared' => 2]);
        $dictionary->column('second', Type::uint64())->expression('? + {shared:UInt64}', ['shared' => 2, 3]);

        $this->assertSame([1, 'shared' => 2, 3], $dictionary->getBindings());
    }

    public function testConflictingNamedBindingsFailBeforeEndpointOpening(): void
    {
        $connection = $this->connection();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting dictionary expression values for binding [shared]');

        $connection->getSchemaBuilder()->createDictionary('lookup', static function (DictionaryDefinition $dictionary): void {
            $dictionary->primaryKey('id', Type::uint64());
            $dictionary->column('first', Type::uint64())->expression('{shared:UInt64}', ['shared' => 1]);
            $dictionary->column('second', Type::uint64())->expression('{shared:UInt64}', ['shared' => '1']);
            $dictionary->source("CLICKHOUSE(TABLE 'source')")->layout('HASHED()');
        });
    }

    public function testCreateReplaceAndDropRespectSchemaPolicyAndExecutionHooks(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);
        $connection->setTablePrefix('app_');
        $executed = [];
        $connection->beforeExecuting(static function (string $sql, array $bindings) use (&$executed): void {
            $executed[] = [$sql, $bindings];
        });
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder()->withoutCluster();
            $schema->createDictionary('lookup', function (DictionaryDefinition $dictionary): void {
                $this->assertNull($dictionary->cluster);
                $dictionary->onCluster()->primaryKey('id', Type::uint64());
                $dictionary->column('value', Type::uint64())->expression('id + ?', [7]);
                $dictionary->source("CLICKHOUSE(TABLE 'source')")->layout('HASHED()');
            });
            $schema->onCluster('selected')->createOrReplaceDictionary('lookup', function (DictionaryDefinition $dictionary): void {
                $this->assertSame('selected', $dictionary->cluster);
                $dictionary->withoutCluster()->primaryKey('id', Type::uint64());
                $dictionary->source("CLICKHOUSE(TABLE 'source')")->layout('HASHED()');
            });
            $schema->dropDictionary('other.lookup');
            $schema->withoutCluster()->dropDictionaryIfExists('other.lookup');
        });

        $this->assertCount(4, $logs);
        $this->assertSame([7], $executed[0][1]);
        $this->assertStringContainsString('on cluster `configured`', $executed[0][0]);
        $this->assertStringStartsWith('create or replace dictionary `app_lookup` (', $executed[1][0]);
        $this->assertSame(['drop dictionary `other`.`app_lookup` on cluster `selected`', []], $executed[2]);
        $this->assertSame(['drop dictionary if exists `other`.`app_lookup`', []], $executed[3]);
        $this->assertSame('configured', $connection->getConfig('cluster'));
        $this->assertFalse($connection->hasModifiedRecords());
    }

    public function testExplicitClusterCannotSilentlyBecomeLocal(): void
    {
        $dictionary = new DictionaryDefinition($this->connection(), 'lookup');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No ClickHouse cluster is configured');

        $dictionary->onCluster();
    }

    #[DataProvider('missingParts')]
    public function testMissingRequiredDefinitionPartsFailBeforeExecution(string $missing): void
    {
        $connection = $this->connection();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires attributes, source(), and layout()');

        $connection->getSchemaBuilder()->createDictionary('lookup', static function (DictionaryDefinition $dictionary) use ($missing): void {
            if ($missing !== 'attributes') {
                $dictionary->primaryKey('id', Type::uint64());
            }
            if ($missing !== 'source') {
                $dictionary->source("CLICKHOUSE(TABLE 'source')");
            }
            if ($missing !== 'layout') {
                $dictionary->layout('HASHED()');
            }
        });
    }

    /**
     * Provide the required components of a native dictionary definition.
     */
    public static function missingParts(): iterable
    {
        yield ['attributes'];
        yield ['source'];
        yield ['layout'];
    }

    /**
     * Build real compilers without a reachable endpoint.
     */
    protected function connection(array $config = []): Connection
    {
        $config += ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        );
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
