<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Xmlable;
use InvalidArgumentException;
use SimpleXMLElement;

use function is_array;
use function is_numeric;
use function preg_match;
use function simplexml_load_string;
use function trim;

class Xml
{
    /**
     * The characters that may start an XML name, without the namespace colon.
     */
    private const string NAME_START_CHARACTERS = 'A-Z_a-z\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{2FF}\x{370}-\x{37D}\x{37F}-\x{1FFF}'
        . '\x{200C}-\x{200D}\x{2070}-\x{218F}\x{2C00}-\x{2FEF}\x{3001}-\x{D7FF}\x{F900}-\x{FDCF}\x{FDF0}-\x{FFFD}\x{10000}-\x{EFFFF}';

    /**
     * The pattern for an XML element name without a namespace prefix.
     */
    private const string ELEMENT_NAME_PATTERN = '/^[' . self::NAME_START_CHARACTERS . ']'
        . '[' . self::NAME_START_CHARACTERS . '\-.0-9\x{B7}\x{300}-\x{36F}\x{203F}-\x{2040}]*$/Du';

    /**
     * Convert the given data to an XML string.
     *
     * @throws InvalidArgumentException
     */
    public static function toXml(mixed $data, ?SimpleXMLElement $parentNode = null, string $root = 'root'): string
    {
        if ($data instanceof Xmlable) {
            return (string) $data;
        }

        $data = $data instanceof Arrayable ? $data->toArray() : (array) $data;

        if ($parentNode === null) {
            self::ensureValidElementName($root);
        }

        $xml = $parentNode ?? new SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?>' . "<{$root}></{$root}>");

        self::appendChildren($xml, $data);

        // @phpstan-ignore argument.type (with a real element and no filename, asXML() returns a string on success)
        return trim($xml->asXML());
    }

    /**
     * Append nested values as child elements.
     *
     * @param array<array-key, mixed> $data
     */
    private static function appendChildren(SimpleXMLElement $xml, array $data): void
    {
        foreach ($data as $key => $value) {
            $key = is_numeric($key) ? 'item' . $key : $key;

            self::ensureValidElementName($key);

            $child = $xml->addChild($key);

            if (is_array($value)) {
                self::appendChildren($child, $value);
            } else {
                // addChild() treats ampersands in its value argument as entity references.
                $child[0] = (string) $value;
            }
        }
    }

    /**
     * Ensure the given name can be used as an XML element name.
     *
     * A name is written into the document as given, so markup in one would add
     * elements, and addChild() silently drops a namespace prefix.
     *
     * @throws InvalidArgumentException
     */
    private static function ensureValidElementName(string $name): void
    {
        if (preg_match(self::ELEMENT_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Invalid XML element name [{$name}].");
        }
    }

    /**
     * Convert the given XML string to an array.
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function toArray(string $xml): array
    {
        $respObject = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NOERROR);

        if ($respObject === false) {
            throw new InvalidArgumentException('Syntax error.');
        }

        return Json::decode(Json::encode($respObject));
    }
}
