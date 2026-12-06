<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Parsing\EndResolver;

class EndResolverTest extends TestCase
{
    public function testJoinsCommentsAndRetainsByteOffsets(): void
    {
        $tokens = [
            new SourceToken(TokenType::Space, 4, 0, ' '),
            new SourceToken(TokenType::Comment, 5, 0, '# café'),
            new SourceToken(TokenType::Newline, 12, 0, "\r\n"),
            new SourceToken(TokenType::Newline, 14, 0, "\r"),
            new SourceToken(TokenType::Comment, 15, 0, '#'),
            new SourceToken(TokenType::Newline, 16, 0, "\n"),
            new SourceToken(TokenType::Comment, 17, 0, '# last'),
            new SourceToken(TokenType::Newline, 23, 0, "\n"),
        ];

        $this->assertSame(['comment' => " café\r\n\r \n last", 'offset' => 24], EndResolver::resolve($tokens, 4));
        $this->assertSame(['comment' => '', 'offset' => 4], EndResolver::resolve([], 4));
    }

    public function testWhitespaceOnlyEndHasNoComment(): void
    {
        $tokens = [
            new SourceToken(TokenType::Space, 1, 0, '  '),
            new SourceToken(TokenType::Newline, 3, 0, "\n"),
        ];

        $this->assertSame(['comment' => '', 'offset' => 4], EndResolver::resolve($tokens, 1));
    }

    public function testMissingSeparationCanBeReportedOrRelaxed(): void
    {
        $tokens = [new SourceToken(TokenType::Comment, 4, 0, '# note')];
        $errors = [];
        $result = EndResolver::resolve($tokens, 4, onError: function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertSame('MISSING_CHAR', $errors[0]->code);
        $this->assertSame([4, 10], $errors[0]->range);
        $this->assertSame(['comment' => ' note', 'offset' => 10], $result);
        $this->assertSame($result, EndResolver::resolve($tokens, 4, strict: false));
    }

    public function testUnexpectedTokensStillFailWhenStrictnessIsDisabled(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected comma at node end.');

        EndResolver::resolve([new SourceToken(TokenType::Comma, 4, 0, ',')], 4, strict: false);
    }
}
