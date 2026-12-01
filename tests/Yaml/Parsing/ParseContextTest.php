<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use RuntimeException;

class ParseContextTest extends TestCase
{
    public function testReportsLocatedDiagnosticsAndOnlyErrorsInvalidateResolution(): void
    {
        $diagnostics = [];
        $schema = Schema::custom([]);
        $context = new ParseContext($schema, range: [4, 9], onError: static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        });

        $this->assertSame($schema, $context->schema);
        $context->warning('The tag uses a deprecated spelling.', 'DEPRECATED_TAG');
        $this->assertFalse($context->failed);
        $context->error('The tag requires an integer.');
        $this->assertTrue($context->failed);
        $this->assertEquals([
            new Diagnostic('DEPRECATED_TAG', 'The tag uses a deprecated spelling.', [4, 9], Severity::Warning),
            new Diagnostic('TAG_RESOLVE_FAILED', 'The tag requires an integer.', [4, 9]),
        ], $diagnostics);
    }

    public function testThrowsLocatedErrorsWhenNoDiagnosticHandlerIsProvided(): void
    {
        $context = new ParseContext(Schema::custom([]), range: [2, 6]);

        try {
            $context->error('Invalid input.');
            $this->fail('Expected invalid tag input to throw.');
        } catch (ParseException $exception) {
            $this->assertEquals(new Diagnostic('TAG_RESOLVE_FAILED', 'Invalid input.', [2, 6]), $exception->diagnostic);
        }
    }

    public function testPropagatesApplicationExceptionsUnchanged(): void
    {
        $exception = new RuntimeException('Application failure.');
        $context = new ParseContext(Schema::custom([]), onError: static function () use ($exception): never {
            throw $exception;
        });

        try {
            $context->warning('Unrecognized tag.');
            $this->fail('Expected the diagnostic handler to throw.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }
}
