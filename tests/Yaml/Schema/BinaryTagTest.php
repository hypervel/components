<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\BinaryTag;
use PHPUnit\Framework\Attributes\DataProvider;

class BinaryTagTest extends TestCase
{
    #[DataProvider('binaryValues')]
    public function testDecodesBytesWithoutInferringBinaryFromNativeStrings(string $source, string $expected): void
    {
        $tag = new BinaryTag;
        $value = $tag->resolve($source, new ParseContext(Schema::custom([$tag])));

        $this->assertSame($expected, $value);
        $this->assertFalse($tag->identifies($value));
        $tag->validate($value);
    }

    /**
     * Provide empty, non-text and folded base64 values.
     */
    public static function binaryValues(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'bytes' => ['AP8=', "\x00\xff"];
        yield 'whitespace' => [" A\tP\r\n8= ", "\x00\xff"];
        yield 'complete group' => ['Zm9v', 'foo'];
        yield 'one byte padding' => ['Zg==', 'f'];
    }

    #[DataProvider('invalidBinaryValues')]
    public function testReportsInvalidBinaryDataWithoutDiscardingItsText(string $source): void
    {
        $diagnostics = [];
        $context = new ParseContext(Schema::custom([]), onError: static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        });

        $this->assertSame($source, (new BinaryTag)->resolve($source, $context));
        $this->assertTrue($context->failed);
        $this->assertCount(1, $diagnostics);
    }

    /**
     * Provide malformed alphabet and padding that permissive decoders may discard.
     */
    public static function invalidBinaryValues(): iterable
    {
        yield 'invalid alphabet' => ['!m9v'];
        yield 'missing padding' => ['Zg'];
        yield 'padding inside value' => ['Zg==QQ=='];
        yield 'invalid padding' => ['Z==='];
        yield 'non-YAML whitespace' => ["Zg\v=="];
    }
}
