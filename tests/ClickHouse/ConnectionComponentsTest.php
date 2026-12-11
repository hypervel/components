<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Grammar as SchemaGrammar;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Tests\TestCase;

class ConnectionComponentsTest extends TestCase
{
    public function testTypedAccessorsPreserveLazyInitializationIdentityAndSubclasses(): void
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder
        );

        $this->assertNull($connection->getSchemaGrammar());
        $query = $connection->query();
        $this->assertSame($connection, $query->getConnection());
        $this->assertSame($connection->getQueryGrammar(), $query->grammar);
        $this->assertSame($connection->getPostProcessor(), $query->processor);
        $this->assertNull($connection->getSchemaGrammar());
        $connection->getSchemaBuilder();
        $schemaGrammar = $connection->getSchemaGrammar();
        $this->assertInstanceOf(SchemaGrammar::class, $schemaGrammar);
        $connection->getSchemaBuilder();
        $this->assertSame($schemaGrammar, $connection->getSchemaGrammar());

        $grammar = new CustomComponentQueryGrammar($connection);
        $schemaGrammar = new CustomComponentSchemaGrammar($connection);
        $processor = new CustomComponentProcessor(new BinaryJsonDecoder);
        $this->assertSame($connection, $connection->setQueryGrammar($grammar));
        $this->assertSame($connection, $connection->setSchemaGrammar($schemaGrammar));
        $this->assertSame($connection, $connection->setPostProcessor($processor));
        $connection->getSchemaBuilder();
        $this->assertSame($grammar, $connection->getQueryGrammar());
        $this->assertSame($schemaGrammar, $connection->getSchemaGrammar());
        $this->assertSame($processor, $connection->getPostProcessor());
        $this->assertSame($grammar, $connection->query()->grammar);
        $this->assertSame($processor, $connection->query()->processor);
    }
}

class CustomComponentQueryGrammar extends Grammar
{
}

class CustomComponentSchemaGrammar extends SchemaGrammar
{
}

class CustomComponentProcessor extends Processor
{
}
