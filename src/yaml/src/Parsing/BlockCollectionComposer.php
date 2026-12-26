<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Hypervel\Yaml\Cst\BlockCollection;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\Collection as CollectionToken;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Sequence;

class BlockCollectionComposer
{
    /**
     * Compose block entries into the collection selected by the document schema.
     *
     * @return array{int, int, int} the collection's range
     */
    public static function compose(NodeComposer $composer, BlockCollection $token, Mapping|Sequence $node, int $depth): array
    {
        return $node instanceof Mapping
            ? self::mapping($composer, $token, $node, $depth)
            : self::sequence($composer, $token, $node, $depth);
    }

    /**
     * Retain mapping keys, values and comments while checking block presentation.
     *
     * @return array{int, int, int}
     */
    private static function mapping(NodeComposer $composer, BlockCollection $token, Mapping $mapping, int $depth): array
    {
        $offset = $token->offset;
        $commentEnd = null;

        foreach ($token->items as $item) {
            $key = $item->key;
            $value = $item->value;
            $keyProperties = NodeProperties::resolve(
                $item->start,
                TokenType::ExplicitKeyIndicator,
                $key ?? $item->separator[0] ?? null,
                $offset,
                $token->indent,
                startOnNewline: true,
                onError: $composer->onError,
            );
            $implicit = $keyProperties->found === null;

            if ($implicit) {
                if ($key?->type === TokenType::BlockSequence) {
                    $composer->error($key, 'BLOCK_AS_IMPLICIT_KEY', 'A block sequence cannot be an implicit mapping key.');
                } elseif (($key instanceof SourceToken || $key instanceof CollectionToken || $key instanceof BlockScalar) && $key->indent !== $token->indent) {
                    $composer->error($key, 'BAD_INDENT', 'Mapping items must start at the same column.');
                }

                if ($keyProperties->anchor === null && $keyProperties->tag === null && $item->separator === null) {
                    $commentEnd = $keyProperties->end;

                    if ($keyProperties->comment !== '') {
                        $mapping->comment = ($mapping->comment === null ? '' : $mapping->comment . "\n") . $keyProperties->comment;
                    }

                    continue;
                }

                if ($keyProperties->newlineAfterProperty !== null || NodeComposer::containsNewline($key)) {
                    $composer->error($key ?? $keyProperties->start, 'MULTILINE_IMPLICIT_KEY', 'Implicit mapping keys must be on a single line.');
                }
            } elseif ($keyProperties->found->indent !== $token->indent) {
                $composer->error($keyProperties->found, 'BAD_INDENT', 'Mapping items must start at the same column.');
            }

            $keyNode = $key === null
                ? $composer->empty($keyProperties->end, $item->start, $keyProperties, $depth + 1, atKey: true)
                : $composer->compose($key, $keyProperties, $depth + 1, atKey: true);
            $composer->checkFlowIndent($token->indent, $key);
            $valueProperties = NodeProperties::resolve(
                $item->separator ?? [],
                TokenType::MapValueIndicator,
                $value,
                $keyNode->range[2],
                $token->indent,
                startOnNewline: $key === null || $key instanceof BlockScalar,
                onError: $composer->onError,
            );
            $offset = $valueProperties->end;

            if ($valueProperties->found !== null) {
                if ($implicit) {
                    if ($value?->type === TokenType::BlockMap && ! $valueProperties->hasNewline) {
                        $composer->error($value, 'BLOCK_AS_IMPLICIT_KEY', 'Nested mappings are not allowed in compact mappings.');
                    }

                    $composer->checkKeyLength($keyProperties->start, $valueProperties->found);
                }

                $valueNode = $value === null
                    ? $composer->empty($offset, $item->separator ?? [], $valueProperties, $depth + 1)
                    : $composer->compose($value, $valueProperties, $depth + 1);
                $composer->checkFlowIndent($token->indent, $value);
                $offset = $valueNode->range[2];
            } else {
                if ($implicit) {
                    $composer->error($keyNode, 'MISSING_CHAR', 'Implicit mapping keys must be followed by a : indicator.');
                }

                if ($valueProperties->comment !== '') {
                    $keyNode->comment = ($keyNode->comment === null ? '' : $keyNode->comment . "\n") . $valueProperties->comment;
                }

                $valueNode = $composer->empty($offset, [], new NodeProperties($offset, $offset), $depth + 1);
            }

            $composer->appendPair($mapping, $keyNode, $valueNode, $item);
        }

        if ($commentEnd !== null && $commentEnd < $offset) {
            $composer->error($commentEnd, 'UNEXPECTED_TOKEN', 'Unexpected content after a trailing mapping comment.');
        }

        return $mapping->range = [$token->offset, $offset, $commentEnd ?? $offset];
    }

    /**
     * Compose block sequence values without treating absent items as missing nodes.
     *
     * @return array{int, int, int}
     */
    private static function sequence(NodeComposer $composer, BlockCollection $token, Sequence $sequence, int $depth): array
    {
        $offset = $token->offset;
        $commentEnd = null;

        foreach ($token->items as $item) {
            $properties = NodeProperties::resolve(
                $item->start,
                TokenType::SequenceItemIndicator,
                $item->value,
                $offset,
                $token->indent,
                startOnNewline: true,
                onError: $composer->onError,
            );

            if ($properties->found === null) {
                if ($properties->anchor !== null || $properties->tag !== null || $item->value !== null) {
                    if ($item->value?->type === TokenType::BlockSequence) {
                        $composer->error($properties->end, 'BAD_INDENT', 'Sequence items must start at the same column.');
                    } else {
                        $composer->error($offset, 'MISSING_CHAR', 'A sequence item must start with a - indicator.');
                    }
                } else {
                    $commentEnd = $properties->end;

                    if ($properties->comment !== '') {
                        $sequence->comment = $properties->comment;
                    }

                    continue;
                }
            }

            $node = $item->value === null
                ? $composer->empty($properties->end, $item->start, $properties, $depth + 1)
                : $composer->compose($item->value, $properties, $depth + 1);
            $composer->checkFlowIndent($token->indent, $item->value);
            $offset = $node->range[2];
            $sequence->push($node);
        }

        return $sequence->range = [$token->offset, $offset, $commentEnd ?? $offset];
    }
}
