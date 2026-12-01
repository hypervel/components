<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition\ExternalMethodTest;

use ArrayIterator;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Hypervel\SdkGenerator\Definition\ExternalMethod;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class ExternalMethodTest extends TestCase
{
    #[DataProvider('returnContracts')]
    public function testReturnGuaranteesRespectNativeTypesAndTheCalledClass(string $class, string $method, string $mapped, bool $expected): void
    {
        $call = ExternalMethod::resolve($class, $method, true, 1, '/sdk/sdk.php');

        $this->assertSame($expected, $call->guarantees($mapped));
        $this->assertTrue($call->canReturnObject());
    }

    /**
     * Supply inherited and compound result types without invoking factories.
     */
    public static function returnContracts(): iterable
    {
        yield 'inherited static' => [ChildFactory::class, 'lateStatic', Mapped::class, true];
        yield 'inherited self' => [ChildFactory::class, 'declaredSelf', Mapped::class, false];
        yield 'parent' => [ChildFactory::class, 'declaredParent', BaseFactory::class, true];
        yield 'parent is not child interface' => [ChildFactory::class, 'declaredParent', Mapped::class, false];
        yield 'interface' => [ValueFactory::class, 'mapped', Mapped::class, true];
        yield 'nullable' => [ValueFactory::class, 'nullable', Mapped::class, false];
        yield 'all union arms' => [ValueFactory::class, 'union', Mapped::class, true];
        yield 'union failure arm' => [ValueFactory::class, 'withFailure', Mapped::class, false];
        yield 'intersection' => [ValueFactory::class, 'intersection', Mapped::class, true];
        yield 'broad result' => [ValueFactory::class, 'broad', Mapped::class, false];
        yield 'iterable result' => [ValueFactory::class, 'iterableResult', Mapped::class, false];
        yield 'callable result' => [ValueFactory::class, 'callableResult', Mapped::class, false];
        yield 'native method' => [DateTimeImmutable::class, 'createFromTimestamp', DateTimeInterface::class, true];
    }

    public function testOptionalAndVariadicArgumentsDoNotRequireExecution(): void
    {
        $variadic = ExternalMethod::resolve(ValueFactory::class, 'from', true, 1, '/sdk/sdk.php');
        $optional = ExternalMethod::resolve(Value::class, 'toArray', false, 0, '/sdk/sdk.php');
        $abstract = ExternalMethod::resolve(Mapped::class, 'toString', false, 0, '/sdk/sdk.php');

        $this->assertTrue($variadic->parameter()->isVariadic());
        $this->assertSame('mixed', $variadic->parameter()->getType()->getName());
        $this->assertSame('array', $optional->returnType()->getName());
        $this->assertTrue($optional->parameter()->isPassedByReference());
        $this->assertSame('string', $abstract->returnType()->getName());
        $this->assertFalse($abstract->canReturnObject());
    }

    #[DataProvider('serializerParameters')]
    public function testStaticSerializerAcceptsEveryInstanceOfTheMappedType(string $method, string $mapped, bool $expected): void
    {
        $call = ExternalMethod::resolve(ValueFactory::class, $method, true, 1, '/sdk/sdk.php');

        $this->assertSame($expected, $call->acceptsObject($mapped));
    }

    /**
     * Supply broad, precise and incompatible serializer parameters.
     */
    public static function serializerParameters(): iterable
    {
        yield 'interface' => ['serialize', Value::class, true];
        yield 'untyped' => ['untyped', Value::class, true];
        yield 'mixed' => ['broad', Value::class, true];
        yield 'union' => ['serializeUnion', Value::class, true];
        yield 'intersection valid' => ['serializeIntersection', BothValue::class, true];
        yield 'intersection missing member' => ['serializeIntersection', Value::class, false];
        yield 'scalar' => ['mapped', Value::class, false];
        yield 'object' => ['serializeObject', Value::class, true];
        yield 'iterable object' => ['serializeIterable', ArrayIterator::class, true];
        yield 'non-iterable object' => ['serializeIterable', Value::class, false];
        yield 'callable object' => ['serializeCallable', Closure::class, true];
        yield 'non-callable object' => ['serializeCallable', Value::class, false];
    }

    #[DataProvider('invalidCalls')]
    public function testInvalidCallShapesFailAtDefinitionValidation(string $class, string $method, bool $static, int $arguments, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage('/sdk/sdk.php');

        ExternalMethod::resolve($class, $method, $static, $arguments, '/sdk/sdk.php');
    }

    /**
     * Supply unsupported calls instead of exercising nonexistent runtime values.
     */
    public static function invalidCalls(): iterable
    {
        yield 'missing class' => ['MissingExternalFactory', 'from', true, 1, 'Cannot resolve'];
        yield 'magic only' => [ValueFactory::class, 'missing', true, 1, 'Cannot resolve'];
        yield 'visibility' => [ValueFactory::class, 'hidden', true, 1, 'public concrete static'];
        yield 'instance as static' => [Value::class, 'toString', true, 1, 'public concrete static'];
        yield 'static as instance' => [ValueFactory::class, 'mapped', false, 0, 'public instance'];
        yield 'abstract static' => [AbstractFactory::class, 'from', true, 1, 'public concrete static'];
        yield 'required extra argument' => [DateTimeImmutable::class, 'createFromFormat', true, 1, 'supplied arguments'];
        yield 'required serializer argument' => [DateTimeInterface::class, 'format', false, 0, 'supplied arguments'];
        yield 'no input parameter' => [ValueFactory::class, 'noInput', true, 1, 'supplied arguments'];
        yield 'reference input' => [ValueFactory::class, 'reference', true, 1, 'by reference'];
        yield 'void result' => [ValueFactory::class, 'noResult', true, 1, 'return a value'];
        yield 'never result' => [ValueFactory::class, 'neverResult', true, 1, 'return a value'];
    }
}

interface Mapped
{
    /**
     * Return the wire value.
     */
    public function toString(): string;
}

interface Extra
{
}

class Value implements Mapped
{
    /**
     * Reject execution while signatures are inspected.
     */
    public function toString(): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept an optional reference that callers may omit.
     */
    public function toArray(?array &$errors = null): array
    {
        throw new LogicException('Do not execute during reflection.');
    }
}

class BothValue extends Value implements Extra
{
}

class BaseFactory
{
    /**
     * Retain late-static return guarantees.
     */
    public static function lateStatic(string $value): static
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Retain the declaring class as the result type.
     */
    public static function declaredSelf(string $value): self
    {
        throw new LogicException('Do not execute during reflection.');
    }
}

class ChildFactory extends BaseFactory implements Mapped
{
    /**
     * Retain the declaring class's parent as the result type.
     */
    public static function declaredParent(string $value): parent
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Supply the mapped interface's serializer signature.
     */
    public function toString(): string
    {
        throw new LogicException('Do not execute during reflection.');
    }
}

abstract class AbstractFactory
{
    /**
     * Declare a factory without a callable implementation.
     */
    abstract public static function from(string $value): Mapped;
}

class ValueFactory
{
    /**
     * Declare an interface result.
     */
    public static function mapped(string $value): Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Declare a nullable result requiring a generated guard.
     */
    public static function nullable(string $value): ?Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Declare two mapped result types.
     */
    public static function union(string $value): Value|ChildFactory
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Declare a failure result requiring a generated guard.
     */
    public static function withFailure(string $value): Mapped|false
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Declare an intersection guaranteeing the mapped interface.
     */
    public static function intersection(string $value): Mapped&Extra
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Leave the result kind for runtime checks.
     */
    public static function broad(mixed $value): mixed
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Permit an iterator object without promising one.
     */
    public static function iterableResult(array $value): iterable
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Permit a callable object without promising one.
     */
    public static function callableResult(string $value): callable
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept variadic payloads like Data factories.
     */
    public static function from(mixed ...$values): Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept the mapped interface for serialization.
     */
    public static function serialize(Mapped $value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept a union containing the mapped interface.
     */
    public static function serializeUnion(Mapped|string $value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Require both declared interfaces for serialization.
     */
    public static function serializeIntersection(Mapped&Extra $value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept any mapped object.
     */
    public static function serializeObject(object $value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept objects implementing Traversable.
     */
    public static function serializeIterable(iterable $value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Accept invokable objects.
     */
    public static function serializeCallable(callable $value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Represent a library method with no native parameter type.
     * @param mixed $value
     */
    public static function untyped($value): string
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Expose a private method that is not callable by generated code.
     */
    private static function hidden(string $value): Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Reject a factory with no declared input.
     */
    public static function noInput(): Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Reject a supplied value passed by reference.
     */
    public static function reference(string &$value): Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Reject a method without a result.
     */
    public static function noResult(string $value): void
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Reject a method that cannot return.
     */
    public static function neverResult(string $value): never
    {
        throw new LogicException('Do not execute during reflection.');
    }

    /**
     * Represent magic methods without a reflected callable signature.
     */
    public static function __callStatic(string $name, array $arguments): Mapped
    {
        throw new LogicException('Do not execute during reflection.');
    }
}
