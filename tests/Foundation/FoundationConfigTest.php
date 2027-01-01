<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Hypervel\Broadcasting\Broadcasters\LogBroadcaster;
use Hypervel\Broadcasting\Broadcasters\NullBroadcaster;
use Hypervel\Broadcasting\BroadcastManager;
use Hypervel\Bus\DatabaseBatchRepository;
use Hypervel\Cache\Console\CacheTableCommand;
use Hypervel\Cache\DatabaseLock;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Config\Repository;
use Hypervel\ConnectionPool\PoolOptions;
use Hypervel\Container\Container;
use Hypervel\Foundation\Application;
use Hypervel\Redis\BackoffAlgorithm;
use Hypervel\Redis\RedisConfig;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Constant;

use function array_diff;
use function array_intersect;
use function array_keys;
use function bin2hex;
use function dirname;
use function random_bytes;
use function sys_get_temp_dir;

class FoundationConfigTest extends TestCase
{
    public function testInvalidDebugSettingNamesTheEnvironmentVariable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('APP_DEBUG');

        $this->appConfigWithEnvironment('APP_DEBUG', 'disabled');
    }

    public function testAppConfigReadsForceHttpsFromForceHttpsEnvironmentVariable(): void
    {
        $config = $this->appConfigWithEnvironment('FORCE_HTTPS', 'true');

        $this->assertTrue($config['force_https']);
    }

    public function testAppConfigReadsStdoutLogFormatFromStdoutLogFormatEnvironmentVariable(): void
    {
        $config = $this->appConfigWithEnvironment('STDOUT_LOG_FORMAT', 'json');

        $this->assertSame('json', $config['stdout_log']['format']);
    }

    public function testAppConfigTreatsNullPreviousKeysAsAnEmptyList(): void
    {
        $config = $this->appConfigWithEnvironment('APP_PREVIOUS_KEYS', '(null)');

        $this->assertSame([], $config['previous_keys']);
    }

    public function testLoggingConfigReadsDailyRetentionAsAnInteger(): void
    {
        $config = $this->withEnvironmentValue('LOG_DAILY_DAYS', '30', function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/logging.php';
        });

        $this->assertSame(30, $config['channels']['daily']['max_files']);
    }

    public function testLoggingConfigNormalizesNullablePapertrailPort(): void
    {
        $config = $this->withEnvironmentValue('PAPERTRAIL_PORT', '514', function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/logging.php';
        });

        $this->assertSame(514, $config['channels']['papertrail']['handler_with']['port']);

        $config = $this->withEnvironmentValue('PAPERTRAIL_PORT', null, function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/logging.php';
        });

        $this->assertNull($config['channels']['papertrail']['handler_with']['port']);
    }

    public function testCacheConfigReadsTheCoordinationStoreEnvironmentVariable(): void
    {
        $config = $this->withEnvironmentValue(
            'CACHE_COORDINATION_STORE',
            'signals',
            fn (): array => $this->cacheConfig(),
        );

        $this->assertSame('signals', $config['coordination_store']);
    }

    public function testCoordinationUsesADistinctPrefixAndDefaultsToDatabaseIndependently(): void
    {
        $config = $this->withEnvironmentValues([
            'CACHE_COORDINATION_STORE' => null,
            'CACHE_STORE' => 'redis',
            'CACHE_PREFIX' => 'shop_',
        ], fn (): array => $this->cacheConfig());

        $this->assertSame('database-coordination', $config['coordination_store']);
        foreach (['redis-coordination', 'database-coordination'] as $name) {
            $this->assertSame('_coordination:shop_', $config['stores'][$name]['prefix']);
        }
    }

    public function testDatabaseCacheDefaultsMatchTheGeneratedTablesAndLockSettings(): void
    {
        $config = $this->withEnvironmentValues([
            'DB_CACHE_TABLE' => null,
            'DB_CACHE_LOCK_TABLE' => null,
        ], fn (): array => $this->cacheConfig());

        $this->assertSame(CacheTableCommand::TABLE, $config['stores']['database']['table']);
        $this->assertSame(DatabaseStore::DEFAULT_LOCK_TABLE, $config['stores']['database']['lock_table']);
        $this->assertSame(DatabaseLock::DEFAULT_LOTTERY, $config['stores']['database']['lock_lottery']);
        $this->assertSame(DatabaseLock::DEFAULT_TIMEOUT_SECONDS, $config['stores']['database']['lock_timeout']);
    }

    public function testCacheEventsAreEnabledByDefault(): void
    {
        $this->assertNotNull($this->app->make('cache')->store('array')->getEventDispatcher());
    }

    public function testQueueConfigDeclaresConnectionPolicyAndOmitsAdvancedDefaults(): void
    {
        $config = $this->withEnvironmentValue(
            'BEANSTALKD_QUEUE_PORT',
            '11400',
            fn (): array => $this->withEnvironmentValue(
                'AWS_SESSION_TOKEN',
                'session-token',
                fn (): array => $this->queueConfig(),
            ),
        );
        $connections = $config['connections'];

        $this->assertSame(DatabaseBatchRepository::DEFAULT_RESULTS_TABLE, $config['batching']['results_table']);
        $this->assertFalse($connections['sync']['after_commit']);
        $this->assertFalse($connections['database']['after_commit']);

        foreach (['background', 'deferred', 'beanstalkd', 'sqs', 'redis', 'failover'] as $connection) {
            $this->assertTrue($connections[$connection]['after_commit']);
        }

        $this->assertSame(11400, $connections['beanstalkd']['port']);
        $this->assertArrayNotHasKey('timeout', $connections['beanstalkd']);
        $this->assertSame('session-token', $connections['sqs']['token']);
        $this->assertArrayNotHasKey('credentials', $connections['sqs']);
        $this->assertArrayNotHasKey('version', $connections['sqs']);
        $this->assertArrayNotHasKey('http', $connections['sqs']);
        $this->assertArrayNotHasKey('migration_batch_size', $connections['redis']);
        $this->assertSame(['database', 'deferred'], $connections['failover']['connections']);
    }

    public function testQueueConfigNormalizesOverflowFlags(): void
    {
        $config = $this->withEnvironmentValues([
            'SQS_OVERFLOW_ENABLED' => '1',
            'SQS_OVERFLOW_FLUSH_ON_CLEAR' => '0',
        ], fn (): array => $this->queueConfig());

        $this->assertTrue($config['connections']['sqs']['overflow']['enabled']);
        $this->assertFalse($config['connections']['sqs']['overflow']['flush_on_clear']);
    }

    public function testShippedRedisConnectionsExposeCanonicalSettingsAndUseOptionalDefaults(): void
    {
        $visibleMembers = [
            'url',
            'host',
            'username',
            'password',
            'port',
            'database',
            'pool',
        ];
        $omittedMembers = [
            'max_retries',
            'backoff_algorithm',
            'backoff_base',
            'backoff_cap',
            'scheme',
            'name',
            'timeout',
            'retry_interval',
            'read_timeout',
            'context',
            'prefix',
            'events',
        ];
        $visiblePoolMembers = [
            'min_retained_connections',
            'max_connections',
            'connect_timeout',
            'wait_timeout',
            'heartbeat_interval',
            'heartbeat_timeout',
            'idle_check_interval',
            'max_idle_time',
            'max_lifetime',
        ];
        $redisConfig = $this->app->make(RedisConfig::class);
        $sharedPrefix = config()->string('database.redis.options.prefix');

        foreach (['default', 'cache', 'session', 'queue', 'reverb'] as $name) {
            $connection = config()->array("database.redis.{$name}");
            $base = $connection['base'] ?? $connection;

            $this->assertSame([], array_diff($visibleMembers, array_keys($base)));
            $this->assertSame([], array_diff($visiblePoolMembers, array_keys($base['pool'])));
            $this->assertSame([], array_intersect($omittedMembers, array_keys($connection)));

            $effectiveConnection = $redisConfig->connectionConfig($name);

            $this->assertNull($effectiveConnection['name']);
            $this->assertNull($effectiveConnection['timeout']);
            $this->assertArrayNotHasKey('prefix', $effectiveConnection);
            $this->assertFalse($effectiveConnection['events']);
            $this->assertSame(
                $sharedPrefix,
                $effectiveConnection['options']['prefix'],
            );
        }
    }

    public function testRedisChildrenOverrideSharedUrlSettingsWithoutChangingItsEndpoint(): void
    {
        $database = $this->withEnvironmentValues([
            'REDIS_URL' => 'rediss://user:secret@primary:6380/1?options[prefix]=prod:&pool[max_connections]=12',
            'REDIS_CACHE_DB' => '0',
            'REDIS_CACHE_PASSWORD' => 'local',
            'REDIS_CACHE_MAX_RETRIES' => '2',
            'REDIS_SESSION_DB' => '2',
            'REDIS_QUEUE_DB' => '3',
            'REDIS_REVERB_DB' => '4',
            'REDIS_REVERB_MAX_CONNECTIONS' => '8',
        ], fn () => require dirname(__DIR__, 2) . '/src/foundation/config/database.php');

        $redis = new RedisConfig(new Repository(['database' => $database]));
        foreach (['cache' => 0, 'session' => 2, 'queue' => 3, 'reverb' => 4] as $name => $index) {
            $connection = $redis->connectionConfig($name);
            $this->assertSame($index, $connection['database']);
            $this->assertSame('primary', $connection['host']);
            $this->assertSame(6380, $connection['port']);
            $this->assertSame('tls', $connection['scheme']);
            $this->assertSame('prod:', $connection['options']['prefix']);
            $this->assertSame($name === 'reverb' ? 8 : 12, $connection['pool']['max_connections']);
        }
        $cache = $redis->connectionConfig('cache');
        $this->assertSame('local', $cache['password']);
        $this->assertSame(2, $cache['options']['max_retries']);
    }

    #[TestWith(['DB', 'database', '2oops', '004', 4])]
    #[TestWith(['PORT', 'port', '638O', '06380', 6380])]
    public function testRedisOverrideWorksWhileAnInvalidDefaultIsRejected(
        string $suffix,
        string $setting,
        string $invalid,
        string $override,
        int $expected,
    ): void {
        $database = $this->withEnvironmentValues([
            'REDIS_URL' => null,
            'REDIS_CACHE_URL' => null,
            "REDIS_{$suffix}" => $invalid,
            "REDIS_CACHE_{$suffix}" => $override,
        ], fn () => require dirname(__DIR__, 2) . '/src/foundation/config/database.php');

        $redis = new RedisConfig(new Repository(['database' => $database]));
        $this->assertSame($expected, $redis->connectionConfig('cache')[$setting]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains("connection [default] {$setting}");

        $redis->connectionConfig('default');
    }

    public function testLocalRetriesPreserveZeroAndRejectInvalidOverrides(): void
    {
        $database = $this->withEnvironmentValues([
            'REDIS_MAX_RETRIES' => '5',
            'REDIS_CACHE_MAX_RETRIES' => '0',
            'REDIS_SESSION_MAX_RETRIES' => 'invalid',
            'REDIS_QUEUE_MAX_RETRIES' => null,
            'REDIS_QUEUE_BACKOFF_ALGORITHM' => 'full_jitter',
        ], fn () => require dirname(__DIR__, 2) . '/src/foundation/config/database.php');
        $redis = new RedisConfig(new Repository(['database' => $database]));

        $this->assertSame(0, $redis->connectionConfig('cache')['options']['max_retries']);
        $queue = $redis->connectionConfig('queue')['options'];
        $this->assertSame(5, $queue['max_retries']);
        $this->assertSame(BackoffAlgorithm::FullJitter, $queue['backoff_algorithm']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_retries');
        $redis->connectionConfig('session');
    }

    public function testRedisOmissionDefaultsMatchShippedDefaults(): void
    {
        $databaseConfig = $this->withEnvironmentValues([
            'REDIS_MAX_RETRIES' => null,
            'REDIS_BACKOFF_ALGORITHM' => null,
            'REDIS_BACKOFF_BASE' => null,
            'REDIS_BACKOFF_CAP' => null,
            'REDIS_MIN_RETAINED_CONNECTIONS' => null,
            'REDIS_MAX_CONNECTIONS' => null,
            'REDIS_HEARTBEAT_INTERVAL' => null,
            'REDIS_HEARTBEAT_TIMEOUT' => null,
            'REDIS_MAX_IDLE_TIME' => null,
            'REDIS_MAX_LIFETIME' => null,
        ], function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/database.php';
        });
        $shippedConnection = $databaseConfig['redis']['default'];
        $effectiveConnection = (new RedisConfig(new Repository([
            'database' => [
                'redis' => [
                    'options' => [],
                    'custom' => [
                        'host' => 'localhost',
                        'port' => 6379,
                    ],
                ],
            ],
        ])))->connectionConfig('custom');

        $shippedOptions = $databaseConfig['redis']['options'];
        $this->assertSame($shippedOptions['backoff_algorithm'], $effectiveConnection['options']['backoff_algorithm']->value);
        foreach (['max_retries', 'backoff_base', 'backoff_cap'] as $option) {
            $this->assertSame($shippedOptions[$option], $effectiveConnection['options'][$option]);
        }

        $pool = PoolOptions::fromArray([]);
        $shippedPool = $shippedConnection['pool'];

        $this->assertSame($shippedPool['min_retained_connections'], $pool->minRetainedConnections);
        $this->assertSame($shippedPool['max_connections'], $pool->maxConnections);
        $this->assertSame($shippedPool['connect_timeout'], $pool->connectTimeout);
        $this->assertSame($shippedPool['wait_timeout'], $pool->waitTimeout);
        $this->assertSame($shippedPool['heartbeat_interval'], $pool->heartbeatInterval);
        $this->assertSame($shippedPool['heartbeat_timeout'], $pool->heartbeatTimeout);
        $this->assertSame($shippedPool['idle_check_interval'], $pool->idleCheckInterval);
        $this->assertSame($shippedPool['max_idle_time'], $pool->maxIdleTime);
        $this->assertSame($shippedPool['max_lifetime'], $pool->maxLifetime);
    }

    #[DataProvider('nullablePoolDurations')]
    public function testDatabasePoolDurationsPreserveNullAndNormalizeNumbers(?string $value, ?float $expected): void
    {
        $environment = [];

        foreach (['DB', 'DB_POOLED'] as $prefix) {
            foreach (['HEARTBEAT_INTERVAL', 'MAX_IDLE_TIME', 'MAX_LIFETIME'] as $option) {
                $environment["{$prefix}_{$option}"] = $value;
            }
        }

        $config = $this->withEnvironmentValues($environment, function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/database.php';
        });

        foreach (['mysql', 'mariadb', 'pgsql', 'pgsql-pooled'] as $name) {
            $options = PoolOptions::fromArray($config['connections'][$name]['pool']);

            $this->assertSame($expected, $options->heartbeatInterval);
            $this->assertSame($value === null ? 60.0 : $expected, $options->maxIdleTime);
            $this->assertSame($expected, $options->maxLifetime);
            $this->assertNull($options->idleCheckInterval);
        }
    }

    /**
     * Supply omitted, disabled and enabled environment durations.
     */
    public static function nullablePoolDurations(): array
    {
        return [
            'omitted' => [null, null],
            'null' => ['null', null],
            'parenthesized null' => ['(null)', null],
            'positive' => ['12.5', 12.5],
        ];
    }

    #[DataProvider('inheritedPoolDurations')]
    public function testRedisPoolDurationsPreserveInheritanceAndExplicitNull(
        ?string $inherited,
        ?string $override,
        ?float $expected,
    ): void {
        $environment = [];

        foreach (['HEARTBEAT_INTERVAL', 'MAX_IDLE_TIME', 'MAX_LIFETIME'] as $option) {
            $environment["REDIS_{$option}"] = $inherited;

            foreach (['CACHE', 'SESSION', 'QUEUE', 'REVERB'] as $prefix) {
                $environment["REDIS_{$prefix}_{$option}"] = $override;
            }
        }

        $config = $this->withEnvironmentValues($environment, function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/database.php';
        });

        $redis = new RedisConfig(new Repository(['database' => $config]));
        foreach (['cache', 'session', 'queue', 'reverb'] as $name) {
            $options = PoolOptions::fromArray($redis->connectionConfig($name)['pool']);

            $this->assertSame($expected, $options->heartbeatInterval);
            $this->assertSame($inherited === null && $override === null ? 60.0 : $expected, $options->maxIdleTime);
            $this->assertSame($expected, $options->maxLifetime);
            $this->assertNull($options->idleCheckInterval);
        }
    }

    /**
     * Supply inherited durations and connection-specific overrides.
     */
    public static function inheritedPoolDurations(): array
    {
        return [
            'omitted' => [null, null, null],
            'inherited positive' => ['12.5', null, 12.5],
            'explicit null' => ['12.5', 'null', null],
            'explicit parenthesized null' => ['12.5', '(null)', null],
            'inherited null' => ['null', null, null],
            'positive override' => ['12.5', '25.5', 25.5],
            'positive override of null' => ['(null)', '25.5', 25.5],
        ];
    }

    public function testShippedFilesystemDisksUseSafeVisibilityDefaultsAndDeclareFailurePolicy(): void
    {
        $disks = $this->filesystemConfig()['disks'];

        $this->assertSame('private', $disks['local']['visibility']);
        $this->assertSame('public', $disks['public']['visibility']);
        $this->assertArrayNotHasKey('visibility', $disks['s3']);
        $this->assertArrayNotHasKey('visibility', $disks['gcs']);

        foreach (['local', 'public', 's3', 'gcs'] as $name) {
            $this->assertFalse($disks[$name]['throw']);
            $this->assertFalse($disks[$name]['report']);
        }
    }

    #[DataProvider('publicDiskUrlProvider')]
    public function testPublicDiskUrlsNormalizeTheApplicationUrl(?string $appUrl, string $expectedUrl): void
    {
        $config = $this->withEnvironmentValue(
            'APP_URL',
            $appUrl,
            fn (): array => $this->filesystemConfig(),
        );
        $disk = $this->app->make('filesystem')->build($config['disks']['public']);

        $this->assertSame($expectedUrl, $disk->url('avatar.png'));
    }

    /**
     * Provide application URLs and their public file URLs.
     */
    public static function publicDiskUrlProvider(): array
    {
        return [
            'without trailing slash' => ['https://example.test', 'https://example.test/storage/avatar.png'],
            'subpath with trailing slash' => ['https://example.test/app/', 'https://example.test/app/storage/avatar.png'],
            'absent application URL' => [null, '/storage/avatar.png'],
        ];
    }

    public function testS3RootReadsTheAwsRootEnvironmentVariable(): void
    {
        $config = $this->withEnvironmentValue(
            'AWS_ROOT',
            'application-files',
            fn (): array => $this->filesystemConfig(),
        );

        $this->assertSame('application-files', $config['disks']['s3']['root']);
    }

    public function testFilesystemConfigNormalizesPathStyleEndpointFlag(): void
    {
        $config = $this->withEnvironmentValue(
            'AWS_USE_PATH_STYLE_ENDPOINT',
            '1',
            fn (): array => $this->filesystemConfig(),
        );

        $this->assertTrue($config['disks']['s3']['use_path_style_endpoint']);
    }

    public function testDatabaseConfigNormalizesConnectionPortsAndForeignKeyFlag(): void
    {
        $config = $this->withEnvironmentValues([
            'DB_FOREIGN_KEYS' => '0',
            'DB_PORT' => '15432',
            'DB_POOLED_PORT' => '16432',
        ], function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/database.php';
        });

        $this->assertFalse($config['connections']['sqlite']['foreign_key_constraints']);
        $this->assertSame(15432, $config['connections']['mysql']['port']);
        $this->assertSame(15432, $config['connections']['mariadb']['port']);
        $this->assertSame(15432, $config['connections']['pgsql']['port']);
        $this->assertSame(16432, $config['connections']['pgsql-pooled']['port']);
    }

    public function testDatabaseUrlCanOverrideAnInvalidEnvironmentPortButACastCannotTruncateIt(): void
    {
        $config = $this->withEnvironmentValues([
            'DB_URL' => null,
            'DB_PORT' => '3306x',
            'DB_POOLED_PORT' => '',
            'DB_POOLED_URL' => 'postgres://pooler:6432/orders',
        ], fn () => require dirname(__DIR__, 2) . '/src/foundation/config/database.php');

        $factory = $this->app->make('db.factory');
        $this->assertSame(6432, $factory->endpoints($config['connections']['pgsql-pooled'])['write'][0]['port']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[mysql] requires a valid [port]');
        $factory->make($config['connections']['mysql'], 'mysql');
    }

    public function testPooledPostgresDoesNotInheritTheDirectUrlOrPort(): void
    {
        $config = $this->withEnvironmentValues([
            'DB_URL' => 'postgres://direct:5432/app',
            'DB_PORT' => '15432',
            'DB_POOLED_URL' => null,
            'DB_POOLED_PORT' => null,
            'DB_POOLED_HOST' => 'pooler',
        ], fn () => require dirname(__DIR__, 2) . '/src/foundation/config/database.php');

        $pooled = $config['connections']['pgsql-pooled'];
        $this->assertNull($pooled['url']);
        $this->assertSame('pooler', $pooled['host']);
        $this->assertSame(6432, $pooled['port']);
        $this->assertSame('pgsql', $pooled['migrations_connection']);
    }

    #[TestWith([null])]
    #[TestWith([''])]
    public function testPooledPostgresRequiresAnEndpointWhenUsed(?string $host): void
    {
        $config = $this->withEnvironmentValues([
            'DB_HOST' => null,
            'DB_POOLED_HOST' => $host,
            'DB_POOLED_URL' => null,
        ], fn () => require dirname(__DIR__, 2) . '/src/foundation/config/database.php');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[pgsql-pooled] requires a host');
        $this->app->make('db.factory')->make($config['connections']['pgsql-pooled'], 'pgsql-pooled');
    }

    public function testHashingConfigNormalizesAlgorithmOptions(): void
    {
        $config = $this->withEnvironmentValues([
            'BCRYPT_ROUNDS' => '13',
            'BCRYPT_LIMIT' => '72',
            'HASH_VERIFY' => '0',
            'ARGON_MEMORY' => '32768',
            'ARGON_THREADS' => '2',
            'ARGON_TIME' => '3',
        ], function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/hashing.php';
        });

        $this->assertSame(13, $config['bcrypt']['rounds']);
        $this->assertSame(72, $config['bcrypt']['limit']);
        $this->assertFalse($config['bcrypt']['verify']);
        $this->assertSame(32768, $config['argon']['memory']);
        $this->assertSame(2, $config['argon']['threads']);
        $this->assertSame(3, $config['argon']['time']);
        $this->assertFalse($config['argon']['verify']);

        $config = $this->withEnvironmentValue('BCRYPT_LIMIT', null, function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/hashing.php';
        });

        $this->assertNull($config['bcrypt']['limit']);
    }

    public function testMailConfigNormalizesSmtpPort(): void
    {
        $config = $this->withEnvironmentValue('MAIL_PORT', '1025', function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/mail.php';
        });

        $this->assertSame(1025, $config['mailers']['smtp']['port']);
    }

    public function testServerConfigUsesSafeTaskDefaults(): void
    {
        $config = $this->serverConfig();

        $this->assertFalse($config['settings'][Constant::OPTION_TASK_ENABLE_COROUTINE]);
        $this->assertSame(0, $config['settings'][Constant::OPTION_TASK_WORKER_NUM]);
        $this->assertFalse($config['settings'][Constant::OPTION_DAEMONIZE]);
    }

    public function testServerConfigReadsHttp2ResetCancellation(): void
    {
        $settings = fn (): array => $this->serverConfig()['settings'];

        $this->assertFalse($this->withEnvironmentValue(
            'SERVER_HTTP2_CANCEL_ON_STREAM_RESET',
            null,
            $settings,
        )[Constant::OPTION_HTTP2_CANCEL_ON_STREAM_RESET]);
        $this->assertTrue($this->withEnvironmentValue(
            'SERVER_HTTP2_CANCEL_ON_STREAM_RESET',
            'true',
            $settings,
        )[Constant::OPTION_HTTP2_CANCEL_ON_STREAM_RESET]);
    }

    public function testServerConfigReadsWorkerCountAsAnInteger(): void
    {
        $config = $this->withEnvironmentValue(
            'SERVER_WORKERS',
            '12',
            fn (): array => $this->serverConfig(),
        );

        $this->assertSame(12, $config['settings'][Constant::OPTION_WORKER_NUM]);
    }

    public function testServerConfigReadsMaxWaitTimeAsAnInteger(): void
    {
        $config = $this->withEnvironmentValue(
            'SERVER_MAX_WAIT_TIME',
            '15',
            fn (): array => $this->serverConfig(),
        );

        $this->assertSame(15, $config['settings'][Constant::OPTION_MAX_WAIT_TIME]);
    }

    public function testReverbBroadcastingConfigUsesTheServerPath(): void
    {
        $config = $this->withEnvironmentValue('REVERB_SERVER_PATH', '/socket', function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/broadcasting.php';
        });

        $this->assertSame('/socket', $config['connections']['reverb']['options']['path']);
    }

    public function testMercureBroadcastingConfigPreservesFractionalMinutes(): void
    {
        $config = $this->withEnvironmentValue('MERCURE_SUBSCRIBE_EXPIRATION', '0.5', function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/broadcasting.php';
        });

        $this->assertSame(0.5, $config['connections']['mercure']['subscribe_expiration']);
    }

    public function testBroadcastingConfigDisablesJsonpAndDoesNotShipSdkPools(): void
    {
        $config = require dirname(__DIR__, 2) . '/src/foundation/config/broadcasting.php';

        $this->assertFalse($config['connections']['reverb']['jsonp']);
        $this->assertFalse($config['connections']['pusher']['jsonp']);
        $this->assertArrayNotHasKey('pool', $config['connections']['pusher']);
        $this->assertArrayNotHasKey('pool', $config['connections']['ably']);
    }

    public function testBroadcastingConfigNormalizesConnectionPorts(): void
    {
        $config = $this->withEnvironmentValues([
            'REVERB_PORT' => '8443',
            'PUSHER_PORT' => '9443',
        ], function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/broadcasting.php';
        });

        $this->assertSame(8443, $config['connections']['reverb']['options']['port']);
        $this->assertSame(9443, $config['connections']['pusher']['options']['port']);
    }

    #[DataProvider('broadcastConnectionEnvironmentValues')]
    public function testBroadcastingConfigNormalizesANullDefaultConnection(?string $value, string $expected, string $broadcaster): void
    {
        $config = $this->withEnvironmentValue('BROADCAST_CONNECTION', $value, function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/broadcasting.php';
        });

        $this->assertSame($expected, $config['default']);

        $this->app->make('config')->set('broadcasting', $config);

        $this->assertInstanceOf($broadcaster, $this->app->make(BroadcastManager::class)->connection());
    }

    /**
     * Supply omitted, null and named default broadcast connections.
     */
    public static function broadcastConnectionEnvironmentValues(): array
    {
        return [
            'omitted' => [null, 'null', NullBroadcaster::class],
            'null' => ['null', 'null', NullBroadcaster::class],
            'named' => ['log', 'log', LogBroadcaster::class],
        ];
    }

    public function testViewCompiledPathFallsBackToStoragePathWhenDirectoryDoesNotExist(): void
    {
        $key = 'VIEW_COMPILED_PATH';
        $originalContainer = Container::getInstance();

        try {
            $this->withEnvironmentValue($key, null, function (): void {
                $app = new Application(dirname(__DIR__, 2));
                $app->useStoragePath(sys_get_temp_dir() . '/hypervel-view-config-' . bin2hex(random_bytes(8)));
                Container::setInstance($app);

                $compiledPath = $app->storagePath('framework/views');

                $this->assertDirectoryDoesNotExist($compiledPath);

                $config = require dirname(__DIR__, 2) . '/src/foundation/config/view.php';

                $this->assertSame($compiledPath, $config['compiled']);
            });
        } finally {
            Container::setInstance($originalContainer);
        }
    }

    public function testViewConfigDefinesCompilerDefaults(): void
    {
        $config = require dirname(__DIR__, 2) . '/src/foundation/config/view.php';

        $this->assertFalse($config['relative_hash']);
        $this->assertTrue($config['cache']);
        $this->assertSame('php', $config['compiled_extension']);
        $this->assertTrue($config['check_cache_timestamps']);
    }

    /**
     * Load the application config with one environment override.
     */
    protected function appConfigWithEnvironment(string $key, string $value): array
    {
        return $this->withEnvironmentValue($key, $value, function (): array {
            return require dirname(__DIR__, 2) . '/src/foundation/config/app.php';
        });
    }

    /**
     * Load the cache configuration.
     */
    protected function cacheConfig(): array
    {
        return require dirname(__DIR__, 2) . '/src/foundation/config/cache.php';
    }

    /**
     * Load the filesystem configuration.
     */
    protected function filesystemConfig(): array
    {
        return require dirname(__DIR__, 2) . '/src/foundation/config/filesystems.php';
    }

    /**
     * Load the queue configuration.
     */
    protected function queueConfig(): array
    {
        return require dirname(__DIR__, 2) . '/src/foundation/config/queue.php';
    }

    /**
     * Load the server configuration.
     */
    protected function serverConfig(): array
    {
        return require dirname(__DIR__, 2) . '/src/foundation/config/server.php';
    }
}
