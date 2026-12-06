<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc;

use Google\Protobuf\Internal\CodedInputStream;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Grpc\Exceptions\ProtocolException;
use Hypervel\Grpc\Protocol\MessageSerializer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use TypeError;

use function method_exists;

class MessageSerializerTest extends TestCase
{
    public function testSerializesAndDeserializesGeneratedMessages(): void
    {
        $original = (new StringValue)->setValue('hello');
        $payload = MessageSerializer::serialize($original);
        $decoded = MessageSerializer::deserialize([StringValue::class, 'decode'], $payload);

        $this->assertInstanceOf(StringValue::class, $decoded);
        $this->assertSame('hello', $decoded->getValue());
        $this->assertFalse(method_exists(StringValue::class, 'decode'));
    }

    public function testWrapsSerializationFailures(): void
    {
        try {
            MessageSerializer::serialize(new FailingSerializationMessage);
            $this->fail('Expected the message serialization to fail.');
        } catch (ProtocolException $exception) {
            $this->assertSame('Unable to serialize the gRPC message.', $exception->getMessage());
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertSame('encoder failed', $exception->getPrevious()->getMessage());
        }
    }

    public function testPreservesCancellationFromSerialization(): void
    {
        try {
            MessageSerializer::serialize(new CancellingSerializationMessage);
            $this->fail('Expected cancellation to propagate.');
        } catch (CanceledException $exception) {
            $this->assertSame('serialization cancelled', $exception->getMessage());
        }
    }

    public function testInvokesOtherCallableDeserializers(): void
    {
        MessageSerializerCallable::$called = false;

        $decoded = MessageSerializer::deserialize(
            [MessageSerializerCallable::class, 'deserialize'],
            'callable payload',
        );

        $this->assertTrue(MessageSerializerCallable::$called);
        $this->assertInstanceOf(StringValue::class, $decoded);
        $this->assertSame('callable payload', $decoded->getValue());
    }

    public function testValidatesGeneratedAndCallableDeserializersBeforeAResponseArrives(): void
    {
        MessageSerializerCallable::$called = false;

        MessageSerializer::validate([StringValue::class, 'decode']);
        MessageSerializer::validate([MessageSerializerCallable::class, 'deserialize']);

        $this->assertFalse(MessageSerializerCallable::$called);
    }

    public function testRejectsAnInvalidGeneratedDeserializerClass(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'The generated gRPC deserializer must name a Protocol Buffers message class.',
        );

        MessageSerializer::deserialize([stdClass::class, 'decode'], 'payload');
    }

    public function testRejectsANonCallableDeserializerArray(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The gRPC deserializer is not callable.');

        MessageSerializer::deserialize([MessageSerializerCallable::class, 'missing'], 'payload');
    }

    public function testRejectsANonMessageDeserializerResult(): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageIs(
            'The gRPC deserializer must return a Protocol Buffers message.',
        );

        MessageSerializer::deserialize(static fn (string $payload): string => $payload, 'payload');
    }

    public function testWrapsProtobufParseFailuresWithoutIncludingPayloadBytes(): void
    {
        $payload = "\x0a\x05private-payload";

        try {
            MessageSerializer::deserialize([StringValue::class, 'decode'], $payload);
            $this->fail('Expected the malformed Protocol Buffers payload to fail.');
        } catch (ProtocolException $exception) {
            $this->assertSame('Unable to deserialize the gRPC message.', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
            $this->assertStringNotContainsString('private-payload', $exception->getMessage());
        }
    }

    public function testWrapsCallableFailures(): void
    {
        $failure = new RuntimeException('decoder failed');

        try {
            MessageSerializer::deserialize(
                static function () use ($failure): Message {
                    throw $failure;
                },
                'payload',
            );
            $this->fail('Expected the callable deserializer to fail.');
        } catch (ProtocolException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testPreservesCancellationFromCallableDeserialization(): void
    {
        $cancellation = new CanceledException;

        try {
            MessageSerializer::deserialize(
                static function () use ($cancellation): Message {
                    throw $cancellation;
                },
                'payload',
            );
            $this->fail('Expected cancellation to propagate.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testRejectsNullMessagesThroughTheNativeType(): void
    {
        $this->expectException(TypeError::class);

        MessageSerializer::serialize(null);
    }
}

class FailingSerializationMessage extends Message
{
    public function __construct()
    {
    }

    public function serializeToString(
        $recursion_limit = CodedInputStream::DEFAULT_RECURSION_LIMIT,
    ): string {
        throw new RuntimeException('encoder failed');
    }
}

class CancellingSerializationMessage extends Message
{
    public function __construct()
    {
    }

    public function serializeToString(
        $recursion_limit = CodedInputStream::DEFAULT_RECURSION_LIMIT,
    ): string {
        throw new CanceledException('serialization cancelled');
    }
}

class MessageSerializerCallable
{
    public static bool $called = false;

    public static function deserialize(string $payload): Message
    {
        self::$called = true;

        return (new StringValue)->setValue($payload);
    }
}
