<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Hypervel\Yaml\Cst\BlockCollection;
use Hypervel\Yaml\Cst\FlowCollection;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Schema\Tags\MappingTag;

use function array_slice;
use function array_unshift;
use function count;
use function str_starts_with;
use function strlen;
use function substr;

class FlowCollectionComposer
{
    /**
     * Compose flow values and pairs while preserving comments and delimiter diagnostics.
     *
     * @return array{int, int, int} the collection's range
     */
    public static function compose(NodeComposer $composer, FlowCollection $token, Mapping|Sequence $collection, int $depth): array
    {
        $mapping = $collection instanceof Mapping;
        $name = $mapping ? 'flow mapping' : 'flow sequence';
        $collection->flow = true;
        $offset = $token->offset + strlen($token->start->source);
        $previousValue = null;
        $lastIndex = count($token->items) - 1;

        foreach ($token->items as $index => $item) {
            $properties = NodeProperties::resolve(
                $item->start,
                TokenType::ExplicitKeyIndicator,
                $item->key ?? $item->separator[0] ?? null,
                $offset,
                $token->indent,
                flow: true,
                onError: $composer->onError,
            );

            if ($properties->found === null) {
                if ($properties->anchor === null && $properties->tag === null && $item->separator === null && $item->value === null) {
                    if ($index === 0 && $properties->comma !== null) {
                        $composer->error($properties->comma, 'UNEXPECTED_TOKEN', "Unexpected comma in {$name}.");
                    } elseif ($index < $lastIndex) {
                        $composer->error($properties->start, 'UNEXPECTED_TOKEN', "Unexpected empty item in {$name}.");
                    }

                    if ($properties->comment !== '') {
                        $collection->comment = ($collection->comment === null ? '' : $collection->comment . "\n") . $properties->comment;
                    }

                    $offset = $properties->end;
                    continue;
                }

                if (! $mapping && $composer->options->strict && NodeComposer::containsNewline($item->key)) {
                    $composer->error($item->key, 'MULTILINE_IMPLICIT_KEY', 'Implicit keys in flow sequence pairs must be on a single line.');
                }
            }

            if ($index === 0) {
                if ($properties->comma !== null) {
                    $composer->error($properties->comma, 'UNEXPECTED_TOKEN', "Unexpected comma in {$name}.");
                }
            } else {
                if ($properties->comma === null) {
                    $composer->error($properties->start, 'MISSING_CHAR', "Missing comma between {$name} items.");
                }

                if ($properties->comment !== '' && $previousValue !== null) {
                    foreach ($item->start as $start) {
                        if ($start->type === TokenType::Comma || $start->type === TokenType::Space) {
                            continue;
                        }

                        if ($start->type === TokenType::Comment) {
                            $comment = substr($start->source, 1);
                            $comment = $comment === '' ? ' ' : $comment;
                            $previousValue->comment = ($previousValue->comment === null ? '' : $previousValue->comment . "\n") . $comment;
                            $properties->comment = substr($properties->comment, strlen($comment));

                            if (str_starts_with($properties->comment, "\r\n")) {
                                $properties->comment = substr($properties->comment, 2);
                            } elseif (str_starts_with($properties->comment, "\r") || str_starts_with($properties->comment, "\n")) {
                                $properties->comment = substr($properties->comment, 1);
                            }
                        }

                        break;
                    }
                }
            }

            if ($collection instanceof Sequence && $item->separator === null && $properties->found === null) {
                $valueNode = $item->value === null
                    ? $composer->empty($properties->end, [], $properties, $depth + 1)
                    : $composer->compose($item->value, $properties, $depth + 1);
                $collection->push($valueNode);
                $previousValue = $valueNode;
                $offset = $valueNode->range[2];

                if ($item->value instanceof BlockCollection) {
                    $composer->error($valueNode, 'BLOCK_IN_FLOW', 'Block collections are not allowed inside flow collections.');
                }

                continue;
            }

            $pairDepth = $depth;

            if ($collection instanceof Mapping) {
                $pairMapping = $collection;
            } else {
                // A flow sequence pair has a real mapping parent in the representation graph.
                $composer->reserve($properties->end, ++$pairDepth);
                $pairMapping = new Mapping($composer->schema, [], new MappingTag);
                $pairMapping->flow = true;
            }

            $keyNode = $item->key === null
                ? $composer->empty($properties->end, $item->start, $properties, $pairDepth + 1, atKey: true)
                : $composer->compose($item->key, $properties, $pairDepth + 1, atKey: true);

            if ($item->key instanceof BlockCollection) {
                $composer->error($keyNode, 'BLOCK_IN_FLOW', 'Block collections are not allowed inside flow collections.');
            }

            $valueProperties = NodeProperties::resolve(
                $item->separator ?? [],
                TokenType::MapValueIndicator,
                $item->value,
                $keyNode->range[2],
                $token->indent,
                flow: true,
                onError: $composer->onError,
            );

            if ($valueProperties->found !== null) {
                if (! $mapping && $properties->found === null && $composer->options->strict) {
                    foreach ($item->separator ?? [] as $separator) {
                        if ($separator === $valueProperties->found) {
                            break;
                        }

                        if ($separator->type === TokenType::Newline) {
                            $composer->error($separator, 'MULTILINE_IMPLICIT_KEY', 'Implicit keys in flow sequence pairs must be on a single line.');
                            break;
                        }
                    }

                    $composer->checkKeyLength($properties->start, $valueProperties->found);
                }
            } elseif ($item->value !== null) {
                if ($item->value instanceof SourceToken && str_starts_with($item->value->source, ':')) {
                    $composer->error($item->value, 'MISSING_CHAR', "Missing space after : in {$name}.");
                } else {
                    $composer->error($valueProperties->start, 'MISSING_CHAR', "Missing comma or : between {$name} items.");
                }
            }

            if ($item->value !== null) {
                $valueNode = $composer->compose($item->value, $valueProperties, $pairDepth + 1);

                if ($item->value instanceof BlockCollection) {
                    $composer->error($valueNode, 'BLOCK_IN_FLOW', 'Block collections are not allowed inside flow collections.');
                }
            } elseif ($valueProperties->found !== null) {
                $valueNode = $composer->empty($valueProperties->end, $item->separator ?? [], $valueProperties, $pairDepth + 1);
            } else {
                if ($valueProperties->comment !== '') {
                    $keyNode->comment = ($keyNode->comment === null ? '' : $keyNode->comment . "\n") . $valueProperties->comment;
                }

                $valueNode = $composer->empty($valueProperties->end, [], new NodeProperties($valueProperties->end, $valueProperties->end), $pairDepth + 1);
            }

            $composer->appendPair($pairMapping, $keyNode, $valueNode, $item);

            if ($collection instanceof Sequence) {
                $pairMapping->range = [$keyNode->range[0], $valueNode->range[1], $valueNode->range[2]];
                $collection->push($pairMapping);
            }

            $previousValue = $valueNode;
            $offset = $valueNode->range[2];
        }

        $expectedEnd = $mapping ? '}' : ']';
        $closing = $token->end[0] ?? null;
        $trailing = array_slice($token->end, 1);
        $valueEnd = $offset;

        if ($closing?->source === $expectedEnd) {
            $valueEnd = $closing->offset + 1;
        } else {
            $message = $depth === 1
                ? "The {$name} must end with {$expectedEnd}."
                : "The {$name} must be sufficiently indented and end with {$expectedEnd}.";
            $composer->error($offset, $depth === 1 ? 'MISSING_CHAR' : 'BAD_INDENT', $message);

            if ($closing !== null && strlen($closing->source) !== 1) {
                array_unshift($trailing, $closing);
            }
        }

        $end = EndResolver::resolve($trailing, $valueEnd, $composer->options->strict, $composer->onError);

        if ($end['comment'] !== '') {
            $collection->comment = ($collection->comment === null ? '' : $collection->comment . "\n") . $end['comment'];
        }

        return $collection->range = [$token->offset, $valueEnd, $end['offset']];
    }
}
