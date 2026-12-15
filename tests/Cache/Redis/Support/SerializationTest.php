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

    public function testNativeFalseEncodingPreservesLiteralValuesAndMisses(): void
    {
        $native = $this->mockConnection();
        $native->allows('serialized')->returns(true);
        $plain = $this->createConnection();
        $key = '__hypervel_cache_native_value';

        foreach ([false, [$key => null], [$key => false], [$key => [$key => false]]] as $value) {
            $wrapped = [$key => $value];
            $native->expects('pack')->with([$wrapped])->returns(['packed']);

            $this->assertSame($wrapped, $this->serialization->serialize($native, $value));
            $this->assertSame('packed', $this->serialization->serializeForLua($native, $value));
            $this->assertSame($value, $this->serialization->unserialize($native, $wrapped));
            $this->assertSame(serialize($value), $this->serialization->serialize($plain, $value));
            $this->assertSame($value, $this->serialization->unserialize($plain, serialize($value)));
        }

        $fields = [$key => false, 'other' => true];
        $this->assertSame($fields, $this->serialization->serialize($native, $fields));
        $this->assertSame($fields, $this->serialization->unserialize($native, $fields));
        $this->assertNull($this->serialization->unserialize($native, false));
        $this->assertNull($this->serialization->unserialize($native, null));
    }

    public function testSerializePhpSerializesWhenNoSerializerConfigured(): void
    {
        $connection = $this->createConnection(serialized: false);

        $this->assertSame(serialize('test-value'), $this->serialization->serialize($connection, 'test-value'));
        $this->assertSame(serialize(['foo' => 'bar']), $this->serialization->serialize($connection, ['foo' => 'bar']));
    }

    public function testSerializeReturnsRawNumericValues(): void
    {
        $connection = $this->createConnection(serialized: false);

        // Numeric values are returned raw for performance optimization
        $this->assertSame(123, $this->serialization->serialize($connection, 123));
        $this->assertSame(45.67, $this->serialization->serialize($connection, 45.67));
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
        $connection = $this->createConnection(serialized: false);

        $this->assertNull($this->serialization->unserialize($connection, null));
    }

    public function testUnserializeReturnsNullForFalseInput(): void
    {
        $connection = $this->createConnection(serialized: false);

        $this->assertNull($this->serialization->unserialize($connection, false));
    }

    public function testUnserializeReturnsRawValueWhenSerializerConfigured(): void
    {
        $connection = $this->createConnection(serialized: true);

        $this->assertSame('test-value', $this->serialization->unserialize($connection, 'test-value'));
        $this->assertSame(['foo' => 'bar'], $this->serialization->unserialize($connection, ['foo' => 'bar']));
    }

    public function testUnserializePhpUnserializesWhenNoSerializerConfigured(): void
    {
        $connection = $this->createConnection(serialized: false);

        $this->assertSame('test-value', $this->serialization->unserialize($connection, serialize('test-value')));
        $this->assertSame(['foo' => 'bar'], $this->serialization->unserialize($connection, serialize(['foo' => 'bar'])));
    }

    public function testSerializableClassesControlPhpUnserialization(): void
    {
        $connection = $this->createConnection(serialized: false);
        $denyingSerialization = new Serialization(false);
        $allowingSerialization = new Serialization([stdClass::class]);
        $value = serialize(new stdClass);

        $this->assertInstanceOf(
            __PHP_Incomplete_Class::class,
            $denyingSerialization->unserialize($connection, $value),
        );
        $this->assertInstanceOf(
            stdClass::class,
            $allowingSerialization->unserialize($connection, $value),
        );
    }

    public function testSerializableClassPolicyControlsPhpUnserialization(): void
    {
        $connection = $this->createConnection(serialized: false);
        $denyingSerialization = new Serialization(
            serializableClassPolicy: new SerializableClassPolicy(static fn (): false => false),
        );
        $allowingSerialization = new Serialization(
            serializableClassPolicy: new SerializableClassPolicy(static fn (): array => [stdClass::class]),
        );
        $value = serialize(new stdClass);

        $this->assertInstanceOf(
            __PHP_Incomplete_Class::class,
            $denyingSerialization->unserialize($connection, $value),
        );
        $this->assertInstanceOf(
            stdClass::class,
            $allowingSerialization->unserialize($connection, $value),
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
        $connection = $this->createConnection(serialized: true);
        $value = new stdClass;

        $this->assertSame($value, $serialization->unserialize($connection, $value));
        $this->assertSame(0, $resolverRuns);
    }

    public function testUnserializeReturnsNumericValuesRaw(): void
    {
        $connection = $this->createConnection(serialized: false);

        $this->assertSame(123, $this->serialization->unserialize($connection, 123));
        $this->assertSame(45.67, $this->serialization->unserialize($connection, 45.67));
        // Numeric strings are also returned raw
        $this->assertSame('123', $this->serialization->unserialize($connection, '123'));
        $this->assertSame('45.67', $this->serialization->unserialize($connection, '45.67'));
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

    public function testSerializeForLuaCastsNumericValuesToString(): void
    {
        $connection = $this->mockConnection();

        $connection->allows('serialized')->returns(false);
        $connection->client()->allows('getOption')
            ->with(Redis::OPT_COMPRESSION)
            ->returns(Redis::COMPRESSION_NONE);

        // Numeric values should be cast to string for Lua ARGV
        $this->assertSame('123', $this->serialization->serializeForLua($connection, 123));
        $this->assertSame('45.67', $this->serialization->serializeForLua($connection, 45.67));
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
