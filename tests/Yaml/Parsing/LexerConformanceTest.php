<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Tests\Yaml\Fixtures\ConformanceSuite;
use Hypervel\Yaml\Parsing\Lexer;
use PHPUnit\Framework\Attributes\DataProviderExternal;

class LexerConformanceTest extends TestCase
{
    #[DataProviderExternal(ConformanceSuite::class, 'cases')]
    public function testPreservesEverySourceByte(string $directory): void
    {
        $source = file_get_contents($directory . '/in.yaml');
        $actual = '';
        $scalar = false;

        foreach (Lexer::lex($source) as $token) {
            if ($scalar) {
                $actual .= $token;
                $scalar = false;
            } elseif ($token === Lexer::SCALAR) {
                $scalar = true;
            } elseif ($token !== Lexer::DOCUMENT && $token !== Lexer::FLOW_END) {
                $actual .= $token;
            }
        }

        $this->assertFalse($scalar, 'A scalar marker must be followed by its source token.');
        $this->assertSame($source, $actual);
    }
}
