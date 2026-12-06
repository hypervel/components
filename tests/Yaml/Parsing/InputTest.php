<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Parsing\Input;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function mb_chr;
use function mb_convert_encoding;
use function sprintf;
use function strlen;

class InputTest extends TestCase
{
    #[DataProvider('literalCharacters')]
    public function testValidatesLiteralCharacterBoundaries(int $codePoint, bool $plainAllowed, bool $quotedAllowed): void
    {
        $character = mb_chr($codePoint, 'UTF-8');

        foreach ([false => $plainAllowed, true => $quotedAllowed] as $quoted => $allowed) {
            $errors = [];
            Input::validateCharacters("a{$character}z", 10, (bool) $quoted, function (Diagnostic $error) use (&$errors): void {
                $errors[] = $error;
            });
            $this->assertCount($allowed ? 0 : 1, $errors);

            if (! $allowed) {
                $this->assertSame('INVALID_CHARACTER', $errors[0]->code);
                $this->assertSame([11, 11 + strlen($character)], $errors[0]->range);
                $this->assertStringContainsString(sprintf('U+%04X', $codePoint), $errors[0]->message);
            }
        }
    }

    /**
     * Provide the boundaries of YAML's quoted and unquoted character sets.
     */
    public static function literalCharacters(): iterable
    {
        foreach ([0, 8, 11, 12, 14, 31] as $codePoint) {
            yield (string) $codePoint => [$codePoint, false, false];
        }

        foreach ([127, 128, 132, 134, 159, 0xFEFF, 0xFFFE, 0xFFFF] as $codePoint) {
            yield (string) $codePoint => [$codePoint, false, true];
        }

        foreach ([9, 10, 13, 32, 126, 133, 160, 0xD7FF, 0xE000, 0xFEFE, 0xFF00, 0xFFFD, 0x10000, 0x1FFFF, 0x10FFFF] as $codePoint) {
            yield (string) $codePoint => [$codePoint, true, true];
        }
    }

    public function testReportsOnlyTheFirstForbiddenCharacterAndPreservesCallbackExceptions(): void
    {
        $errors = [];
        Input::validateCharacters("\0\x01", onError: function (Diagnostic $error) use (&$errors): void {
            $errors[] = $error;
        });
        $this->assertCount(1, $errors);
        $this->assertSame([0, 1], $errors[0]->range);

        $failure = new RuntimeException('Application callback failed.');

        try {
            Input::validateCharacters("\0", onError: fn () => throw $failure);
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);

            return;
        }

        $this->fail('The callback exception was swallowed.');
    }

    public function testThrowsWhenNoCharacterErrorHandlerIsProvided(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Character U+0000 is not allowed literally here.');

        Input::validateCharacters("\0");
    }

    #[DataProvider('validSources')]
    public function testNormalizesEncodingWithoutChangingContent(string $source, string $expected): void
    {
        $this->assertSame($expected, Input::normalize($source));
    }

    /**
     * Provide valid input encodings and their normalized content.
     */
    public static function validSources(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'utf8' => ["name: caf\u{00e9}\r\n", "name: caf\u{00e9}\r\n"];
        yield 'non-break characters' => ["a\u{0085}b\u{2028}c\u{2029}d", "a\u{0085}b\u{2028}c\u{2029}d"];
        yield 'raw characters are validated by the grammar' => ["\x00\x1f", "\x00\x1f"];

        $source = "\u{feff}name: \u{1f680}\r\nnext: value\r";

        foreach (['UTF-8', 'UTF-16BE', 'UTF-16LE', 'UTF-32BE', 'UTF-32LE'] as $encoding) {
            yield $encoding => [mb_convert_encoding($source, $encoding, 'UTF-8'), $source];
        }
    }

    #[DataProvider('invalidSources')]
    public function testRejectsMalformedEncodingWithoutInventingPositions(string $source): void
    {
        try {
            Input::normalize($source);
        } catch (ParseException $exception) {
            $this->assertSame('INVALID_ENCODING', $exception->diagnostic->code);
            $this->assertNull($exception->diagnostic->range);
            $this->assertNull($exception->diagnostic->position);

            return;
        }

        $this->fail('Malformed encoding was accepted.');
    }

    /**
     * Provide malformed input encodings.
     */
    public static function invalidSources(): iterable
    {
        yield 'truncated utf8' => ["\xf0\x9f"];
        yield 'overlong utf8' => ["\xc0\xaf"];
        yield 'utf8 surrogate' => ["\xed\xa0\x80"];
        yield 'utf8 out of range' => ["\xf4\x90\x80\x80"];
        yield 'utf16 odd byte' => ["\xff\xfe\x61"];
        yield 'utf16 unpaired surrogate' => ["\xfe\xff\xd8\x00"];
        yield 'utf32 partial value' => ["\x00\x00\xfe\xff\x00\x00\x61"];
        yield 'utf32 out of range' => ["\xff\xfe\x00\x00\x00\x00\x11\x00"];
    }
}
