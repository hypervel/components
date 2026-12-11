<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateTimeImmutable;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;

class ParameterTest extends TestCase
{
    #[DataProvider('typedValues')]
    public function testExplicitParametersKeepTheirTypeAndValue(string $declaration, mixed $value): void
    {
        $type = Type::parse($declaration);
        $parameter = Parameter::of($type, $value);

        $this->assertSame($type, $parameter->type);
        $this->assertSame($value, $parameter->value);
    }

    /**
     * Provide values whose PHP representation must survive until compilation.
     */
    public static function typedValues(): iterable
    {
        yield 'boolean' => ['Bool', false];
        yield 'wide integer' => ['UInt64', '18446744073709551615'];
        yield 'decimal' => ['Decimal(20, 6)', '12345678901234.123456'];
        yield 'binary string' => ['String', "\0\xff\\\n"];
        yield 'typed null' => ['Nullable(UInt64)', null];
        yield 'empty array' => ['Array(String)', []];
        yield 'nested arrays' => ['Array(Array(UInt64))', [['1', '2'], []]];
        yield 'tuple' => ['Tuple(String, UInt64)', ['production', '42']];
    }

    public function testDateAndMapObjectsAreNotNormalizedOrCopied(): void
    {
        $date = new DateTimeImmutable('2026-09-05T12:34:56.123456+05:30');
        $map = MapValue::fromPairs([['tenant', 'first'], ['tenant', 'second']]);

        $this->assertSame($date, Parameter::of(Type::parse('DateTime64(6)'), $date)->value);
        $this->assertSame($map, Parameter::of(Type::parse('Map(String, String)'), $map)->value);
    }

    public function testStringableValuesAreNotEvaluatedDuringConstruction(): void
    {
        $value = new class implements Stringable {
            /**
             * Reject evaluation before the execution boundary.
             */
            public function __toString(): string
            {
                throw new LogicException('The parameter factory must not normalize its value.');
            }
        };

        $this->assertSame($value, Parameter::of(Type::parse('String'), $value)->value);
    }

    public function testIdentifierFactoryPreservesOneComponentWithoutQuotingIt(): void
    {
        $value = 'events.by`tenant\archive';
        $parameter = Parameter::identifier($value);

        $this->assertSame('Identifier', $parameter->type->name);
        $this->assertSame([], $parameter->type->arguments);
        $this->assertSame($value, $parameter->value);
    }
}
