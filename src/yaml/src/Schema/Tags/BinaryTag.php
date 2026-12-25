<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Serialization\StringifyContext;

use function base64_decode;
use function base64_encode;
use function chunk_split;
use function max;
use function rtrim;
use function strlen;
use function strtr;

class BinaryTag extends StringTag
{
    /**
     * Return the standard binary tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:binary';
    }

    /**
     * Require explicit selection because PHP strings do not distinguish text from bytes.
     */
    public function identifies(mixed $value): bool
    {
        return false;
    }

    /**
     * Decode a complete base64 value while allowing YAML whitespace and line breaks.
     */
    public function resolve(string $value, ParseContext $context): string
    {
        $encoded = strtr($value, [' ' => '', "\t" => '', "\r" => '', "\n" => '']);
        // Strict native decoding checks characters and padding placement, but accepts missing padding.
        $decoded = strlen($encoded) % 4 === 0 ? base64_decode($encoded, true) : false;

        if ($decoded === false) {
            $context->error('The value is not valid base64-encoded YAML binary data.');

            return $value;
        }

        return $decoded;
    }

    /**
     * Encode bytes as base64 and wrap them through the shared scalar formatter.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        $text = base64_encode($node->value);
        $style = $node->style ?? ScalarStyle::Literal;

        if ($style !== ScalarStyle::DoubleQuoted && $context->options->lineWidth > 0) {
            $width = max(1, $context->options->minContentWidth, $context->options->lineWidth - strlen($context->indent));

            if (strlen($text) > $width) {
                $separator = $style === ScalarStyle::Literal ? "\n" : ' ';
                // @phpstan-ignore argument.type (the width is at least 1)
                $text = rtrim(chunk_split($text, $width, $separator), $separator);
            }
        }

        return $context->string($text, $style, $node->comment);
    }
}
