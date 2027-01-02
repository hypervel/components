<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Hypervel\Config\Repository;
use Hypervel\Redis\BackoffAlgorithm;
use Hypervel\Redis\ClusterReadRouting;
use Hypervel\Redis\Exceptions\InvalidRedisOptionException;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisSerializer;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class RedisConfigTest extends TestCase
{
    use InteractsWithExceptionTraces;

    public function testConnectionConfigAppliesOptionalStandaloneDefaults(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'client' => 'phpredis',
            'options' => ['prefix' => 'shared:'],
            'default' => ['host' => '127.0.0.1', 'port' => 6379],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame([
            'scheme' => null,
            'username' => null,
            'password' => null,
            'database' => 0,
            'name' => null,
            'timeout' => null,
            'context' => [],
            'options' => [
                'prefix' => 'shared:',
                'read_timeout' => 0.0,
                'tcp_keepalive' => 0,
                'max_retries' => 3,
                'backoff_algorithm' => BackoffAlgorithm::DecorrelatedJitter,
                'backoff_base' => 100,
                'backoff_cap' => 1000,
            ],
            'events' => false,
            'pool' => [],
        ], [
            'scheme' => $connection['scheme'],
            'username' => $connection['username'],
            'password' => $connection['password'],
            'database' => $connection['database'],
            'name' => $connection['name'],
            'timeout' => $connection['timeout'],
            'context' => $connection['context'],
            'options' => $connection['options'],
            'events' => $connection['events'],
            'pool' => $connection['pool'],
        ]);
        $this->assertArrayNotHasKey('retry_interval', $connection);
    }

    public function testConnectionConfigRejectsUnsupportedClient(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The phpredis Redis client is the only supported client.');

        $config = new Repository(['database' => ['redis' => [
            'client' => 'predis',
            'default' => ['host' => '127.0.0.1', 'port' => 6379],
        ]]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testConnectionConfigRejectsLaravelClusterNamespace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'The redis.clusters configuration is not supported. Configure cluster settings on a named Redis connection.'
        );

        $config = new Repository(['database' => ['redis' => [
            'clusters' => ['cache' => []],
            'default' => ['host' => '127.0.0.1', 'port' => 6379],
        ]]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testConnectionConfigThrowsForNonArrayConnectionEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [default] must be an array.');

        $config = new Repository(['database' => ['redis' => [
            'default' => 'tcp://127.0.0.1:6379',
        ]]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testConnectionConfigThrowsWhenHostPortMissingForDirectConnection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [custom] must define host and port.');

        $config = new Repository(['database' => ['redis' => [
            'custom' => ['foo' => 'bar'],
        ]]]);

        (new RedisConfig($config))->connectionConfig('custom');
    }

    public function testConnectionConfigIsHiddenFromExceptionTraces(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'custom' => ['password' => 'secret-password'],
        ]]]);

        $this->assertTraceArgumentsHide(
            'secret-password',
            fn () => (new RedisConfig($config))->connectionConfig('custom'),
        );
    }

    public function testConnectionConfigRejectsUnsupportedScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [default] scheme must be tcp or tls.');

        $config = new Repository(['database' => ['redis' => [
            'default' => [
                'scheme' => 'ssl',
                'host' => '127.0.0.1',
                'port' => 6379,
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    #[TestWith([['context' => ['ssl' => null, 'stream' => []]], 'context'])]
    #[TestWith([['context' => ['stream' => ['verify_peer' => true], 'verify_peer' => false]], 'context'])]
    #[TestWith([['url' => 'rediss://localhost?context[ssl][verify_peer]=true'], 'context'])]
    #[TestWith([['sentinel' => ['context' => ['ssl' => []]]], 'sentinel.context'])]
    #[TestWith([['sentinel' => ['context' => false]], 'sentinel.context'])]
    public function testOnlyFlatStreamOptionsAreAccepted(array $settings, string $setting): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($setting);

        RedisConfig::parseConnection('default', ['default' => $settings]);
    }

    public function testConnectionConfigRejectsInvalidContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [default] context must be an array.');

        $config = new Repository(['database' => ['redis' => [
            'default' => [
                'context' => 'invalid',
                'host' => '127.0.0.1',
                'port' => 6379,
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testConnectionConfigMergesSharedAndConnectionOptions(): void
    {
        $redisConfig = [
            'options' => ['prefix' => 'global:', 'serializer' => 'php', 'tcp_keepalive' => 30],
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'database' => 0,
                'options' => ['prefix' => 'default:', 'tcp_keepalive' => 0],
            ],
        ];

        $config = new Repository(['database' => ['redis' => $redisConfig]]);

        $connectionConfig = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame('default:', $connectionConfig['options']['prefix']);
        $this->assertSame(RedisSerializer::Php, $connectionConfig['options']['serializer']);
        $this->assertSame(0, $connectionConfig['options']['tcp_keepalive']);
    }

    #[TestWith([['prefix' => 'top-level:'], 'options.prefix'])]
    #[TestWith([['prefix' => null], 'options.prefix'])]
    #[TestWith([['url' => 'redis://localhost?read_timeout=3'], 'options.read_timeout'])]
    #[TestWith([['tcp_keepalive' => 1], 'options.tcp_keepalive'])]
    #[TestWith([['host' => '/tmp/redis.sock', 'port' => 0, 'options' => ['tcp_keepalive' => 10]], 'Unix socket'])]
    #[TestWith([['url' => 'redis://localhost?SCAN=1'], 'options.scan_retry and options.scan_prefix'])]
    #[TestWith([['options' => ['scan' => 1]], 'scan_retry'])]
    #[TestWith([['options' => ['bogus' => 'value']], 'bogus'])]
    #[TestWith([['options' => ['backoff_algorithm' => 'bogus']], 'backoff_algorithm'])]
    #[TestWith([['options' => ['backoff_algorithm' => 0]], 'backoff_algorithm'])]
    #[TestWith([['options' => ['SeRiAlIzEr' => 'php']], 'snake_case'])]
    #[TestWith([['options' => [1 => 'json']], 'named Redis options'])]
    #[TestWith([['options' => ['failover' => 'distribute']], 'read_routing'])]
    #[TestWith([['url' => 'redis://localhost?failover=none'], 'options.read_routing'])]
    #[TestWith([['options' => ['read_routing' => 'primary_and_replicas']], 'Cluster'])]
    #[TestWith([['cluster' => ['enabled' => true, 'seeds' => ['node:7000']], 'options' => ['read_routing' => ClusterReadRouting::Replicas]], 'primary_and_replicas'])]
    #[TestWith([['url' => 'redis://host?cluster[enabled]=true&cluster[seeds][]=host:6379&options[read_routing]=replicas'], 'primary_and_replicas'])]
    #[TestWith([['options' => ['read_timeout' => -0.1]], 'read_timeout'])]
    #[TestWith([['url' => 'redis://localhost?options[read_timeout]=-0.0'], 'read_timeout'])]
    #[TestWith([['options' => ['scan_retry' => 'false']], 'boolean'])]
    #[TestWith([['url' => 'redis://localhost?options[max_retries]=-0'], 'max_retries'])]
    public function testInvalidOptionsFailBeforeOpeningAClient(array $settings, string $message): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => ['prefix' => 'shared:'],
            'default' => $settings + ['host' => '127.0.0.1', 'port' => 6379],
        ]]]);

        $this->expectException(InvalidRedisOptionException::class);
        $this->expectExceptionMessage($message);
        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testEventOverridePreservesConfigUntilExplicitlyChanged(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'events' => true,
                'options' => [],
            ],
        ]]]);
        $redisConfig = new RedisConfig($config);

        $this->assertTrue($redisConfig->connectionConfig('default')['events']);

        $redisConfig->disableEvents();
        $this->assertFalse($redisConfig->connectionConfig('default')['events']);

        $redisConfig->enableEvents();
        $this->assertTrue($redisConfig->connectionConfig('default')['events']);
    }

    public function testEventOverrideCreatesEventConfigForFutureAssemblies(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'options' => [],
            ],
        ]]]);
        $redisConfig = new RedisConfig($config);

        $redisConfig->enableEvents();

        $this->assertTrue($redisConfig->connectionConfig('default')['events']);
    }

    public function testConnectionConfigThrowsForMissingConnection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Redis connection [default] has not been configured.');

        $config = new Repository(['database' => ['redis' => []]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testConnectionConfigThrowsForInvalidConnectionOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [default] options must be an array.');

        $config = new Repository(['database' => ['redis' => [
            'options' => ['prefix' => 'global:'],
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'database' => 0,
                'options' => 'invalid',
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('default');
    }

    public function testClusterCanDisableSharedKeepaliveWithoutLosingTheSharedPrefix(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => ['prefix' => 'shared:', 'tcp_keepalive' => 30],
            'default' => [
                'cluster' => ['enabled' => true, 'seeds' => ['localhost:6379']],
                'options' => ['tcp_keepalive' => 0, 'scan_retry' => true],
            ],
        ]]]);

        $redis = new RedisConfig($config);
        $connection = $redis->connectionConfig('default');
        $this->assertSame('shared:', $connection['options']['prefix']);
        $this->assertTrue($connection['options']['scan_retry']);

        $config->set('database.redis.default.options', []);
        $this->expectException(InvalidRedisOptionException::class);
        $this->expectExceptionMessage('tcp_keepalive');
        $redis->connectionConfig('default');
    }

    public function testConnectionConfigAcceptsClusterConnectionWithoutHostAndPort(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'clustered' => [
                'database' => '0',
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['127.0.0.1:7000', '127.0.0.1:7001'],
                ],
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('clustered');

        $this->assertSame('tcp', $connection['scheme']);
        $this->assertSame([], $connection['context']);
        $this->assertNull($connection['username']);
        $this->assertNull($connection['password']);
        $this->assertSame(
            ['tcp://127.0.0.1:7000', 'tcp://127.0.0.1:7001'],
            $connection['cluster']['seeds'],
        );
        $this->assertArrayNotHasKey('database', $connection);
        $this->assertArrayNotHasKey('name', $connection);
    }

    public function testConnectionConfigThrowsWhenClusterEnabledWithoutSeeds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [clustered] cluster seeds must be a non-empty array.');

        $config = new Repository(['database' => ['redis' => [
            'clustered' => [
                'cluster' => [
                    'enabled' => true,
                    'seeds' => [],
                ],
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('clustered');
    }

    #[DataProvider('invalidTopologyEntries')]
    public function testConnectionConfigRejectsInvalidClusterSeeds(mixed $seed): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Redis connection [clustered] cluster seed 1 requires host:port (1–65535) with optional tcp:// or tls://. Bracket IPv6 addresses.');

        $config = new Repository(['database' => ['redis' => [
            'clustered' => [
                'cluster' => [
                    'enabled' => true,
                    'seeds' => [$seed],
                ],
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('clustered');
    }

    public function testConfiguredTlsSchemeSecuresBareClusterSeeds(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'clustered' => [
                'scheme' => 'tls',
                'options' => [],
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['127.0.0.1:7000'],
                ],
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('clustered');

        $this->assertSame('tls', $connection['scheme']);
        $this->assertSame([], $connection['context']);
        $this->assertSame(['tls://127.0.0.1:7000'], $connection['cluster']['seeds']);
    }

    public function testSecureClusterSeedSelectsTlsTransport(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'clustered' => [
                'options' => [],
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['TLS://127.0.0.1:7000', '127.0.0.1:7001'],
                ],
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('clustered');

        $this->assertSame('tls', $connection['scheme']);
        $this->assertSame(
            ['tls://127.0.0.1:7000', 'tls://127.0.0.1:7001'],
            $connection['cluster']['seeds'],
        );
    }

    public function testNonEmptyClusterContextSelectsTlsTransport(): void
    {
        $context = ['verify_peer' => true];
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'clustered' => [
                'context' => $context,
                'options' => [],
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['127.0.0.1:7000'],
                ],
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('clustered');

        $this->assertSame('tls', $connection['scheme']);
        $this->assertSame($context, $connection['context']);
        $this->assertSame(['tls://127.0.0.1:7000'], $connection['cluster']['seeds']);
    }

    #[DataProvider('inconsistentClusterTransports')]
    public function testConnectionConfigRejectsInconsistentClusterTransport(array $connection): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            'PhpRedis applies one stream context to every discovered node; use a single tcp or tls transport across scheme, context, and seeds.'
        );

        $config = new Repository(['database' => ['redis' => [
            'clustered' => $connection,
        ]]]);

        (new RedisConfig($config))->connectionConfig('clustered');
    }

    public static function inconsistentClusterTransports(): array
    {
        return [
            'configured tcp with tls seed' => [[
                'scheme' => 'tcp',
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['tls://127.0.0.1:7000'],
                ],
            ]],
            'stream context with tcp seed' => [[
                'context' => ['verify_peer' => true],
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['tcp://127.0.0.1:7000'],
                ],
            ]],
            'configured tcp with stream context' => [[
                'scheme' => 'tcp',
                'context' => ['verify_peer' => true],
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['127.0.0.1:7000'],
                ],
            ]],
            'mixed seed schemes' => [[
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['tcp://127.0.0.1:7000', 'tls://127.0.0.1:7001'],
                ],
            ]],
        ];
    }

    public function testConnectionConfigNormalizesOptionalSentinelSettings(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'sentinel' => [
                'options' => [],
                'sentinel' => [
                    'enabled' => true,
                    'nodes' => ['tcp://127.0.0.1:26379'],
                    'master_name' => 'mymaster',
                ],
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('sentinel');

        $this->assertNull($connection['username']);
        $this->assertNull($connection['password']);
        $this->assertSame(0, $connection['database']);
        $this->assertNull($connection['name']);
        $this->assertSame('mymaster', $connection['sentinel']['master_name']);
        $this->assertNull($connection['sentinel']['username']);
        $this->assertNull($connection['sentinel']['password']);
        $this->assertSame(0.0, $connection['sentinel']['timeout']);
        $this->assertSame(0.0, $connection['sentinel']['read_timeout']);
        $this->assertSame([], $connection['sentinel']['context']);
    }

    public function testConnectionConfigThrowsWhenSentinelEnabledWithoutNodes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [sentinel] sentinel nodes must be a non-empty array.');

        $config = new Repository(['database' => ['redis' => [
            'sentinel' => [
                'sentinel' => [
                    'enabled' => true,
                    'nodes' => [],
                    'master_name' => 'mymaster',
                ],
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('sentinel');
    }

    #[DataProvider('invalidTopologyEntries')]
    public function testConnectionConfigRejectsInvalidSentinelNodes(mixed $node): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Redis connection [sentinel] sentinel node 1 requires host:port (1–65535) with optional tcp:// or tls://. Bracket IPv6 addresses and configure credentials separately.');

        $config = new Repository(['database' => ['redis' => [
            'sentinel' => [
                'sentinel' => [
                    'enabled' => true,
                    'nodes' => [$node],
                    'master_name' => 'mymaster',
                ],
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('sentinel');
    }

    public static function invalidTopologyEntries(): array
    {
        return [
            'non-string' => [null],
            'empty string' => [''],
            'URL scheme' => ['redis://127.0.0.1:7000'],
            'SSL alias' => ['ssl://127.0.0.1:7000'],
        ];
    }

    public function testConnectionConfigThrowsWhenSentinelEnabledWithoutMasterName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [sentinel] sentinel master name must be configured.');

        $config = new Repository(['database' => ['redis' => [
            'sentinel' => [
                'sentinel' => [
                    'enabled' => true,
                    'nodes' => ['tcp://127.0.0.1:26379'],
                    'master_name' => '',
                ],
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('sentinel');
    }

    #[TestWith(['redis', 'tcp'])]
    #[TestWith(['REDISS', 'tls'])]
    #[TestWith(['ValkeyS', 'tls'])]
    public function testConnectionConfigParsesUrl(string $scheme, string $transport): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'url' => "{$scheme}://myuser:secret@redis.example.com:6380/3",
                'options' => [],
            ],
        ]]]);

        $connectionConfig = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame($transport, $connectionConfig['scheme']);
        $this->assertSame('redis.example.com', $connectionConfig['host']);
        $this->assertSame(6380, $connectionConfig['port']);
        $this->assertSame('myuser', $connectionConfig['username']);
        $this->assertSame('secret', $connectionConfig['password']);
        $this->assertSame(3, $connectionConfig['database']);
    }

    #[TestWith(['127.0.0.1', 'tls', '127.0.0.1', 'tls'])]
    #[TestWith(['tls://127.0.0.1', 'tls', '127.0.0.1', 'tls'])]
    #[TestWith(['TLS://127.0.0.1', 'tls', '127.0.0.1', 'tls'])]
    #[TestWith(['tls://[::1]', null, '[::1]', 'tls'])]
    #[TestWith(['::1', null, '[::1]', null])]
    public function testStandaloneTransportIsResolvedBeforeConnecting(string $host, ?string $scheme, string $expectedHost, ?string $expectedScheme): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => ['host' => $host, 'port' => '06379', 'scheme' => $scheme],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame($expectedScheme, $connection['scheme']);
        $this->assertSame($expectedHost, $connection['host']);
        $this->assertSame(6379, $connection['port']);
    }

    public function testRedisUrlDecodesCredentialsOnceAndKeepsRawQueryOptions(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'url' => 'rediss://:a%2540b%40%3F@[::1]:06380/%32?events=false&options[prefix]=one%2523#?database=5',
                'username' => 'fallback',
                'port' => null,
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame('', $connection['username']);
        $this->assertSame('a%40b@?', $connection['password']);
        $this->assertSame('[::1]', $connection['host']);
        $this->assertSame(6380, $connection['port']);
        $this->assertSame(2, $connection['database']);
        $this->assertFalse($connection['events']);
        $this->assertSame('one%23', $connection['options']['prefix']);
    }

    #[TestWith(['host', 'other'])]
    #[TestWith(['port', 6381])]
    #[TestWith(['scheme', 'tcp'])]
    #[TestWith(['cluster', ['enabled' => true, 'seeds' => ['other:6380']]])]
    #[TestWith(['sentinel', ['enabled' => true, 'nodes' => ['discovery:26379'], 'master_name' => 'other']])]
    public function testInheritedUrlCannotMoveCredentialsToAnotherEndpoint(string $field, string|int|array $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('database.redis.jobs.url');
        RedisConfig::parseConnection('jobs', ['jobs' => [
            'base' => ['url' => 'rediss://user:secret@host:6380/0'],
            $field => $value,
        ]]);
    }

    public function testSentinelTuningKeepsTheInheritedDiscoveryTarget(): void
    {
        $connection = RedisConfig::parseConnection('jobs', ['jobs' => [
            'base' => ['url' => 'rediss://host?sentinel[enabled]=true&sentinel[nodes][]=discovery:26379&sentinel[master_name]=jobs'],
            'sentinel' => ['timeout' => 2.5, 'password' => 'local'],
        ]]);

        $this->assertSame(['discovery:26379'], $connection['sentinel']['nodes']);
        $this->assertSame('jobs', $connection['sentinel']['master_name']);
        $this->assertSame(2.5, $connection['sentinel']['timeout']);
        $this->assertSame('local', $connection['sentinel']['password']);
    }

    public function testChildUrlReplacesAllInheritedUrlSettingsAndKeepsDiscreteDefaults(): void
    {
        $connection = RedisConfig::parseConnection('jobs', ['jobs' => [
            'base' => [
                'url' => 'rediss://user:secret@host:6380/0?options[prefix]=prod:',
                'port' => 6379,
            ],
            'database' => 2,
            'url' => 'redis://other/3',
        ]]);

        $this->assertSame('other', $connection['host']);
        $this->assertSame('tcp', $connection['scheme']);
        $this->assertSame('3', $connection['database']);
        $this->assertSame(6379, $connection['port']);
        $this->assertArrayNotHasKey('password', $connection);
        $this->assertArrayNotHasKey('options', $connection);
    }

    public function testUrlReplacesRecordMembersWithoutDroppingUnrelatedSettings(): void
    {
        $connection = RedisConfig::parseConnection('jobs', ['jobs' => [
            'url' => 'rediss://host?options[read_timeout]=2.5&pool[max_connections]=8&cluster[seeds][]=new:6379&context[verify_peer]=true',
            'cluster' => ['enabled' => true, 'seeds' => ['old:6379', 'other:6379']],
            'options' => ['prefix' => 'jobs:'],
            'pool' => ['wait_timeout' => 3.0],
            'context' => ['verify_peer' => false, 'cafile' => 'private.pem'],
        ]]);

        $this->assertSame(['prefix' => 'jobs:', 'read_timeout' => 2.5], $connection['options']);
        $this->assertSame(['wait_timeout' => 3.0, 'max_connections' => 8], $connection['pool']);
        $this->assertSame(['enabled' => true, 'seeds' => ['new:6379']], $connection['cluster']);
        $this->assertSame(['verify_peer' => true, 'cafile' => 'private.pem'], $connection['context']);
    }

    #[TestWith(['0'])]
    #[TestWith(['false'])]
    #[TestWith(['null'])]
    public function testUrlKeepsLiteralRedisPrefixes(string $prefix): void
    {
        $connection = RedisConfig::parseConnection('jobs', [
            'jobs' => ['url' => "redis://host?options[prefix]={$prefix}"],
        ]);

        $this->assertSame($prefix, $connection['options']['prefix']);
    }

    public function testMalformedRedisUrlDoesNotExposeCredentials(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => ['url' => 'redis://:private value@host:6379'],
        ]]]);

        try {
            (new RedisConfig($config))->connectionConfig('default');
            $this->fail('Expected an invalid credential to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Percent-encode', $exception->getMessage());
            $this->assertStringNotContainsString('private', $exception->getMessage());
        }
    }

    #[TestWith([['url' => 'https://example.test:6379'], 'redis, rediss, valkey, valkeys, tcp or tls'])]
    #[TestWith([['url' => 'redis://host?cluster[enabled]=off'], 'cluster.enabled'])]
    #[TestWith([['sentinel' => ['enabled' => 'no']], 'sentinel.enabled'])]
    #[TestWith([['events' => null], 'events'])]
    #[TestWith([['url' => 'redis://host:6379x/1'], 'malformed'])]
    #[TestWith([['url' => 'redis://host:/1'], 'malformed'])]
    #[TestWith([['url' => 'redis://host:65536'], 'port'])]
    #[TestWith([['url' => 'redis://host?port=null'], 'port'])]
    #[TestWith([['url' => 'redis://host?port=+6380'], 'port'])]
    #[TestWith([['url' => 'redis://host?database=-0'], 'database'])]
    #[TestWith([['url' => 'redis://host?2=cache'], 'named Redis URL parameters'])]
    #[TestWith([['url' => 'redis://host/1/../2'], 'database'])]
    #[TestWith([['host' => null], 'host must be a non-empty string'])]
    #[TestWith([['host' => ''], 'host must be a non-empty string'])]
    #[TestWith([['host' => 'tcp://127.0.0.1', 'scheme' => 'tls'], 'match the configured scheme'])]
    #[TestWith([['host' => 'udp://localhost'], 'tcp or tls'])]
    #[TestWith([['host' => 'localhost:6379'], 'port and credentials separately'])]
    #[TestWith([['cluster' => ['enabled' => true, 'seeds' => ['host:6379x']]], 'cluster seed 1'])]
    #[TestWith([['cluster' => ['enabled' => true, 'seeds' => ['host:0']]], 'cluster seed 1'])]
    #[TestWith([['port' => '6_379'], 'port'])]
    #[TestWith([['port' => 0], 'port'])]
    #[TestWith([['port' => 6379.0], 'port'])]
    #[TestWith([['port' => null], 'port'])]
    #[TestWith([['host' => '/tmp/redis.sock', 'port' => 6379], 'port'])]
    #[TestWith([['host' => '/tmp/redis.sock', 'port' => 0, 'scheme' => 'tls'], 'scheme'])]
    #[TestWith([['url' => 'redis:a23'], 'scheme and host'])]
    #[TestWith([['url' => 'redis://null/2'], 'scheme and host'])]
    #[TestWith([['url' => '0'], 'scheme and host'])]
    #[TestWith([['url' => 'rediss://localhost?driver=tcp'], 'driver'])]
    #[TestWith([['url' => 'rediss://localhost?driver=null'], 'driver'])]
    #[TestWith([['url' => 'rediss://localhost?scheme=null'], 'scheme'])]
    #[TestWith([['driver' => null], 'driver'])]
    #[TestWith([['url' => 'redis://localhost/cache?database=2'], 'path or query'])]
    #[TestWith([['url' => 'redis://localhost/cache'], 'database'])]
    #[TestWith([['url' => 'redis://localhost/2oops'], 'database'])]
    #[TestWith([['url' => 'redis://localhost?database=2.5'], 'database'])]
    #[TestWith([['url' => 'redis://localhost?database[]=1'], 'database'])]
    #[TestWith([['database' => PHP_INT_MAX . '0'], 'database'])]
    #[TestWith([['database' => null], 'database'])]
    #[TestWith([['database' => false], 'database'])]
    #[TestWith([['database' => ''], 'database'])]
    #[TestWith([[
        'database' => -1,
        'sentinel' => ['enabled' => true, 'nodes' => ['localhost:26379'], 'master_name' => 'master'],
    ], 'database'])]
    #[TestWith([[
        'database' => 1,
        'cluster' => ['enabled' => true, 'seeds' => ['localhost:7000']],
    ], 'Cluster only supports database 0'])]
    public function testInvalidSettingsCannotRedirectTheConnection(array $settings, string $message): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => $settings + ['host' => 'fallback', 'port' => 6379],
        ]]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        (new RedisConfig($config))->connectionConfig('default');
    }

    #[TestWith(['redis://urlhost:6380/2'])]
    #[TestWith(['redis://urlhost:6380/?database=2'])]
    public function testConnectionConfigUrlOverridesExplicitValues(string $url): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'url' => $url,
                'host' => 'confighost',
                'port' => 6379,
                'database' => 0,
                'options' => [],
            ],
        ]]]);

        $connectionConfig = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame('urlhost', $connectionConfig['host']);
        $this->assertSame(6380, $connectionConfig['port']);
        $this->assertSame(2, $connectionConfig['database']);
    }

    public function testConnectionConfigWithoutUrlPreservesExplicitValues(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'database' => 0,
                'options' => [],
            ],
        ]]]);

        $connectionConfig = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame('127.0.0.1', $connectionConfig['host']);
        $this->assertSame(6379, $connectionConfig['port']);
        $this->assertSame(0, $connectionConfig['database']);
    }

    #[TestWith(['4', 4])]
    #[TestWith(['004', 4])]
    #[TestWith(['0', 0])]
    public function testConnectionConfigNormalizesExplicitStringDatabase(string $database, int $expected): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'database' => $database,
                'options' => [],
            ],
        ]]]);

        $connectionConfig = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame($expected, $connectionConfig['database']);
    }

    public function testConnectionConfigAcceptsUrlOnlyConnection(): void
    {
        $config = new Repository(['database' => ['redis' => [
            'options' => [],
            'default' => [
                'url' => 'redis://127.0.0.1:6379/0',
                'options' => [],
            ],
        ]]]);

        $connection = (new RedisConfig($config))->connectionConfig('default');

        $this->assertSame('127.0.0.1', $connection['host']);
        $this->assertSame(0, $connection['database']);
    }

    public function testConnectionConfigThrowsWhenClusterAndSentinelBothEnabled(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The redis connection [mixed] cannot enable both cluster and sentinel.');

        $config = new Repository(['database' => ['redis' => [
            'mixed' => [
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['127.0.0.1:7000'],
                ],
                'sentinel' => [
                    'enabled' => true,
                    'nodes' => ['tcp://127.0.0.1:26379'],
                    'master_name' => 'mymaster',
                ],
            ],
        ]]]);

        (new RedisConfig($config))->connectionConfig('mixed');
    }
}
