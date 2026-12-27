<?php

declare(strict_types=1);

namespace Hypervel\Tests\Session;

use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\RedisProxy;
use Hypervel\Session\RedisSessionHandler;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use RuntimeException;
use UnexpectedValueException;

class RedisSessionHandlerTest extends TestCase
{
    use VerifiesDoubles;

    private const string SESSION_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private RedisFactory $redis;

    /**
     * Set up the Redis factory.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->redis = Double::for(RedisFactory::class)->strict();
    }

    public function testLifecycleMethodsDoNotUseRedis(): void
    {
        $this->redis->expects('connection')->never();

        $handler = $this->handler();

        $this->assertTrue($handler->open('', 'session'));
        $this->assertTrue($handler->close());
        $this->assertSame(0, $handler->gc(120));
    }

    public function testItCreatesSessionIds(): void
    {
        $sessionId = $this->handler()->create_sid();

        $this->assertIsString($sessionId);
        $this->assertNotEmpty($sessionId);
    }

    #[DataProvider('sessionExistenceProvider')]
    public function testValidateIdChecksRedis(int $exists, bool $expected): void
    {
        $connection = $this->expectConnection();
        $connection->expects('exists')->with('sessions:' . self::SESSION_ID)->returns($exists);

        $this->assertSame($expected, $this->handler()->validateId(self::SESSION_ID));
    }

    /**
     * Provide Redis session existence results.
     */
    public static function sessionExistenceProvider(): array
    {
        return [[0, false], [1, true]];
    }

    #[DataProvider('storedPayloadProvider')]
    public function testReadReturnsRawPayload(string $stored): void
    {
        $connection = $this->expectConnection();
        $connection->expects('get')
            ->with('sessions:' . self::SESSION_ID)
            ->returns($stored);

        $this->assertSame($stored, $this->handler()->read(self::SESSION_ID));
    }

    /**
     * Provide stored session payloads.
     */
    public static function storedPayloadProvider(): array
    {
        return [
            'raw payload' => ['payload'],
            'leading null byte' => ["\0other"],
        ];
    }

    public function testMissingReadReturnsAnEmptyString(): void
    {
        $connection = $this->expectConnection();
        $connection->expects('get')->returns(false);

        $this->assertSame('', $this->handler()->read(self::SESSION_ID));
    }

    public function testInvalidReadResultFailsExplicitly(): void
    {
        $connection = $this->expectConnection();
        $connection->expects('get')->returns(123);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs('Redis returned an invalid session payload.');

        $this->handler()->read(self::SESSION_ID);
    }

    public function testWriteUsesOneRawSetex(): void
    {
        $connection = $this->expectConnection();
        $connection->expects('setex')
            ->with('sessions:' . self::SESSION_ID, 600, 'payload')
            ->returns(true);

        $this->assertTrue($this->handler()->write(self::SESSION_ID, 'payload'));
    }

    public function testWriteReturnsFalseWhenSetexFails(): void
    {
        $connection = $this->expectConnection();
        $connection->expects('setex')->returns(false);

        $this->assertFalse($this->handler()->write(self::SESSION_ID, 'payload'));
    }

    public function testDestroyUsesOneRawDelete(): void
    {
        $connection = $this->expectConnection();
        $connection->expects('del')
            ->with('sessions:' . self::SESSION_ID)
            ->returns(1);

        $this->assertTrue($this->handler()->destroy(self::SESSION_ID));
    }

    public function testRawConnectionExceptionsPropagateThroughTheHandler(): void
    {
        $connection = $this->expectConnection();
        $failure = new RuntimeException('connection failed');
        $connection->expects('get')->throws($failure);

        try {
            $this->handler()->read(self::SESSION_ID);
            $this->fail('Expected the Redis exception to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    /**
     * Create the session handler.
     */
    private function handler(): RedisSessionHandler
    {
        return new RedisSessionHandler(
            $this->redis,
            'session',
            'sessions:',
            10,
        );
    }

    /**
     * Expect a raw connection lease and return its native client double.
     */
    private function expectConnection(): Redis&DoubleInterface
    {
        $client = Double::for(Redis::class)->strict();
        $client->expects('getOption')->with(Redis::OPT_SERIALIZER)->returns(Redis::SERIALIZER_NONE);
        $client->expects('getOption')->with(Redis::OPT_COMPRESSION)->returns(Redis::COMPRESSION_NONE);
        $client->allows('clearLastError');
        $client->allows('getLastError')->returns(null);
        $client->allows('getMode')->returns(Redis::ATOMIC);

        $connection = (new PhpRedisConnectionStub)->setActiveConnection($client);
        $proxy = Double::for(RedisProxy::class)->strict();
        $proxy->expects('ensureNotQueueing');

        $proxy->expects('withConnection')
            ->with(Argument::type('callable'), false)
            ->resolves(static fn (callable $callback): mixed => $callback($connection));

        $this->redis->expects('connection')->with('session')->returns($proxy);

        return $client;
    }
}
