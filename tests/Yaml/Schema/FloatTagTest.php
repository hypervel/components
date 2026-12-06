<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\FloatTag;
use Hypervel\Yaml\Schema\Tags\Json\FloatTag as JsonFloatTag;
use Hypervel\Yaml\Schema\Tags\Yaml11\FloatTag as Yaml11FloatTag;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function is_nan;
use function pack;
use function str_repeat;

class FloatTagTest extends TestCase
{
    #[DataProvider('validFloats')]
    public function testResolvesFloatsAndTheirPresentation(FloatTag $tag, string $source, float $expected, bool $implicit, ?int $padding): void
    {
        $schema = Schema::custom([$tag]);
        $this->assertSame($implicit, $tag->matches($source));
        $node = $tag->resolve($source, new ParseContext($schema));

        $this->assertInstanceOf(Scalar::class, $node);
        $this->assertSame(pack('E', $expected), pack('E', $node->value));
        $this->assertSame($tag, $node->definition);
        $this->assertSame($schema, $node->schema);
        $this->assertSame($padding, $node->minFractionDigits);
        $tag->validate($node->value);
    }

    /**
     * Provide schema grammar, explicit integer spellings, and meaningful precision hints.
     */
    public static function validFloats(): iterable
    {
        yield 'core fraction' => [new FloatTag, '.5', 0.5, true, null];
        yield 'core empty fraction' => [new FloatTag, '1.', 1.0, true, null];
        yield 'core padding' => [new FloatTag, '1.200', 1.2, true, 3];
        yield 'core signed zero' => [new FloatTag, '-0.0', -0.0, true, 1];
        yield 'core explicit integer' => [new FloatTag, '+0012', 12.0, false, null];
        yield 'core exponent' => [new FloatTag('EXP'), '1e3', 1000.0, true, null];
        yield 'core exponent fraction' => [new FloatTag('EXP'), '1.20e2', 120.0, true, null];
        yield 'core negative infinity' => [new FloatTag, '-.INF', -INF, true, null];
        yield 'JSON integer grammar' => [new JsonFloatTag, '1', 1.0, true, null];
        yield 'JSON empty fraction' => [new JsonFloatTag, '1.', 1.0, true, null];
        yield 'JSON exponent has no decimal padding' => [new JsonFloatTag, '1.200e0', 1.2, true, null];
        yield '1.1 separators' => [new Yaml11FloatTag, '+1_0.2_0_', 10.2, true, 2];
        yield '1.1 leading fraction separators' => [new Yaml11FloatTag, '._5_0', 0.5, true, 2];
        yield '1.1 explicit integer' => [new Yaml11FloatTag, '+1_0_', 10.0, false, null];
        yield '1.1 signed exponent' => [new Yaml11FloatTag('EXP'), '1.0e+3', 1000.0, true, null];
        yield '1.1 zero first base-60 component' => [new Yaml11FloatTag('TIME'), '0:05.0', 5.0, true, null];
        yield '1.1 single-digit component' => [new Yaml11FloatTag('TIME'), '1:5.0', 65.0, true, null];
        yield '1.1 signed base-60 zero' => [new Yaml11FloatTag('TIME'), '-0:00.0', -0.0, true, null];
        yield '1.1 exact accumulation before rounding' => [new Yaml11FloatTag('TIME'), '454:32.061785246', 27272.061785246, true, null];
    }

    #[DataProvider('invalidFloats')]
    public function testReportsInvalidExplicitSpellingsWithoutDiscardingSource(FloatTag $tag, string $source): void
    {
        $diagnostics = [];
        $context = new ParseContext(Schema::custom([$tag]), onError: static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        });

        $this->assertFalse($tag->matches($source));
        $this->assertSame($source, $tag->resolve($source, $context));
        $this->assertTrue($context->failed);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('TAG_RESOLVE_FAILED', $diagnostics[0]->code);
    }

    /**
     * Reject mantissa omissions, non-schema numbers, and permissive native prefixes.
     */
    public static function invalidFloats(): iterable
    {
        foreach (['.', '.e3', '1.2.3', '0x10', '1_0', '+.nan', '.iNf'] as $source) {
            yield 'core ' . $source => [new FloatTag, $source];
        }

        foreach (['+1', '01', '.5', '.inf', '.nan'] as $source) {
            yield 'JSON ' . $source => [new JsonFloatTag, $source];
        }

        foreach (['.', '.__', 'e3', '1e3', '1.0e3', '0129', '0x10', '1:00'] as $source) {
            yield '1.1 ' . $source => [new Yaml11FloatTag, $source];
        }

        yield '1.1 unsigned exponent' => [new Yaml11FloatTag('EXP'), '1.0e3'];
        yield '1.1 oversized component' => [new Yaml11FloatTag('TIME'), '1:60.0'];
    }

    public function testOverflowIsNotResolvedAsInfinity(): void
    {
        $tag = new FloatTag('EXP');
        $context = new ParseContext(Schema::custom([$tag]), onError: static function (Diagnostic $diagnostic): void {
        });

        $this->assertTrue($tag->matches('1e999'));
        $this->assertSame('1e999', $tag->resolve('1e999', $context));
        $this->assertTrue($context->failed);
    }

    public function testRecognizedNanRemainsAFloatWhileJsonRejectsNonfinitePayloads(): void
    {
        $tag = new FloatTag;
        $node = $tag->resolve('.NaN', new ParseContext(Schema::custom([$tag])));

        $this->assertTrue(is_nan($node->value));
        $this->assertTrue($tag->identifies(INF));
        $this->assertFalse((new FloatTag('EXP'))->identifies(INF));
        $this->assertFalse((new JsonFloatTag)->identifies(INF));
        $this->expectException(InvalidArgumentException::class);

        (new JsonFloatTag)->validate(INF);
    }

    public function testClassifiesLongSexagesimalFloatsWithoutExhaustingTheRegexStack(): void
    {
        $tag = new Yaml11FloatTag('TIME');
        $source = '1' . str_repeat(':00', 100000) . '.0';

        $this->assertTrue($tag->matches($source));
        $this->assertFalse($tag->matches($source . 'x'));
    }
}
