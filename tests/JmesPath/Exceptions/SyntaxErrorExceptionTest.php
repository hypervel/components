<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath\Exceptions;

use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function json_decode;

class SyntaxErrorExceptionTest extends TestCase
{
    public function testCreatesWithNoArray(): void
    {
        $e = new SyntaxErrorException(
            'Found comma',
            ['type' => 'comma', 'pos' => 3, 'value' => ','],
            'abc,def'
        );
        $expected = <<<'EOT'
Syntax error at character 3
abc,def
   ^
Found comma
EOT;
        $this->assertStringContainsString($expected, $e->getMessage());
    }

    public function testCreatesWithArray(): void
    {
        $e = new SyntaxErrorException(
            ['dot' => true, 'eof' => true],
            ['type' => 'comma', 'pos' => 3, 'value' => ','],
            'abc,def'
        );
        $expected = <<<'EOT'
Syntax error at character 3
abc,def
   ^
Expected one of the following: dot, eof; found comma ","
EOT;
        $this->assertStringContainsString($expected, $e->getMessage());
    }

    #[DataProvider('tokens')]
    public function testDescribesTheUnexpectedToken(string $type, mixed $value, string $description): void
    {
        $e = new SyntaxErrorException(['dot' => true], ['type' => $type, 'pos' => 0, 'value' => $value], '');

        $this->assertStringEndsWith("Expected one of the following: dot; found {$type} \"{$description}\"", $e->getMessage());
    }

    /**
     * Return decoded tokens and their diagnostic descriptions.
     *
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function tokens(): iterable
    {
        yield 'array' => ['literal', [1], 'array'];
        yield 'object' => ['literal', json_decode('{"a":1}'), 'stdClass'];
        yield 'string' => ['literal', 'def', 'def'];
        yield 'true' => ['literal', true, 'true'];
        yield 'false' => ['literal', false, 'false'];
        yield 'null literal' => ['literal', null, 'null'];
        yield 'end of expression' => ['eof', null, ''];
    }

    public function testDefaultsMissingTokenKeysToEndOfExpression(): void
    {
        $e = new SyntaxErrorException(['comma' => true], ['type' => 'eof'], 'abc');

        $this->assertStringContainsString('Syntax error at character 3', $e->getMessage());
    }
}
