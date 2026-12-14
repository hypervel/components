<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\IntegerTag;
use Hypervel\Yaml\Schema\Tags\Json\IntegerTag as JsonIntegerTag;
use Hypervel\Yaml\Schema\Tags\Yaml11\IntegerTag as Yaml11IntegerTag;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function ini_set;
use function str_repeat;

class IntegerTagTest extends TestCase
{
    #[DataProvider('validIntegers')]
    public function testResolvesSchemaSpecificIntegerSpellings(IntegerTag $tag, string $source, string $expected): void
    {
        $this->assertTrue($tag->matches($source));
        $value = $tag->resolve($source, new ParseContext(Schema::custom([$tag])));
        $this->assertSame($expected, (string) $value);
        $tag->validate($value);
    }

    /**
     * Provide valid grammar variants while the parser tests own exhaustive arithmetic cases.
     */
    public static function validIntegers(): iterable
    {
        yield 'core leading zero' => [new IntegerTag, '+0129', '129'];
        yield 'core hexadecimal' => [new IntegerTag('HEX'), '0xFF', '255'];
        yield 'core octal' => [new IntegerTag('OCT'), '0o777', '511'];
        yield 'JSON signed zero' => [new JsonIntegerTag, '-0', '0'];
        yield 'JSON large value' => [new JsonIntegerTag, '18446744073709551615', '18446744073709551615'];
        yield '1.1 decimal separators' => [new Yaml11IntegerTag, '+1_000_', '1000'];
        yield '1.1 binary prefix separators' => [new Yaml11IntegerTag('BIN'), '-0b_1_0', '-2'];
        yield '1.1 hexadecimal prefix separators' => [new Yaml11IntegerTag('HEX'), '+0x_f_f', '255'];
        yield '1.1 zero octal' => [new Yaml11IntegerTag('OCT'), '-0_', '0'];
        yield '1.1 nonzero octal' => [new Yaml11IntegerTag('OCT'), '01_0', '8'];
        yield '1.1 sexagesimal' => [new Yaml11IntegerTag('TIME'), '-1_0:01:59', '-36119'];
        yield '1.1 single-digit sexagesimal component' => [new Yaml11IntegerTag('TIME'), '1:5', '65'];
    }

    #[DataProvider('invalidIntegers')]
    public function testRejectsInvalidExplicitIntegerSpellings(IntegerTag $tag, string $source): void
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
     * Provide spellings that must not be silently converted by an explicit integer tag.
     */
    public static function invalidIntegers(): iterable
    {
        yield 'core decimal separator' => [new IntegerTag, '1_0'];
        yield 'core signed hexadecimal' => [new IntegerTag('HEX'), '-0x1'];
        yield 'core empty octal' => [new IntegerTag('OCT'), '0o'];
        yield 'JSON positive sign' => [new JsonIntegerTag, '+1'];
        yield 'JSON leading zero' => [new JsonIntegerTag, '01'];
        yield '1.1 invalid leading zero decimal' => [new Yaml11IntegerTag, '0129'];
        yield '1.1 empty binary digits' => [new Yaml11IntegerTag('BIN'), '0b_'];
        yield '1.1 empty hexadecimal digits' => [new Yaml11IntegerTag('HEX'), '0x_'];
        yield '1.1 invalid octal digits' => [new Yaml11IntegerTag('OCT'), '0129'];
        yield '1.1 zero first sexagesimal component' => [new Yaml11IntegerTag('TIME'), '0:01'];
        yield '1.1 zero-prefixed sexagesimal component' => [new Yaml11IntegerTag('TIME'), '01:00'];
        yield '1.1 oversized sexagesimal component' => [new Yaml11IntegerTag('TIME'), '1:60'];
    }

    public function testPresentationIdentificationDoesNotRestrictIntegerValidation(): void
    {
        $coreHex = new IntegerTag('HEX');
        $legacyHex = new Yaml11IntegerTag('HEX');
        $legacyTime = new Yaml11IntegerTag('TIME');

        foreach ([-1, BigInteger::fromString('-18446744073709551615')] as $value) {
            $coreHex->validate($value);
            $this->assertFalse($coreHex->identifies($value));
            $this->assertTrue($legacyHex->identifies($value));
        }

        foreach ([0, -59, BigInteger::fromString('59')] as $value) {
            $legacyTime->validate($value);
            $this->assertFalse($legacyTime->identifies($value));
        }

        foreach ([60, -60, BigInteger::fromString('60')] as $value) {
            $this->assertTrue($legacyTime->identifies($value));
        }

        $this->assertFalse($coreHex->identifies(1.0));
        $this->expectException(InvalidArgumentException::class);
        $coreHex->validate(1.0);
    }

    public function testClassifiesLongSexagesimalIntegersWithoutExhaustingTheRegexStack(): void
    {
        $tag = new Yaml11IntegerTag('TIME');
        $source = '1' . str_repeat(':00', 100000);

        $this->assertTrue($tag->matches($source));
        $this->assertFalse($tag->matches($source . ':60'));
        $this->assertFalse($tag->matches($source . ':123'));
    }

    public function testReportsRegexEngineFailureInsteadOfRejectingTheIntegerGrammar(): void
    {
        $previous = ini_set('pcre.backtrack_limit', '10');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backtrack limit exhausted');

        try {
            (new Yaml11IntegerTag('TIME'))->matches('1' . str_repeat(':00', 100));
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    public function testRejectsFormatsOutsideTheSchema(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JsonIntegerTag('HEX');
    }
}
