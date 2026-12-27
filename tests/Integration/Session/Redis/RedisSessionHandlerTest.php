<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Session\Redis;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Redis\RedisConnection;
use Hypervel\Session\EncryptedStore;
use Hypervel\Session\RedisSessionHandler;
use Hypervel\Session\SessionManager;
use Hypervel\Testbench\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis as PhpRedis;

use function ceil;
use function defined;
use function hrtime;
use function json_decode;
use function serialize;

class RedisSessionHandlerTest extends TestCase
{
    use InteractsWithRedis;

    private const string SESSION_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'database.redis.default.options.prefix' => 'session-test:',
            'database.redis.session.options.prefix' => 'session-connection:',
        ]);
    }

    #[DataProvider('plainPayloadProvider')]
    public function testPlainSessionsRoundTripAsRawStrings(string $payload): void
    {
        $handler = $this->handler();
        $redis = $this->redisClientWithoutPrefix();

        $this->assertTrue($handler->write(self::SESSION_ID, $payload));
        $this->assertSame($payload, $handler->read(self::SESSION_ID));
        $this->assertSame($payload, $redis->get('session-test:sessions:' . self::SESSION_ID));
        $this->assertTrue($handler->destroy(self::SESSION_ID));
        $this->assertSame('', $handler->read(self::SESSION_ID));
    }

    public static function plainPayloadProvider(): array
    {
        return [
            'json' => ['{"authenticated":true}'],
            'php serialization' => [serialize(['authenticated' => true])],
            'binary-safe bytes' => ["\x01\x02ciphertext\x00payload"],
        ];
    }

    public function testARejectedSessionWriteCannotRunWhenTheOuterTransactionCommits(): void
    {
        $handler = $this->handler();
        $redis = $this->app->make(RedisFactory::class)->connection('default');
        $redis->transaction(function () use ($handler): void {
            try {
                $handler->write(self::SESSION_ID, 'queued');
                $this->fail('Expected the session write to be rejected.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immediate Redis reply', $exception->getMessage());
            }
        });

        $this->assertFalse($handler->validateId(self::SESSION_ID));
    }

    #[DataProvider('redisEncodingProvider')]
    public function testSerializerAndCompressionOptionsDoNotChangeAnySessionOperationAndAreRestoredAfterFailure(
        bool $withCompression,
    ): void {
        if ($withCompression && ! defined('Redis::COMPRESSION_LZF')) {
            $this->markTestSkipped('Redis extension is not configured to support lzf compression.');
        }

        $connectionName = $withCompression ? 'session_encoded_lzf' : 'session_encoded_serializer';
        $physicalPrefix = $withCompression ? 'session-encoded-lzf:' : 'session-encoded-serializer:';
        $connectionOptions = [
            'prefix' => $physicalPrefix,
            'serializer' => PhpRedis::SERIALIZER_PHP,
        ];

        if ($withCompression) {
            $connectionOptions['compression'] = PhpRedis::COMPRESSION_LZF;
        }

        $connectionName = $this->createRedisConnectionWithOptions(
            $connectionName,
            $connectionOptions,
            maxConnections: 1,
        );
        $handler = $this->handler($connectionName);
        $redis = $this->redisClientWithoutPrefix();

        $this->assertTrue($handler->write(self::SESSION_ID, 'payload'));
        $this->assertSame(
            'payload',
            $redis->get($physicalPrefix . 'sessions:' . self::SESSION_ID),
        );
        $this->assertSame('payload', $handler->read(self::SESSION_ID));

        // Redis rejects SETEX with a zero lifetime.
        $invalid = new RedisSessionHandler($this->app->make(RedisFactory::class), $connectionName, 'sessions:', 0);
        $this->assertFalse($invalid->write(self::SESSION_ID, 'changed'));
        $this->assertSame('payload', $redis->get($physicalPrefix . 'sessions:' . self::SESSION_ID));

        $options = $this->app->make(RedisFactory::class)
            ->connection($connectionName)
            ->withConnection(static fn (RedisConnection $connection): array => [
                $connection->getOption(PhpRedis::OPT_SERIALIZER),
                $connection->getOption(PhpRedis::OPT_COMPRESSION),
            ], transform: false);

        $this->assertSame(PhpRedis::SERIALIZER_PHP, $options[0]);
        $this->assertSame(
            $withCompression ? PhpRedis::COMPRESSION_LZF : PhpRedis::COMPRESSION_NONE,
            $options[1],
        );
        $this->assertTrue($handler->destroy(self::SESSION_ID));
        $this->assertSame('', $handler->read(self::SESSION_ID));
    }

    public static function redisEncodingProvider(): array
    {
        return [
            'PHP serializer' => [false],
            'PHP serializer and LZF compression' => [true],
        ];
    }

    public function testSessionManagerUsesTheSessionRedisConnectionByDefault(): void
    {
        $manager = $this->sessionManager(prefix: 'manager-sessions:', lifetime: 7);
        $store = $manager->driver();
        $store->setId(self::SESSION_ID);
        $store->start();
        $store->put('framework', 'hypervel');
        $startedAt = hrtime(true);
        $store->save();

        $this->assertInstanceOf(RedisSessionHandler::class, $store->getHandler());

        $redis = $this->redisClientWithoutPrefix();
        $sessionKey = 'session-connection:manager-sessions:' . self::SESSION_ID;
        $defaultKey = 'session-test:manager-sessions:' . self::SESSION_ID;

        $this->assertSame(1, $redis->exists($sessionKey));
        $this->assertSame(0, $redis->exists($defaultKey));
        $ttl = $redis->pttl($sessionKey);
        $elapsed = (int) ceil((hrtime(true) - $startedAt) / 1_000_000);
        $this->assertGreaterThanOrEqual(420_000 - $elapsed, $ttl);
        $this->assertLessThanOrEqual(420_000, $ttl);

        $freshStore = $this->sessionManager(prefix: 'manager-sessions:', lifetime: 7)->driver();
        $freshStore->setId(self::SESSION_ID);
        $freshStore->start();

        $this->assertSame('hypervel', $freshStore->get('framework'));
    }

    public function testSessionManagerEncryptsRedisSessions(): void
    {
        $store = $this->sessionManager(encrypted: true, prefix: 'encrypted-sessions:')->driver();

        $this->assertInstanceOf(EncryptedStore::class, $store);

        $store->setId(self::SESSION_ID);
        $store->start();
        $store->put('secret_attribute', 'plain-marker');
        $store->save();

        $redis = $this->redisClientWithoutPrefix();
        $payloadKey = 'session-connection:encrypted-sessions:' . self::SESSION_ID;
        $physicalValue = $redis->get($payloadKey);

        $this->assertIsString($physicalValue);
        $this->assertStringNotContainsString('secret_attribute', $physicalValue);
        $this->assertStringNotContainsString('plain-marker', $physicalValue);

        $freshStore = $this->sessionManager(encrypted: true, prefix: 'encrypted-sessions:')->driver();
        $freshStore->setId(self::SESSION_ID);
        $freshStore->start();

        $this->assertSame('plain-marker', $freshStore->get('secret_attribute'));
    }

    public function testStoreInvalidationPersistsAnEmptyReplacementSession(): void
    {
        $store = $this->sessionManager(prefix: 'invalidation-sessions:')->driver();
        $store->setId(self::SESSION_ID);
        $store->start();
        $store->put('authenticated', true);
        $store->save();

        $redis = $this->redisClientWithoutPrefix();
        $oldPayloadKey = 'session-connection:invalidation-sessions:' . self::SESSION_ID;

        $this->assertSame(1, $redis->exists($oldPayloadKey));
        $this->assertTrue($store->invalidate());

        $replacementId = $store->getId();
        $replacementPayloadKey = 'session-connection:invalidation-sessions:' . $replacementId;
        $store->save();

        $this->assertNotSame(self::SESSION_ID, $replacementId);
        $this->assertSame(0, $redis->exists($oldPayloadKey));
        $replacementPayload = $redis->get($replacementPayloadKey);
        $this->assertIsString($replacementPayload);
        $this->assertSame([
            '_flash' => ['old' => [], 'new' => []],
        ], json_decode($replacementPayload, true));
    }

    private function sessionManager(
        bool $encrypted = false,
        string $prefix = 'sessions:',
        int $lifetime = 10,
    ): SessionManager {
        config([
            'session.driver' => 'redis',
            'session.connection' => '',
            'session.encrypt' => $encrypted,
            'session.lifetime' => $lifetime,
            'session.prefix' => $prefix,
        ]);

        return new SessionManager($this->app);
    }

    private function handler(string $connection = 'default'): RedisSessionHandler
    {
        return new RedisSessionHandler(
            $this->app->make(RedisFactory::class),
            $connection,
            'sessions:',
            10,
        );
    }
}
