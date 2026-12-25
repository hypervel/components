<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Support\Xml;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\TestWith;

use function simplexml_load_string;

class XmlTest extends TestCase
{
    public function testToArray(): void
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><xml><return_code><![CDATA[SUCCESS]]></return_code><return_msg><![CDATA[OK]]></return_msg></xml>';
        $data = [
            'return_code' => 'SUCCESS',
            'return_msg' => 'OK',
        ];
        $this->assertSame($data, Xml::toArray($xml));
    }

    public function testToArrayException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Syntax error.');

        Xml::toArray('xxxxx');
    }

    public function testToXml(): void
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><xml><return_code><![CDATA[SUCCESS]]></return_code><return_msg><![CDATA[OK]]></return_msg></xml>';
        $data = [
            'return_code' => 'SUCCESS',
            'return_msg' => 'OK',
        ];
        $this->assertSame(Xml::toXml(Xml::toArray($xml), null, 'xml'), Xml::toXml($data, null, 'xml'));
    }

    public function testNestedNumericKeysUseValidElementNames(): void
    {
        $xml = Xml::toXml([
            ['name' => 'first'],
            ['name' => 'second'],
            ['name' => 'A & B'],
        ], root: 'items');

        $this->assertStringContainsString('<item0><name>first</name></item0>', $xml);
        $this->assertStringContainsString('<item1><name>second</name></item1>', $xml);
        $this->assertSame('A & B', Xml::toArray($xml)['item2']['name']);
    }

    #[TestWith(['a><admin>true</admin><x'])]
    #[TestWith(['first name'])]
    #[TestWith(['soap:Body'])]
    #[TestWith(['1st'])]
    #[TestWith([' 1 '])]
    #[TestWith(['+1'])]
    public function testToXmlRejectsAKeyThatIsNotAnElementName(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid XML element name');

        Xml::toXml(['nested' => [$key => 'value']]);
    }

    #[TestWith(['a><admin>true</admin><x'])]
    #[TestWith(['soap:Envelope'])]
    #[TestWith(['1st'])]
    public function testToXmlRejectsARootThatIsNotAnElementName(string $root): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs("Invalid XML element name [{$root}].");

        Xml::toXml(['name' => 'value'], root: $root);
    }

    public function testToXmlKeepsElementNamesWithPunctuationAndNonAsciiLetters(): void
    {
        $xml = Xml::toXml(['first-name.v2' => 'a', '_id' => 'b', '名前' => 'c']);

        $this->assertStringContainsString('<first-name.v2>a</first-name.v2>', $xml);
        $this->assertStringContainsString('<_id>b</_id>', $xml);
        $this->assertStringContainsString('<名前>c</名前>', $xml);
    }

    public function testXmlFailed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Xml::toArray('{"hype');
    }

    public function testToArrayReadsAParsedDocumentWith512JsonContainers(): void
    {
        $expected = [];

        for ($level = 0; $level < 255; ++$level) {
            $expected = ['n' => [['@attributes' => ['a' => '1']], $expected]];
        }

        $this->assertSame($expected, Xml::toArray($this->siblingProjectedXml()));
    }

    public function testToArrayRejectsADocumentWith513JsonContainers(): void
    {
        $xml = $this->siblingProjectedXml('<deep k="v"/>');

        // The extra container needs one more element level than libxml 2.15 parses,
        // so there the parser rejects the document before its JSON is ever built.
        $this->expectException(
            simplexml_load_string($xml, options: LIBXML_NOERROR) === false
                ? InvalidArgumentException::class
                : JsonException::class
        );

        Xml::toArray($xml);
    }

    /**
     * Build a document that projects to 512 nested JSON containers within 256 element levels.
     *
     * Repeated siblings add an array and an object per level, and the attribute adds the last object.
     */
    private function siblingProjectedXml(string $innermost = ''): string
    {
        for ($level = 255; $level >= 1; --$level) {
            $innermost = "<n a=\"1\"/><n>{$innermost}</n>";
        }

        return '<?xml version="1.0" encoding="utf-8"?><root>' . $innermost . '</root>';
    }
}
