<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Xmlable;
use InvalidArgumentException;
use SimpleXMLElement;

use function is_array;
use function is_numeric;
use function simplexml_load_string;
use function trim;

class Xml
{
    /**
     * Convert the given data to an XML string.
     */
    public static function toXml(mixed $data, ?SimpleXMLElement $parentNode = null, string $root = 'root'): string
    {
        if ($data instanceof Xmlable) {
            return (string) $data;
        }

        $data = $data instanceof Arrayable ? $data->toArray() : (array) $data;
        $xml = $parentNode ?? new SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?>' . "<{$root}></{$root}>");

        self::appendChildren($xml, $data);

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
