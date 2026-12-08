<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Yaml;

use function mb_check_encoding;
use function str_repeat;
use function strlen;
use function substr;

class DiagnosticTest extends TestCase
{
    public function testAddsContextWithoutChangingTheBareMessage(): void
    {
        $source = "\n\t\u{00e9}: bad";
        $counter = new LineCounter;
        $counter->addNewLine(1);
        $original = new Diagnostic('TAG_RESOLVE_FAILED', 'Invalid value', [6, 9], Severity::Warning);
        $diagnostic = $original->withSource($source, $counter);

        $this->assertNull($original->position);
        $this->assertSame(Severity::Warning, $diagnostic->severity);
        $this->assertSame('Invalid value', $diagnostic->message);
        $this->assertSame("Invalid value at line 2, column 5:\n\n \u{00e9}: bad\n    ^", $diagnostic->describe());
        $this->assertSame(8, $diagnostic->endPosition->column);

        $exception = new ParseException($diagnostic);
        $this->assertSame($diagnostic, $exception->diagnostic);
        $this->assertSame(0, $exception->getCode());
        $this->assertSame($diagnostic->describe(), $exception->getMessage());
    }

    public function testLongUnicodeLinesProduceBoundedValidExcerpts(): void
    {
        $source = str_repeat("\u{1f680}", 10000) . '!';
        $diagnostic = (new Diagnostic('UNEXPECTED_TOKEN', 'Unexpected token', [40000, 40001]))
            ->withSource($source, new LineCounter);

        $this->assertSame(10001, $diagnostic->position->column);
        $this->assertTrue(mb_check_encoding($diagnostic->excerpt, 'UTF-8'));
        $this->assertLessThanOrEqual(242, strlen($diagnostic->excerpt));
        $this->assertStringContainsString('!', $diagnostic->excerpt);
        $this->assertStringEndsWith('^', $diagnostic->excerpt);
    }

    public function testEndOfInputAndLocationlessDiagnostics(): void
    {
        $counter = new LineCounter;
        $counter->addNewLine(2);
        $diagnostic = (new Diagnostic('MISSING_CHAR', 'Expected value', [2, 2]))
            ->withSource("a\n", $counter);

        $this->assertSame("Expected value at line 2, column 1:\n\n\n^", $diagnostic->describe());

        $diagnostic = new Diagnostic('INVALID_ENCODING', 'Invalid encoding');
        $this->assertSame($diagnostic, $diagnostic->withSource('', new LineCounter));
        $this->assertSame('Invalid encoding', $diagnostic->describe());
    }

    public function testStrayFlowOpenerBeforeEofReportsUnexpectedTokenAtTheOpener(): void
    {
        $source = "a: 🚀\nb: '🚀' [bad\n";
        $document = Yaml::parseDocument($source);

        $this->assertNotEmpty($document->errors);
        $this->assertSame('UNEXPECTED_TOKEN', $document->errors[0]->code);
        $this->assertSame([18, 19], $document->errors[0]->range);
        $this->assertSame('[', substr($source, $document->errors[0]->range[0], $document->errors[0]->range[1] - $document->errors[0]->range[0]));
        $this->assertSame(2, $document->errors[0]->position?->line);
        $this->assertSame(8, $document->errors[0]->position?->column);
        $this->assertSame(9, $document->errors[0]->position?->utf16Column);
    }
}
