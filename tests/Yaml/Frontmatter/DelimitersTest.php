<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Frontmatter;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Frontmatter\Delimiters;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class DelimitersTest extends TestCase
{
    public function testDefaultsToTripleDashes(): void
    {
        $delimiters = new Delimiters;

        $this->assertSame('---', $delimiters->open);
        $this->assertSame('---', $delimiters->close);
    }

    public function testSingleArgumentUsesSameClosingDelimiter(): void
    {
        $delimiters = new Delimiters('~~~');

        $this->assertSame('~~~', $delimiters->open);
        $this->assertSame('~~~', $delimiters->close);
    }

    public function testSupportsAsymmetricOpeningAndClosingDelimiters(): void
    {
        $yamlStyle = new Delimiters('---', '...');
        $commentStyle = new Delimiters('/*---', '---*/');

        $this->assertSame('---', $yamlStyle->open);
        $this->assertSame('...', $yamlStyle->close);
        $this->assertSame('/*---', $commentStyle->open);
        $this->assertSame('---*/', $commentStyle->close);
    }

    #[DataProvider('invalidDelimitersProvider')]
    public function testRejectsInvalidDelimiters(string $open, ?string $close, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new Delimiters($open, $close);
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function invalidDelimitersProvider(): array
    {
        return [
            'empty open' => ['', null, 'opening delimiter cannot be empty'],
            'empty close' => ['---', '', 'closing delimiter cannot be empty'],
            'invalid utf8 open' => ["\xFF---", null, 'opening delimiter must be valid UTF-8'],
            'invalid utf8 close' => ['---', "---\xFF", 'closing delimiter must be valid UTF-8'],
            'utf8 bom prefix on open' => ["\xEF\xBB\xBF---", null, 'opening delimiter cannot start with a UTF-8 BOM'],
            'lf in open' => ["---\n", null, 'opening delimiter cannot contain line breaks'],
            'cr in close' => ['---', "---\r", 'closing delimiter cannot contain line breaks'],
            'leading space on open' => [' ---', null, 'opening delimiter cannot have leading or trailing whitespace'],
            'trailing tab on close' => ['---', "---\t", 'closing delimiter cannot have leading or trailing whitespace'],
        ];
    }
}
