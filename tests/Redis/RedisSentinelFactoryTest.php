<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Hypervel\Config\Repository;
use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisSentinelFactory;
use Hypervel\Redis\Subscriber\CommandBuilder;
use Hypervel\Tests\Redis\Fixtures\RespServer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use RedisException;
use RedisSentinel;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_shift;
use function fwrite;
use function strlen;

class RedisSentinelFactoryTest extends TestCase
{
    use VerifiesDoubles;

    public function testConnectToMasterAcceptsDocumentedMinimalSentinelConfiguration(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);
        $config = (new RedisConfig(new Repository([
            'database' => [
                'redis' => [
                    'options' => [],
                    'default' => [
                        'username' => null,
                        'password' => null,
                        'database' => 0,
                        'sentinel' => [
                            'enabled' => true,
                            'nodes' => ['127.0.0.1:26379'],
                            'master_name' => 'primary',
                        ],
                    ],
                ],
            ],
        ])))->connectionConfig('default');

        $factory->connectToMaster($config, $this->connectToExpectedPrimary(...));
        $this->assertSame([
            'host' => '127.0.0.1',
            'port' => 26379,
            'connectTimeout' => 0.0,
            'readTimeout' => 0.0,
        ], $factory->createdWith[0]);
    }

    public function testConnectToMasterFallsBackAcrossNodesAndUsesSentinelSettings(): void
    {
        $first = Double::for(RedisSentinel::class)->strict();
        $first->expects('getMasterAddrByName')
            ->with('primary')
            ->throws(new RuntimeException('Unavailable.'));
        $second = Double::for(RedisSentinel::class)->strict();
        $second->expects('getMasterAddrByName')
            ->with('primary')
            ->returns(['10.0.0.1', '6380']);
        $factory = new RedisSentinelFactoryFixture($first, $second);

        $factory->connectToMaster($this->sentinelConfig([
            'nodes' => ['tcp://127.0.0.1:26379', 'tcp://127.0.0.2:26380'],
            'username' => 'sentinel-user',
            'password' => '0',
            'timeout' => 2.5,
            'read_timeout' => 1.5,
        ]), $this->connectToExpectedPrimary(...));

        $this->assertCount(2, $factory->createdWith);

        foreach ($factory->createdWith as $options) {
            $this->assertSame(2.5, $options['connectTimeout']);
            $this->assertSame(1.5, $options['readTimeout']);
            $this->assertSame(['sentinel-user', '0'], $options['auth']);
            $this->assertArrayNotHasKey('persistent', $options);
            $this->assertArrayNotHasKey('retryInterval', $options);
        }
    }

    public function testDiscoveryTriesEachDistinctAddressOnceAfterAConnectionFailure(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->times(3)->with('primary')
            ->returns(['old', 6379], ['old', 6379], ['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel, $sentinel, $sentinel);
        $attempts = [];

        $factory->connectToMaster(
            $this->sentinelConfig(['nodes' => ['a:26379', 'b:26379', 'c:26379']]),
            function (string $host, int $port) use (&$attempts): Redis {
                $attempts[] = $host;
                if ($host === 'old') {
                    throw new RedisException('Connection refused');
                }

                return $this->connectToExpectedPrimary($host, $port);
            },
        );

        $this->assertSame(['old', '10.0.0.1'], $attempts);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRejectedCandidateClosesTheSocketAndContinuesDiscovery(bool $disconnected): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->times(2)->with('primary')->returns(['redis-a', 6379], ['redis-b', 6379]);
        $factory = new RedisSentinelFactoryFixture($sentinel, $sentinel);
        $replica = Double::for(Redis::class)->strict();
        if ($disconnected) {
            $replica->expects('rawCommand')->with('ROLE')->throws(new RedisException('Disconnected'));
            $replica->expects('close')->throws(new RedisException('Already closed'));
        } else {
            $replica->expects('rawCommand')->with('ROLE')->returns(['slave', 'redis-b', 6379, 'connected', 0]);
            $replica->expects('close')->returns(true);
        }
        $primary = Double::for(Redis::class)->strict();
        $primary->expects('rawCommand')->with('ROLE')->returns(['master', 0, []]);

        $client = $factory->connectToMaster(
            $this->sentinelConfig(['nodes' => ['127.0.0.1:26379', '127.0.0.1:26380']]),
            static fn (string $host): Redis => $host === 'redis-a' ? $replica : $primary,
        );

        $this->assertSame($primary, $client);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRoleFailureClosesTheClientAndPreservesTheError(bool $canceled): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->returns(['redis-a', 6379]);
        $factory = new RedisSentinelFactoryFixture($sentinel);
        $failure = $canceled ? new CanceledException('role canceled') : new RedisException('NOPERM ROLE');
        $client = Double::for(Redis::class)->strict();
        $client->expects('rawCommand')->with('ROLE')->throws($failure);
        $client->expects('close')->throws(new RedisException('already closed'));

        try {
            $factory->connectToMaster($this->sentinelConfig(), static fn (): Redis => $client);
            $this->fail('Expected the role check to fail.');
        } catch (RedisException|CanceledException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testConnectToMasterPreservesExactCancellation(): void
    {
        $cancellation = new CanceledException('sentinel canceled');
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->throws($cancellation);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        try {
            $factory->connectToMaster($this->sentinelConfig(), $this->connectToExpectedPrimary(...));
            $this->fail('Expected the cancellation to escape.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testConnectToMasterUsesSentinelPasswordWithoutUsername(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $factory->connectToMaster($this->sentinelConfig([
            'password' => 'secret',
        ]), $this->connectToExpectedPrimary(...));

        $this->assertSame('secret', $factory->createdWith[0]['auth']);
    }

    #[DataProvider('sentinelEndpoints')]
    public function testConnectToMasterPreservesSentinelEndpoint(string $node, string $host): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $factory->connectToMaster($this->sentinelConfig([
            'nodes' => [$node],
        ]), $this->connectToExpectedPrimary(...));

        $this->assertSame($host, $factory->createdWith[0]['host']);
        $this->assertSame(26379, $factory->createdWith[0]['port']);
    }

    public static function sentinelEndpoints(): array
    {
        return [
            'bare IPv4' => ['127.0.0.1:26379', '127.0.0.1'],
            'bracketed IPv6' => ['[::1]:26379', '[::1]'],
            'explicit TCP' => ['tcp://redis.test:26379', 'tcp://redis.test'],
            'explicit TLS with IPv6' => ['TLS://[::1]:26379', 'tls://[::1]'],
        ];
    }

    #[DataProvider('sentinelContexts')]
    public function testConnectToMasterPassesSentinelContextToPhpRedis(array $context, ?array $expected): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $factory->connectToMaster($this->sentinelConfig([
            'context' => $context,
        ]), $this->connectToExpectedPrimary(...));

        if ($expected === null) {
            $this->assertArrayNotHasKey('ssl', $factory->createdWith[0]);
        } else {
            $this->assertSame($expected, $factory->createdWith[0]['ssl']);
        }
    }

    public static function sentinelContexts(): array
    {
        $options = ['verify_peer' => false, 'cafile' => '/tmp/ca.pem'];

        return [
            'empty' => [[], null],
            'flat' => [$options, $options],
        ];
    }

    #[TestWith(['user:password@127.0.0.1:26379'])]
    #[TestWith(['tcp://127.0.0.1:26379/path'])]
    #[TestWith(['fe80::1:2637'])]
    #[TestWith(['::1'])]
    #[TestWith(['udp://localhost:26379'])]
    #[TestWith(['invalid-node'])]
    #[TestWith(['localhost:26379x'])]
    public function testInvalidSentinelNodesIdentifyOnlyTheirPosition(string $node): void
    {
        try {
            $this->sentinelConfig(['nodes' => ['localhost:26379', $node]]);
            $this->fail('Expected invalid Sentinel configuration to fail before discovery.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('sentinel node 2', $exception->getMessage());
            $this->assertStringNotContainsString($node, $exception->getMessage());
        }
    }

    public function testConnectToMasterAggregatesEveryNodeFailure(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->times(2)
            ->with('primary')
            ->throws(new RuntimeException('Connection refused.'));
        $factory = new RedisSentinelFactoryFixture($sentinel, $sentinel);

        try {
            $factory->connectToMaster($this->sentinelConfig([
                'nodes' => ['second:26379', 'tcp://127.0.0.1:26379'],
            ]), $this->connectToExpectedPrimary(...));
            $this->fail('Expected Sentinel resolution to fail.');
        } catch (InvalidRedisConnectionException $exception) {
            $this->assertStringContainsString('[second:26379]: Connection refused.', $exception->getMessage());
            $this->assertStringContainsString(
                '[tcp://127.0.0.1:26379]: Connection refused.',
                $exception->getMessage(),
            );
        }
    }

    #[TestWith(['', 'not-a-port'])]
    #[TestWith(['localhost', 0])]
    #[TestWith(['localhost', '65536'])]
    public function testConnectToMasterRejectsMalformedMasterResponse(string $host, int|string $port): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->returns([$host, $port]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $this->expectException(InvalidRedisConnectionException::class);
        $this->expectExceptionMessageIsOrContains(
            '[tcp://127.0.0.1:26379]: master was not resolved'
        );

        $factory->connectToMaster($this->sentinelConfig(), $this->connectToExpectedPrimary(...));
    }

    public function testConnectToMasterRedactsSentinelAuthErrors(): void
    {
        $command = CommandBuilder::build(['AUTH', 'sentinel-secret']);
        $server = new RespServer;
        $endpoint = $server->endpoint();
        $server->start(function ($client) use ($command): void {
            RespServer::readExact($client, strlen($command));
            fwrite($client, "-ERR unknown command 'AUTH', with args beginning with: 'sentinel-secret'\r\n");
        });

        try {
            (new RedisSentinelFactory)->connectToMaster($this->sentinelConfig([
                'nodes' => [$endpoint],
                'password' => 'sentinel-secret',
                'timeout' => 1.0,
                'read_timeout' => 1.0,
            ]), $this->connectToExpectedPrimary(...));
            $this->fail('Expected Sentinel resolution to fail.');
        } catch (InvalidRedisConnectionException $exception) {
            $this->assertSame(
                "Unable to resolve Redis master [primary] from Sentinel nodes: [{$endpoint}]: authentication failed.",
                $exception->getMessage(),
            );
        } finally {
            $server->wait();
        }
    }

    private function connectToExpectedPrimary(string $host, int $port): Redis
    {
        $this->assertSame(['10.0.0.1', 6380], [$host, $port]);
        $client = Double::for(Redis::class)->strict();
        $client->expects('rawCommand')->with('ROLE')->returns(['master', 0, []]);

        return $client;
    }

    private function sentinelConfig(array $overrides = []): array
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'sentinel' => $overrides + [
                    'enabled' => true,
                    'nodes' => ['tcp://127.0.0.1:26379'],
                    'master_name' => 'primary',
                ],
            ],
        ]]]);

        return (new RedisConfig($config))->connectionConfig('default');
    }
}

class RedisSentinelFactoryFixture extends RedisSentinelFactory
{
    public array $createdWith = [];

    /**
     * @var list<RedisSentinel>
     */
    private array $sentinels;

    /**
     * Create a factory with configured Sentinel clients.
     */
    public function __construct(RedisSentinel ...$sentinels)
    {
        $this->sentinels = $sentinels;
    }

    /**
     * Return the next configured Sentinel client.
     */
    public function create(array $options = []): RedisSentinel
    {
        $this->createdWith[] = $options;

        return array_shift($this->sentinels);
    }
}
