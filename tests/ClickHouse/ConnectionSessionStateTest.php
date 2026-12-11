<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

class ConnectionSessionStateTest extends TestCase
{
    use VerifiesDoubles;

    public function testSessionStateFollowsNestedCallbacksAndIsClearedAfterFailure(): void
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'host' => 'not-opened.invalid', 'database' => 'analytics', 'username' => 'default', 'password' => ''];
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $connection->expects('transport')->times(2)->returns(Double::for(Transport::class)->strict());

        $this->assertFalse($connection->inSession());
        $result = $connection->session(function () use ($connection): int {
            $this->assertTrue($connection->inSession());
            $connection->session(function () use ($connection): void {
                $this->assertTrue($connection->inSession());
            });
            $this->assertTrue($connection->inSession());

            return 42;
        });
        $this->assertSame(42, $result);
        $this->assertFalse($connection->inSession());

        $failure = new RuntimeException('Application failure.');

        try {
            $connection->session(function () use ($connection, $failure): never {
                $this->assertTrue($connection->inSession());

                throw $failure;
            });
            $this->fail('The session must propagate its callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertFalse($connection->inSession());
    }
}
