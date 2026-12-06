<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Cst;

use Hypervel\Tests\TestCase;
use Hypervel\Tests\Yaml\Fixtures\ConformanceSuite;
use Hypervel\Yaml\Cst\Parser;
use PHPUnit\Framework\Attributes\DataProviderExternal;

use function preg_match_all;
use function strlen;

class ConformanceTest extends TestCase
{
    #[DataProviderExternal(ConformanceSuite::class, 'cases')]
    public function testReconstructsValidAndInvalidSourceAndTracksItsLineStarts(string $directory): void
    {
        $source = file_get_contents($directory . '/in.yaml');
        $actual = '';
        $lineStarts = [0];
        $parser = new Parser(function (int $offset) use (&$lineStarts) {
            $lineStarts[] = $offset;
        });

        foreach ($parser->parse($source) as $token) {
            $actual .= $token->toSource();
        }

        $this->assertSame($source, $actual);

        preg_match_all('/\r\n|\r|\n/', $source, $matches, PREG_OFFSET_CAPTURE);
        $expected = [0];

        foreach ($matches[0] as [$break, $offset]) {
            $expected[] = $offset + strlen($break);
        }

        $this->assertSame($expected, $lineStarts);
    }
}
