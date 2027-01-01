<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Support;

use __PHP_Incomplete_Class;
use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\SerializableClassPolicy;
use Hypervel\Redis\PhpRedisConnection;
use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use Redis;
use stdClass;

use function defined;
use function serialize;

class SerializationTest extends RedisCacheTestCase
{
    private Serialization $serialization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serialization = new Serialization;
    }

    public function testSerializeReturnsRawValueWhenSerializerConfigured(): void
    {
        $connection = $this->createConnection(serialized: true);

        $this->assertSame('test-value', $this->serialization->serialize($connection, 'test-value'));
        $this->assertSame(123, $this->serialization->serialize($connection, 123));
        $this->assertSame(['foo' => 'bar'], $this->serialization->serialize($connection, ['foo' => 'bar']));
    }

    public function testNativeWrapperPreservesLiteralValuesAndMisses(): void
    {
        $native = $this->mockConnection();
        $native->allows('serialized')->returns(true);
        $plain = $this->createConnection();
        $key = '__hypervel_cache_native_value';

        foreach ([false, 1.2345678901234567, [$key => 1], [$key => null], [$key => false], [$key => [$key => false]]] as $value) {
            $wrapped = [$key => $value];
            $native->expects('pack')->with([$wrapped])->returns(['packed']);

            $this->assertSame($wrapped, $this->serialization->serialize($native, $value));
            $this->assertSame('packed', $this->serialization->serializeForLua($native, $value));
            $this->assertSame($value, $this->serialization->unserialize($wrapped, nativeSerializer: true));
            $this->assertSame(serialize($value), $this->serialization->serialize($plain, $value));
            $this->assertSame($value, $this->serialization->unserialize(serialize($value), nativeSerializer: false));
        }

        $fields = [$key => false, 'other' => true];
        $this->assertSame($fields, $this->serialization->serialize($native, $fields));
        $this->assertSame($fields, $this->serialization->unserialize($fields, nativeSerializer: true));
        $this->assertNull($this->serialization->unserialize(false, nativeSerializer: true));
        $this->assertNull($this->serialization->unserialize(null, nativeSerializer: true));
    }

    public function testSerializePhpSerializesWhenNoSerializerConfigured(): void
    {
        $connection = $this->createConnection(serialized: false);

        $this->assertSame(serialize('test-value'), $this->serialization->serialize($connection, 'test-value'));
        $this->assertSame(serialize(['foo' => 'bar']), $this->serialization->serialize($connection, ['foo' => 'bar']));
    }

    public function testSerializeLeavesOnlyIntegersAndNumericStringsRaw(): void
    {
        $connection = $this->createConnection(serialized: false);

        $this->assertSame(123, $this->serialization->serialize($connection, 123));
        $this->assertSame('45.67', $this->serialization->serialize($connection, '45.67'));
        $this->assertSame(serialize(45.67), $this->serialization->serialize($connection, 45.67));
        $this->assertSame(0, $this->serialization->serialize($connection, 0));
        $this->assertSame(-99, $this->serialization->serialize($connection, -99));
    }

    public function testSerializeHandlesSpecialFloatValues(): void
    {
        $connection = $this->createConnection(serialized: false);

        // INF, -INF, and NaN should be serialized, not returned raw
        $this->assertSame(serialize(INF), $this->serialization->serialize($connection, INF));
        $this->assertSame(serialize(-INF), $this->serialization->serialize($connection, -INF));
        // NaN comparison is tricky - it serializes to a special representation
        $result = $this->serialization->serialize($connection, NAN);
        $this->assertIsString($result);
        $this->assertStringContainsString('NAN', $result);
    }

    public function testUnserializeReturnsNullForNullInput(): void
    {
        $this->assertNull($this->serialization->unserialize(null, nativeSerializer: false));
    }

    public function testUnserializeReturnsNullForFalseInput(): void
    {
        $this->assertNull($this->serialization->unserialize(false, nativeSerializer: false));
    }

    public function testUnserializeReturnsRawValueWhenSerializerConfigured(): void
    {
        $this->assertSame('test-value', $this->serialization->unserialize('test-value', nativeSerializer: true));
        $this->assertSame(['foo' => 'bar'], $this->serialization->unserialize(['foo' => 'bar'], nativeSerializer: true));
    }

    public function testUnserializePhpUnserializesWhenNoSerializerConfigured(): void
    {
        $this->assertSame('test-value', $this->serialization->unserialize(serialize('test-value'), nativeSerializer: false));
        $this->assertSame(['foo' => 'bar'], $this->serialization->unserialize(serialize(['foo' => 'bar']), nativeSerializer: false));
    }

    public function testSerializableClassesControlPhpUnserialization(): void
    {
        $denyingSerialization = new Serialization(false);
        $allowingSerialization = new Serialization([stdClass::class]);
        $value = serialize(new stdClass);

        $this->assertInstanceOf(
            __PHP_Incomplete_Class::class,
            $denyingSerialization->unserialize($value, nativeSerializer: false),
        );
        $this->assertInstanceOf(
            stdClass::class,
            $allowingSerialization->unserialize($value, nativeSerializer: false),
        );
    }

    public function testSerializableClassPolicyControlsPhpUnserialization(): void
    {
        $denyingSerialization = new Serialization(
            serializableClassPolicy: new SerializableClassPolicy(static fn (): false => false),
        );
        $allowingSerialization = new Serialization(
            serializableClassPolicy: new SerializableClassPolicy(static fn (): array => [stdClass::class]),
        );
        $value = serialize(new stdClass);

        $this->assertInstanceOf(
            __PHP_Incomplete_Class::class,
            $denyingSerialization->unserialize($value, nativeSerializer: false),
        );
        $this->assertInstanceOf(
            stdClass::class,
            $allowingSerialization->unserialize($value, nativeSerializer: false),
        );
    }

    public function testNativeSerializerBypassesPhpClassPolicy(): void
    {
        $resolverRuns = 0;
        $policy = new SerializableClassPolicy(static fn (): false => false);
        $policy->allowUsing(static function () use (&$resolverRuns): array {
            ++$resolverRuns;

            return [stdClass::class];
        });
        $serialization = new Serialization(serializableClassPolicy: $policy);
        $value = new stdClass;

        $this->assertSame($value, $serialization->unserialize($value, nativeSerializer: true));
        $this->assertSame(0, $resolverRuns);
    }

    public function testUnserializeReturnsNumericValuesRaw(): void
    {
        $this->assertSame(123, $this->serialization->unserialize(123, nativeSerializer: false));
        $this->assertSame(45.67, $this->serialization->unserialize(45.67, nativeSerializer: false));
        // Numeric strings are also returned raw
        $this->assertSame('123', $this->serialization->unserialize('123', nativeSerializer: false));
        $this->assertSame('45.67', $this->serialization->unserialize('45.67', nativeSerializer: false));
    }

    public function testSerializeForLuaUsesPackWhenSerializerConfigured(): void
    {
        $connection = $this->mockConnection();
        $connection->allows('serialized')->returns(true);
        $connection->allows('pack')
            ->with(['test-value'])
            ->returns(['packed-value']);

        $this->assertSame('packed-value', $this->serialization->serializeForLua($connection, 'test-value'));
    }

    public function testSerializeForLuaAppliesCompressionWhenEnabled(): void
    {
        if (! defined('Redis::COMPRESSION_LZF')) {
            $this->markTestSkipped('Redis::COMPRESSION_LZF not available (phpredis compiled without LZF support)');
        }

        $connection = $this->mockConnection();

        $connection->allows('serialized')->returns(false);
        $connection->client()->allows('getOption')
            ->with(Redis::OPT_COMPRESSION)
            ->returns(Redis::COMPRESSION_LZF);
        $connection->allows('pack')
            ->with([serialize('test-value')])
            ->returns(['compressed-value']);

        $this->assertSame('compressed-value', $this->serialization->serializeForLua($connection, 'test-value'));
    }

    public function testSerializeForLuaReturnsPhpSerializedWhenNoSerializerOrCompression(): void
    {
        $connection = $this->mockConnection();

        $connection->allows('serialized')->returns(false);
        $connection->client()->allows('getOption')
            ->with(Redis::OPT_COMPRESSION)
            ->returns(Redis::COMPRESSION_NONE);

        $this->assertSame(serialize('test-value'), $this->serialization->serializeForLua($connection, 'test-value'));
    }

    public function testSerializeForLuaPreservesFloatsAndRawCounters(): void
    {
        $connection = $this->mockConnection();

        $connection->allows('serialized')->returns(false);
        $connection->client()->allows('getOption')
            ->with(Redis::OPT_COMPRESSION)
            ->returns(Redis::COMPRESSION_NONE);

        $this->assertSame('123', $this->serialization->serializeForLua($connection, 123));
        $this->assertSame(serialize(45.67), $this->serialization->serializeForLua($connection, 45.67));
    }

    public function testSerializeForLuaPreservesNumericTypesForPackingWithCompression(): void
    {
        if (! defined('Redis::COMPRESSION_LZF')) {
            $this->markTestSkipped('Redis::COMPRESSION_LZF not available (phpredis compiled without LZF support)');
        }

        $connection = $this->mockConnection();

        $connection->allows('serialized')->returns(false);
        $connection->client()->allows('getOption')
            ->with(Redis::OPT_COMPRESSION)
            ->returns(Redis::COMPRESSION_LZF);
        $connection->allows('pack')
            ->with([123])
            ->returns(['compressed-123']);

        $this->assertSame('compressed-123', $this->serialization->serializeForLua($connection, 123));
    }

    /**
     * Create a mock PhpRedisConnection with the given serialized flag.
     */
    private function createConnection(bool $serialized = false): PhpRedisConnection
    {
        $connection = $this->mockConnection();
        $connection->allows('serialized')->returns($serialized);

        return $connection;
    }
}
