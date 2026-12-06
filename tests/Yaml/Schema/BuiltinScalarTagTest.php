<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\BooleanTag;
use Hypervel\Yaml\Schema\Tags\Json\BooleanTag as JsonBooleanTag;
use Hypervel\Yaml\Schema\Tags\Json\NullTag as JsonNullTag;
use Hypervel\Yaml\Schema\Tags\NullTag;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Schema\Tags\Yaml11\BooleanTag as Yaml11BooleanTag;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function get_debug_type;
use function sprintf;
use function strtolower;

class BuiltinScalarTagTest extends TestCase
{
    #[DataProvider('resolvedScalars')]
    public function testResolvesSupportedSpellings(ScalarTag $tag, string $source, mixed $expected): void
    {
        $this->assertTrue($tag->matches($source));
        $value = $tag->resolve($source, new ParseContext(Schema::custom([$tag])));
        $this->assertSame($expected, $value);
        $tag->validate($value);
    }

    /**
     * Provide spellings whose meanings differ between the supported schemas.
     */
    public static function resolvedScalars(): iterable
    {
        foreach (['', '~', 'null', 'Null', 'NULL'] as $source) {
            yield 'core null ' . $source => [new NullTag, $source, null];
        }

        yield 'JSON null' => [new JsonNullTag, 'null', null];

        foreach (['true', 'True', 'TRUE', 'false', 'False', 'FALSE'] as $source) {
            yield 'core boolean ' . $source => [new BooleanTag, $source, strtolower($source) === 'true'];
        }

        yield 'JSON false' => [new JsonBooleanTag, 'false', false];
        yield '1.1 on' => [new Yaml11BooleanTag, 'on', true];
        yield '1.1 yes' => [new Yaml11BooleanTag, 'YES', true];
        yield '1.1 off' => [new Yaml11BooleanTag, 'Off', false];
        yield '1.1 no' => [new Yaml11BooleanTag, 'N', false];
    }

    #[DataProvider('invalidSpellings')]
    public function testReportsInvalidExplicitTagInputWithoutCoercion(ScalarTag $tag, string $source): void
    {
        $diagnostics = [];
        $context = new ParseContext(Schema::custom([$tag]), range: [4, 8], onError: static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        });

        $this->assertFalse($tag->matches($source));
        $this->assertSame($source, $tag->resolve($source, $context));
        $this->assertTrue($context->failed);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('TAG_RESOLVE_FAILED', $diagnostics[0]->code);
        $this->assertSame([4, 8], $diagnostics[0]->range);
    }

    /**
     * Provide invalid spellings that must not resolve merely because a tag was explicit.
     */
    public static function invalidSpellings(): iterable
    {
        yield 'arbitrary null' => [new NullTag, 'missing'];
        yield 'mixed null case' => [new NullTag, 'nUlL'];
        yield 'JSON empty null' => [new JsonNullTag, ''];
        yield 'JSON case-sensitive null' => [new JsonNullTag, 'NULL'];
        yield 'core on is not boolean' => [new BooleanTag, 'on'];
        yield 'mixed boolean case' => [new BooleanTag, 'tRuE'];
        yield 'JSON case-sensitive boolean' => [new JsonBooleanTag, 'True'];
        yield '1.1 does not accept arbitrary mixed case' => [new Yaml11BooleanTag, 'oN'];
    }

    #[DataProvider('invalidNativeValues')]
    public function testRejectsIncompatibleNativeValues(ScalarTag $tag, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Tag "%s" does not accept %s values.', $tag->name(), get_debug_type($value)));

        $tag->validate($value);
    }

    /**
     * Provide native values that PHP coercion must not silently turn into tagged values.
     */
    public static function invalidNativeValues(): iterable
    {
        yield 'boolean is not an integer' => [new BooleanTag, 1];
        yield 'null is not an empty string' => [new NullTag, ''];
        yield 'string is not a number' => [new StringTag, 123];
    }

    public function testStringResolutionPreservesDecodedContent(): void
    {
        $tag = new StringTag;
        $schema = Schema::custom([$tag]);

        foreach (['', 'null', 'on', '0001', "line\nnext"] as $source) {
            $this->assertTrue($tag->identifies($source));
            $this->assertSame($source, $tag->resolve($source, new ParseContext($schema)));
        }
    }
}
