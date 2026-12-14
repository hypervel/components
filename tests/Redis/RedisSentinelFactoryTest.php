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
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RedisSentinel;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_replace;
use function array_shift;
use function fwrite;
use function strlen;

class RedisSentinelFactoryTest extends TestCase
{
    use VerifiesDoubles;

    public function testResolveMasterAcceptsDocumentedMinimalSentinelConfiguration(): void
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

        $this->assertSame(['10.0.0.1', 6380], $factory->resolveMaster($config));
        $this->assertSame([
            'host' => '127.0.0.1',
            'port' => 26379,
            'connectTimeout' => 0.0,
            'readTimeout' => 0.0,
        ], $factory->createdWith[0]);
    }

    public function testResolveMasterFallsBackAcrossNodesAndUsesSentinelSettings(): void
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

        $master = $factory->resolveMaster($this->sentinelConfig([
            'nodes' => ['tcp://127.0.0.1:26379', 'tcp://127.0.0.2:26380'],
            'username' => 'sentinel-user',
            'password' => '0',
            'timeout' => 2.5,
            'read_timeout' => 1.5,
        ]));

        $this->assertSame(['10.0.0.1', 6380], $master);
        $this->assertCount(2, $factory->createdWith);

        foreach ($factory->createdWith as $options) {
            $this->assertSame(2.5, $options['connectTimeout']);
            $this->assertSame(1.5, $options['readTimeout']);
            $this->assertSame(['sentinel-user', '0'], $options['auth']);
            $this->assertArrayNotHasKey('persistent', $options);
            $this->assertArrayNotHasKey('retryInterval', $options);
        }
    }

    public function testResolveMasterPreservesExactCancellation(): void
    {
        $cancellation = new CanceledException('sentinel canceled');
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->throws($cancellation);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        try {
            $factory->resolveMaster($this->sentinelConfig());
            $this->fail('Expected the cancellation to escape.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testResolveMasterUsesSentinelPasswordWithoutUsername(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $factory->resolveMaster($this->sentinelConfig([
            'password' => 'secret',
        ]));

        $this->assertSame('secret', $factory->createdWith[0]['auth']);
    }

    #[DataProvider('sentinelEndpoints')]
    public function testResolveMasterPreservesSentinelEndpoint(string $node, string $host): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $factory->resolveMaster($this->sentinelConfig([
            'nodes' => [$node],
        ]));

        $this->assertSame($host, $factory->createdWith[0]['host']);
        $this->assertSame(26379, $factory->createdWith[0]['port']);
    }

    public static function sentinelEndpoints(): array
    {
        return [
            'bare IPv4' => ['127.0.0.1:26379', '127.0.0.1'],
            'bracketed IPv6' => ['[::1]:26379', '[::1]'],
            'explicit TCP' => ['tcp://redis.test:26379', 'tcp://redis.test'],
            'explicit TLS with IPv6' => ['tls://[::1]:26379', 'tls://[::1]'],
        ];
    }

    #[DataProvider('sentinelContexts')]
    public function testResolveMasterNormalizesSentinelContext(array $context, ?array $expected): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->returns(['10.0.0.1', 6380]);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $factory->resolveMaster($this->sentinelConfig([
            'context' => $context,
        ]));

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
            'ssl' => [['ssl' => $options], $options],
            'stream' => [['stream' => $options], $options],
        ];
    }

    public function testResolveMasterRejectsUnsupportedNodeComponents(): void
    {
        $factory = new RedisSentinelFactory;

        try {
            $factory->resolveMaster($this->sentinelConfig([
                'nodes' => [
                    'user:password@127.0.0.1:26379',
                    'tcp://127.0.0.1:26379/path',
                ],
            ]));
            $this->fail('Expected Sentinel resolution to fail.');
        } catch (InvalidRedisConnectionException $exception) {
            $this->assertStringContainsString(
                '[user:password@127.0.0.1:26379]: unsupported node format',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '[tcp://127.0.0.1:26379/path]: unsupported node format',
                $exception->getMessage(),
            );
        }
    }

    public function testResolveMasterRejectsUnbracketedIpv6Nodes(): void
    {
        $factory = new RedisSentinelFactory;

        try {
            $factory->resolveMaster($this->sentinelConfig([
                'nodes' => ['fe80::1:2637', '::1'],
            ]));
            $this->fail('Expected Sentinel resolution to fail.');
        } catch (InvalidRedisConnectionException $exception) {
            $this->assertStringContainsString(
                '[fe80::1:2637]: IPv6 node addresses must be bracketed, for example [::1]:26379',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '[::1]: IPv6 node addresses must be bracketed, for example [::1]:26379',
                $exception->getMessage(),
            );
        }
    }

    public function testResolveMasterAggregatesEveryNodeFailure(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')
            ->with('primary')
            ->throws(new RuntimeException('Connection refused.'));
        $factory = new RedisSentinelFactoryFixture($sentinel);

        try {
            $factory->resolveMaster($this->sentinelConfig([
                'nodes' => ['invalid-node', 'tcp://127.0.0.1:26379'],
            ]));
            $this->fail('Expected Sentinel resolution to fail.');
        } catch (InvalidRedisConnectionException $exception) {
            $this->assertStringContainsString('[invalid-node]: invalid node', $exception->getMessage());
            $this->assertStringContainsString(
                '[tcp://127.0.0.1:26379]: Connection refused.',
                $exception->getMessage(),
            );
        }
    }

    public function testResolveMasterRejectsMalformedMasterResponse(): void
    {
        $sentinel = Double::for(RedisSentinel::class)->strict();
        $sentinel->expects('getMasterAddrByName')->returns(['', 'not-a-port']);
        $factory = new RedisSentinelFactoryFixture($sentinel);

        $this->expectException(InvalidRedisConnectionException::class);
        $this->expectExceptionMessageIsOrContains(
            '[tcp://127.0.0.1:26379]: master was not resolved'
        );

        $factory->resolveMaster($this->sentinelConfig());
    }

    public function testResolveMasterRedactsSentinelAuthErrors(): void
    {
        $command = CommandBuilder::build(['AUTH', 'sentinel-secret']);
        $server = new RespServer;
        $endpoint = $server->endpoint();
        $server->start(function ($client) use ($command): void {
            RespServer::readExact($client, strlen($command));
            fwrite($client, "-ERR unknown command 'AUTH', with args beginning with: 'sentinel-secret'\r\n");
        });

        try {
            (new RedisSentinelFactory)->resolveMaster($this->sentinelConfig([
                'nodes' => [$endpoint],
                'password' => 'sentinel-secret',
                'timeout' => 1.0,
                'read_timeout' => 1.0,
            ]));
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

    /**
     * Create a complete Sentinel topology block.
     */
    private function sentinelConfig(array $overrides = []): array
    {
        return [
            'sentinel' => array_replace([
                'enabled' => true,
                'nodes' => ['tcp://127.0.0.1:26379'],
                'master_name' => 'primary',
                'username' => null,
                'password' => null,
                'timeout' => 0.0,
                'read_timeout' => 0.0,
                'context' => [],
            ], $overrides),
        ];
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
