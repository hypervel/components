<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Fixtures;

use Hypervel\Yaml\DocumentStream;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use LogicException;

use function implode;
use function strtr;

class Events
{
    /**
     * Describe parsed syntax without flattening keys or changing anchor names.
     */
    public static function from(DocumentStream $stream): string
    {
        $events = ['+STR'];

        foreach ($stream as $document) {
            $events[] = '+DOC' . ($document->directives->documentStart ? ' ---' : '');
            static::append($events, $document->value);
            $events[] = '-DOC' . ($document->directives->documentEnd ? ' ...' : '');
        }

        $events[] = '-STR';

        return implode("\n", $events) . "\n";
    }

    /**
     * Append representation events using decoded scalar source, not resolved values.
     *
     * @param list<string> $events
     */
    private static function append(array &$events, Node $node): void
    {
        if ($node instanceof Alias) {
            $events[] = '=ALI *' . $node->name;

            return;
        }

        $properties = ($node->anchor === null ? '' : ' &' . $node->anchor)
            . ($node->tag === null ? '' : ' <' . $node->tag . '>');

        if ($node instanceof Mapping) {
            $events[] = ($node->flow ? '+MAP {}' : '+MAP') . $properties;

            foreach ($node->pairs() as $pair) {
                static::append($events, $pair->key);
                static::append($events, $pair->value);
            }

            $events[] = '-MAP';
        } elseif ($node instanceof Sequence) {
            $events[] = ($node->flow ? '+SEQ []' : '+SEQ') . $properties;

            foreach ($node as $item) {
                static::append($events, $item);
            }

            $events[] = '-SEQ';
        } elseif ($node instanceof Scalar) {
            $style = match ($node->style) {
                ScalarStyle::Plain => ':',
                ScalarStyle::SingleQuoted => "'",
                ScalarStyle::DoubleQuoted => '"',
                ScalarStyle::Literal => '|',
                ScalarStyle::Folded => '>',
                default => throw new LogicException('Parsed scalars must have a source style.'),
            };
            $value = strtr($node->source, [
                '\\' => '\\\\', "\0" => '\0', "\x07" => '\a', "\x08" => '\b',
                "\t" => '\t', "\n" => '\n', "\v" => '\v', "\f" => '\f',
                "\r" => '\r', "\x1b" => '\e',
            ]);
            $events[] = '=VAL' . $properties . ' ' . $style . $value;
        } else {
            throw new LogicException('Unexpected parsed node: ' . $node::class);
        }
    }
}
