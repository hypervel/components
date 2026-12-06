<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function iterator_to_array;
use function mb_convert_encoding;
use function str_replace;
use function strpos;

class CharacterValidationTest extends TestCase
{
    #[DataProvider('tokenPositions')]
    public function testValidatesEachContentOwnerOnce(string $template): void
    {
        foreach (["\0", "\x7f"] as $character) {
            $source = str_replace('{character}', $character, $template);
            $document = Yaml::parseDocument($source, new ParseOptions(strict: false));

            $this->assertSame(['INVALID_CHARACTER'], array_column($document->errors, 'code'));
            $this->assertSame([strpos($source, $character), strpos($source, $character) + 1], $document->errors[0]->range);

            $reconstructed = '';

            foreach ((new Parser)->parse($source) as $token) {
                $reconstructed .= $token->toSource();
            }

            $this->assertSame($source, $reconstructed);
        }
    }

    /**
     * Supply scalar and trivia positions reached through distinct parser paths.
     */
    public static function tokenPositions(): iterable
    {
        yield 'root scalar' => ["a{character}b\n"];
        yield 'sequence item' => ["- a{character}b\n"];
        yield 'explicit key' => ["? a{character}b\n: value\n"];
        yield 'mapping value' => ["key: a{character}b\n"];
        yield 'flow sequence' => ["[a{character}b]\n"];
        yield 'flow mapping' => ["{key: a{character}b}\n"];
        yield 'document start' => ["--- a{character}b\n"];
        yield 'block body' => ["|\n  a{character}b\n"];
        yield 'folded more-indented body' => [">\n  first\n    a{character}b\n"];
        yield 'block header comment' => ["| # a{character}b\n  value\n"];
        yield 'stream comment' => ["# a{character}b\n"];
        yield 'node comment' => ["key:\n  # a{character}b\n  value\n"];
        yield 'scalar end comment' => ["value # a{character}b\n"];
        yield 'flow start comment' => ["[ # a{character}b\nvalue]\n"];
        yield 'flow end comment' => ["[] # a{character}b\n"];
        yield 'suffix comment' => ["... # a{character}b\n"];
        yield 'directive comment' => ["%YAML 1.2 # a{character}b\n--- value\n"];
        yield 'unknown directive' => ["%UNKNOWN a{character}b\n--- value\n"];
        yield 'anchor' => ["&a{character}b value\n"];
    }

    public function testRetainsDirectiveAndAliasDiagnosticsAlongsideCharacterErrors(): void
    {
        $directive = Yaml::parseDocument("%YAML 1.2\0\n--- value\n");
        $this->assertSame(['INVALID_CHARACTER', 'BAD_DIRECTIVE'], array_column($directive->errors, 'code'));

        $alias = Yaml::parseDocument("*a\0b\n");
        $this->assertSame(['INVALID_CHARACTER', 'BAD_ALIAS'], array_column($alias->errors, 'code'));
        $this->assertSame("a\0b", $alias->value->name);
    }

    public function testQuotedCharactersAndEscapesKeepTheirOwnRules(): void
    {
        $characters = "\x7f\u{0080}\u{0085}\u{009f}\u{feff}\u{fffe}\u{ffff}";

        foreach (["'", '"'] as $quote) {
            $document = Yaml::parseDocument($quote . $characters . $quote);
            $document->throwIfInvalid();
            $this->assertSame($characters, $document->value->value);

            $invalid = Yaml::parseDocument($quote . "a\0b" . $quote);
            $this->assertSame(['INVALID_CHARACTER'], array_column($invalid->errors, 'code'));
            $this->assertSame([2, 3], $invalid->errors[0]->range);
            $this->assertSame("a\0b", $invalid->value->value);
        }

        $escaped = Yaml::parseDocument('"\u0000\u001f\u007f\uFFFE\uFFFF"');
        $escaped->throwIfInvalid();
        $this->assertSame("\0\x1f\x7f\u{fffe}\u{ffff}", $escaped->value->value);
    }

    public function testDistinguishesStreamPrefixBomsFromDocumentContent(): void
    {
        $invalid = Yaml::parseDocument("- |\n  \u{feff}\n");
        $this->assertSame(['INVALID_CHARACTER'], array_column($invalid->errors, 'code'));
        $this->assertSame([6, 9], $invalid->errors[0]->range);

        $stream = Yaml::parseDocuments("...\n\u{feff}# c\n--- x");
        $stream->throwIfInvalid();
        $this->assertCount(1, $stream);
        $this->assertSame('x', $stream->documents[0]->value->value);
        $this->assertSame(' c', $stream->documents[0]->commentBefore);
    }

    public function testCharacterErrorsUseNormalizedEncodingRanges(): void
    {
        $source = "\u{feff}key: a\u{009f}b\n";

        foreach (['UTF-16BE', 'UTF-16LE', 'UTF-32BE', 'UTF-32LE'] as $encoding) {
            $document = Yaml::parseDocument(mb_convert_encoding($source, $encoding, 'UTF-8'));
            $this->assertSame(['INVALID_CHARACTER'], array_column($document->errors, 'code'));
            $this->assertSame([9, 11], $document->errors[0]->range);
            $this->assertSame(8, $document->errors[0]->position->column);
        }
    }

    public function testLowLevelScalarResolutionRejectsInvalidCharactersWithoutChangingTokens(): void
    {
        foreach (["'a\0b'", "|\n  a\0b\n"] as $source) {
            $tokens = iterator_to_array((new Parser)->parse($source));
            $scalar = $tokens[0]->value;
            $errors = [];
            $result = $scalar->resolve(onError: function (Diagnostic $error) use (&$errors): void {
                $errors[] = $error;
            });
            $this->assertSame(['INVALID_CHARACTER'], array_column($errors, 'code'));
            $this->assertStringContainsString("a\0b", $result['value']);
            $this->assertSame($source, $scalar->toSource());

            try {
                $scalar->resolve();
            } catch (ParseException $exception) {
                $this->assertSame('INVALID_CHARACTER', $exception->diagnostic->code);

                continue;
            }

            $this->fail('Scalar resolution accepted a forbidden character.');
        }
    }
}
