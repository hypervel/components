<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Closure;
use Generator;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Parsing\Lexer;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use LogicException;

use function array_last;
use function array_pop;
use function array_splice;
use function count;
use function in_array;
use function str_starts_with;
use function strcspn;
use function strlen;

class Parser
{
    protected bool $atNewLine = true;

    protected bool $atScalar = false;

    protected int $indent = 0;

    protected int $offset = 0;

    protected bool $onKeyLine = false;

    /** @var list<Token> */
    protected array $stack = [];

    protected string $source = '';

    protected TokenType $type;

    /** @var list<Token> */
    protected array $tokens = [];

    protected int $nodeCount = 0;

    /**
     * Create a parser for one UTF-8 source stream.
     *
     * @param null|Closure(int): void $onNewLine receive each byte offset following a physical line break
     */
    public function __construct(
        protected readonly ?Closure $onNewLine = null,
        protected readonly int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
        protected readonly ?int $maxNodes = null,
    ) {
        if ($maxDepth < 1 || ($maxNodes !== null && $maxNodes < 0)) {
            throw new InvalidArgumentException('The depth limit must be positive and the node limit must be nonnegative.');
        }
    }

    /**
     * Yield completed concrete syntax tokens from a UTF-8 source stream.
     *
     * The generator retains its last yielded token until the next yield.
     * Use next() and end() to release completed documents before parsing more input.
     *
     * @return Generator<int, Token>
     */
    public function parse(string $source): Generator
    {
        foreach (Lexer::lex($source) as $lexeme) {
            foreach ($this->next($lexeme) as $token) {
                yield $token;
            }
        }

        foreach ($this->end() as $token) {
            yield $token;
        }
    }

    /**
     * Consume one lexeme and return only newly completed syntax tokens.
     *
     * @return list<Token>
     */
    public function next(string $source): array
    {
        $this->source = $source;

        if ($this->atScalar) {
            $this->recordLineStarts();
            $this->atScalar = false;
            $this->step();
            $this->offset += strlen($source);

            return $this->drain();
        }

        $type = TokenType::fromLexeme($source);

        if ($type === null) {
            $this->pop(new ErrorToken($this->offset, $source, "Not a YAML token: {$source}"));
            $this->offset += strlen($source);
        } elseif ($type === TokenType::Scalar) {
            $this->atNewLine = false;
            $this->atScalar = true;
            $this->type = TokenType::Scalar;
        } else {
            $this->type = $type;

            if ($type === TokenType::SingleQuotedScalar || $type === TokenType::DoubleQuotedScalar) {
                $this->recordLineStarts();
            }

            $this->step();

            switch ($type) {
                case TokenType::Newline:
                    $this->atNewLine = true;
                    $this->indent = 0;

                    if ($this->onNewLine !== null) {
                        ($this->onNewLine)($this->offset + strlen($source));
                    }
                    break;
                case TokenType::Space:
                    if ($this->atNewLine && str_starts_with($source, ' ')) {
                        $this->indent += strlen($source);
                    }
                    break;
                case TokenType::ExplicitKeyIndicator:
                case TokenType::MapValueIndicator:
                case TokenType::SequenceItemIndicator:
                    if ($this->atNewLine) {
                        $this->indent += strlen($source);
                    }
                    break;
                case TokenType::DocumentMode:
                case TokenType::FlowErrorEnd:
                    return $this->drain();
                default:
                    $this->atNewLine = false;
            }

            $this->offset += strlen($source);
        }

        return $this->drain();
    }

    /**
     * Complete the remaining constructions at the end of the source stream.
     *
     * @return list<Token>
     */
    public function end(): array
    {
        while ($this->stack !== []) {
            $this->pop();
        }

        $this->source = '';

        return $this->drain();
    }

    /**
     * Release completed tokens to the caller.
     *
     * @return list<Token>
     */
    protected function drain(): array
    {
        $tokens = $this->tokens;
        $this->tokens = [];

        return $tokens;
    }

    /**
     * Capture the current lexeme and its source position.
     */
    protected function sourceToken(): SourceToken
    {
        return new SourceToken($this->type, $this->offset, $this->indent, $this->source);
    }

    /**
     * Process the current lexeme in its enclosing construction.
     */
    protected function step(): void
    {
        $top = $this->peek();

        // FlowErrorEnd is a zero-width lexer signal; unwind any active flow frame (including recovery frames above it) or consume it directly.
        if ($this->type === TokenType::FlowErrorEnd) {
            $flowIndex = null;

            foreach ($this->stack as $index => $frame) {
                if ($frame instanceof FlowCollection) {
                    $flowIndex = $index;

                    break;
                }
            }

            if ($flowIndex !== null) {
                while (count($this->stack) > $flowIndex) {
                    $this->pop();
                }
            }

            return;
        }

        if ($this->type === TokenType::DocumentEnd && ! $top instanceof DocumentEnd) {
            while ($this->stack !== []) {
                $this->pop();
            }

            $this->push(new DocumentEnd($this->offset, $this->source));

            return;
        }

        if ($top === null) {
            $token = $this->stream();

            if ($token !== null) {
                $this->tokens[] = $token;
            }

            return;
        }

        /** @var BlockCollection|BlockScalar|Document|DocumentEnd|FlowCollection|FlowScalar $top */
        match (true) {
            $top instanceof Document => $this->document($top),
            $top instanceof FlowScalar => $this->scalar($top),
            $top instanceof BlockScalar => $this->blockScalar($top),
            $top instanceof BlockCollection => $top->type === TokenType::BlockMap
                ? $this->blockMap($top)
                : $this->blockSequence($top),
            $top instanceof FlowCollection => $this->flowCollection($top),
            $top instanceof DocumentEnd => $this->documentEnd($top),
        };
    }

    /**
     * Find a construction by its distance from the top of the stack.
     */
    protected function peek(int $distance = 1): ?Token
    {
        return $this->stack[count($this->stack) - $distance] ?? null;
    }

    /**
     * Push a construction within the parser's open-depth limit.
     */
    protected function push(Token $token): void
    {
        // The bottom document wrapper is not a document value node.
        if (count($this->stack) > $this->maxDepth) {
            throw new ParseException(new Diagnostic('DEPTH_LIMIT_EXCEEDED', 'The YAML nesting depth exceeds the configured limit.', [$token->offset, $token->offset]));
        }

        $this->stack[] = $token;
    }

    /**
     * Reserve one value-node allocation within the stream's node limit.
     */
    protected function countNode(): void
    {
        if ($this->maxNodes !== null && ++$this->nodeCount > $this->maxNodes) {
            throw new ParseException(new Diagnostic('NODE_LIMIT_EXCEEDED', 'The YAML node count exceeds the configured limit.', [$this->offset, $this->offset]));
        }
    }

    /**
     * Charge completed empty entries before the parser buffers another sibling.
     */
    private function appendItem(Collection $collection, CollectionItem $item): void
    {
        if ($this->maxNodes !== null) {
            $this->countEmptyItem($collection);
        }

        $collection->items[] = $item;
    }

    /**
     * Nonempty entries already paid for a child token. Composition counts the exact representation.
     */
    private function countEmptyItem(Collection $collection): void
    {
        $item = $collection->items[count($collection->items) - 1] ?? null;

        if ($item === null || $item->key !== null || $item->value !== null) {
            return;
        }

        if ($item->explicitKey || $this->includes($item->start, TokenType::ExplicitKeyIndicator)
            || $this->includes($item->separator ?? [], TokenType::MapValueIndicator)) {
            $this->countNode();
            $this->countNode();
        } elseif ($this->includes($item->start, TokenType::SequenceItemIndicator)
            || $this->includes($item->start, TokenType::Tag) || $this->includes($item->start, TokenType::Anchor)) {
            $this->countNode();
        }
    }

    /**
     * Attach a completed construction or syntax error to its parent.
     */
    protected function pop(?Token $token = null): void
    {
        if ($token === null) {
            $token = array_pop($this->stack);

            if ($this->maxNodes !== null && $token instanceof Collection) {
                $this->countEmptyItem($token);
            }
        }

        if ($token === null) {
            throw new LogicException('The parser cannot complete an empty stack.');
        }

        if ($this->stack === []) {
            $this->tokens[] = $token;

            return;
        }

        $top = $this->peek();

        if ($token instanceof BlockScalar) {
            // Block scalars use their parent's indentation, not their header's.
            $token->indent = $top instanceof Collection ? $top->indent : 0;
        } elseif ($token instanceof FlowCollection && $top instanceof Document) {
            $token->indent = 0;
        }

        if ($token instanceof FlowCollection) {
            $this->normalizeFlowSequenceItems($token);
        }

        if ($top instanceof Document) {
            $top->value = $token;
        } elseif ($top instanceof BlockScalar) {
            $top->properties[] = $token;
        } elseif ($top instanceof BlockCollection && $top->type === TokenType::BlockMap) {
            /** @var CollectionItem $item A block collection on the stack has an item. */
            $item = array_last($top->items);

            if ($item->value !== null) {
                $top->items[] = new CollectionItem(key: $token, separator: []);
                $this->onKeyLine = true;

                return;
            }
            if ($item->separator !== null) {
                $item->value = $token;
            } else {
                $item->key = $token;
                $item->separator = [];
                $this->onKeyLine = ! $item->explicitKey;

                return;
            }
        } elseif ($top instanceof BlockCollection) {
            /** @var CollectionItem $item A block collection on the stack has an item. */
            $item = array_last($top->items);

            if ($item->value !== null) {
                $top->items[] = new CollectionItem(value: $token);
            } else {
                $item->value = $token;
            }
        } elseif ($top instanceof FlowCollection) {
            $item = $top->items[count($top->items) - 1] ?? null;

            if ($item === null || $item->value !== null) {
                $top->items[] = new CollectionItem(key: $token, separator: []);
            } elseif ($item->separator !== null) {
                $item->value = $token;
            } else {
                $item->key = $token;
                $item->separator = [];
            }

            return;
        } else {
            $this->pop();
            $this->pop($token);

            return;
        }

        if (($top instanceof Document || $top instanceof BlockCollection) && $token instanceof BlockCollection) {
            $last = $token->items[count($token->items) - 1] ?? null;

            if ($last !== null && $last->separator === null && $last->value === null && $last->start !== []
                && $this->firstNonTrivia($last->start) === -1) {
                foreach ($last->start as $property) {
                    if ($token->indent !== 0 && $property->type === TokenType::Comment && $property->indent >= $token->indent) {
                        return;
                    }
                }

                if ($top instanceof Document) {
                    $top->end = $last->start;
                } else {
                    $top->items[] = new CollectionItem(start: $last->start);
                }

                array_pop($token->items);
            }
        }
    }

    /**
     * Read a directive, document boundary, or stream-level source token.
     */
    protected function stream(): ?Token
    {
        switch ($this->type) {
            case TokenType::DirectiveLine:
                return new Directive($this->offset, $this->source);
            case TokenType::ByteOrderMark:
            case TokenType::Space:
            case TokenType::Comment:
            case TokenType::Newline:
                return $this->sourceToken();
            case TokenType::DocumentMode:
            case TokenType::DocumentStart:
                $document = new Document($this->offset);

                if ($this->type === TokenType::DocumentStart) {
                    $document->start[] = $this->sourceToken();
                }

                $this->push($document);

                return null;
            default:
                return new ErrorToken($this->offset, $this->source, "Unexpected {$this->type->value} token in YAML stream");
        }
    }

    /**
     * Read a document's leading properties and root value.
     */
    protected function document(Document $document): void
    {
        if ($document->value !== null) {
            $this->lineEnd($document);

            return;
        }

        switch ($this->type) {
            case TokenType::DocumentStart:
                if ($this->firstNonTrivia($document->start) !== -1) {
                    $this->pop();
                    $this->step();
                } else {
                    $document->start[] = $this->sourceToken();
                }

                return;
            case TokenType::Anchor:
            case TokenType::Tag:
            case TokenType::Space:
            case TokenType::Comment:
            case TokenType::Newline:
                $document->start[] = $this->sourceToken();

                return;
        }

        $value = $this->startBlockValue($document);

        if ($value !== null) {
            $this->push($value);
        } else {
            $document->start[] = $this->sourceToken();
        }
    }

    /**
     * Complete a flow scalar or promote it to a block mapping key.
     */
    protected function scalar(FlowScalar $scalar): void
    {
        if ($this->type !== TokenType::MapValueIndicator) {
            $this->lineEnd($scalar);

            return;
        }

        // @phpstan-ignore argument.type (a scalar or flow collection on the stack has a parent)
        $start = $this->takeKeyProperties($this->peek(2));
        $separator = $scalar->end;
        $separator[] = $this->sourceToken();
        $scalar->end = [];
        $map = $this->createBlockMap($scalar->offset, $scalar->indent, [new CollectionItem($start, $scalar, $separator)]);
        $this->onKeyLine = true;
        array_pop($this->stack);
        $this->stack[] = $map;
    }

    /**
     * Read the block scalar's header trivia and body.
     */
    protected function blockScalar(BlockScalar $scalar): void
    {
        switch ($this->type) {
            case TokenType::Space:
            case TokenType::Comment:
            case TokenType::Newline:
                $scalar->properties[] = $this->sourceToken();

                return;
            case TokenType::Scalar:
                $scalar->source = $this->source;
                $this->atNewLine = true;
                $this->indent = 0;
                $this->pop();
                break;
            default:
                $this->pop();
                $this->step();
        }
    }

    /**
     * Read a block mapping's keys, separators, values, and source properties.
     */
    protected function blockMap(BlockCollection $map): void
    {
        /** @var CollectionItem $item A block collection on the stack has an item. */
        $item = array_last($map->items);

        switch ($this->type) {
            case TokenType::Newline:
                $this->onKeyLine = false;

                if ($item->value !== null) {
                    if (($item->value instanceof FlowScalar || $item->value instanceof FlowCollection)
                        && ($item->value->end[count($item->value->end) - 1] ?? null)?->type === TokenType::Comment) {
                        $item->value->end[] = $this->sourceToken();
                    } else {
                        $map->items[] = new CollectionItem(start: [$this->sourceToken()]);
                    }
                } elseif ($item->separator !== null) {
                    $item->separator[] = $this->sourceToken();
                } else {
                    $item->start[] = $this->sourceToken();
                }

                return;
            case TokenType::Space:
            case TokenType::Comment:
                if ($item->value !== null) {
                    $map->items[] = new CollectionItem(start: [$this->sourceToken()]);
                } elseif ($item->separator !== null) {
                    $item->separator[] = $this->sourceToken();
                } elseif (! $this->attachIndentedComment($map, $item)) {
                    $item->start[] = $this->sourceToken();
                }

                return;
        }

        if ($this->indent >= $map->indent) {
            $atMapIndent = ! $this->onKeyLine && $this->indent === $map->indent;
            $atNextItem = $atMapIndent && ($item->separator !== null || $item->explicitKey)
                && $this->type !== TokenType::SequenceItemIndicator;
            $start = [];

            // Move unindented blank lines after an empty value onto the next item.
            if ($atNextItem && $item->separator !== null && $item->value === null) {
                $newlines = [];

                foreach ($item->separator as $index => $property) {
                    if ($property->type === TokenType::Newline) {
                        $newlines[] = $index;
                    } elseif ($property->type === TokenType::Comment) {
                        if ($property->indent > $map->indent) {
                            $newlines = [];
                        }
                    } elseif ($property->type !== TokenType::Space) {
                        $newlines = [];
                    }
                }

                if (count($newlines) >= 2) {
                    $start = array_splice($item->separator, $newlines[1]);
                }
            }

            switch ($this->type) {
                case TokenType::Anchor:
                case TokenType::Tag:
                    if ($atNextItem || $item->value !== null) {
                        $start[] = $this->sourceToken();
                        $this->appendItem($map, new CollectionItem(start: $start));
                        $this->onKeyLine = true;
                    } elseif ($item->separator !== null) {
                        $item->separator[] = $this->sourceToken();
                    } else {
                        $item->start[] = $this->sourceToken();
                    }

                    return;
                case TokenType::ExplicitKeyIndicator:
                    if ($item->separator === null && ! $item->explicitKey) {
                        $item->start[] = $this->sourceToken();
                        $item->explicitKey = true;
                    } elseif ($atNextItem || $item->value !== null) {
                        $start[] = $this->sourceToken();
                        $this->appendItem($map, new CollectionItem(start: $start, explicitKey: true));
                    } else {
                        $this->push($this->createBlockMap($this->offset, $this->indent, [new CollectionItem(start: [$this->sourceToken()], explicitKey: true)]));
                    }

                    $this->onKeyLine = true;

                    return;
                case TokenType::MapValueIndicator:
                    if ($item->explicitKey) {
                        if ($item->separator === null) {
                            if ($this->includes($item->start, TokenType::Newline)) {
                                $item->key = null;
                                $item->separator = [$this->sourceToken()];
                            } else {
                                $keyStart = $this->takeStartProperties($item->start);
                                $this->push($this->createBlockMap($this->offset, $this->indent, [new CollectionItem($keyStart, separator: [$this->sourceToken()])]));
                            }
                        } elseif ($item->value !== null) {
                            $map->items[] = new CollectionItem(separator: [$this->sourceToken()]);
                        } elseif ($this->includes($item->separator, TokenType::MapValueIndicator)) {
                            $this->push($this->createBlockMap($this->offset, $this->indent, [new CollectionItem($start, separator: [$this->sourceToken()])]));
                        } elseif (($item->key instanceof FlowScalar || $item->key instanceof FlowCollection)
                            && ! $this->includes($item->separator, TokenType::Newline)) {
                            $keyStart = $this->takeStartProperties($item->start);
                            $key = $item->key;
                            $separator = $item->separator;
                            $separator[] = $this->sourceToken();
                            $item->key = null;
                            $item->separator = null;
                            $this->push($this->createBlockMap($this->offset, $this->indent, [new CollectionItem($keyStart, $key, $separator)]));
                        } else {
                            foreach ($start as $property) {
                                $item->separator[] = $property;
                            }

                            $item->separator[] = $this->sourceToken();
                        }
                    } elseif ($item->separator === null) {
                        $item->key = null;
                        $item->separator = [$this->sourceToken()];
                    } elseif ($item->value !== null || $atNextItem) {
                        $this->appendItem($map, new CollectionItem($start, separator: [$this->sourceToken()]));
                    } elseif ($this->includes($item->separator, TokenType::MapValueIndicator)) {
                        $this->push($this->createBlockMap($this->offset, $this->indent, [new CollectionItem(separator: [$this->sourceToken()])]));
                    } else {
                        $item->separator[] = $this->sourceToken();
                    }

                    $this->onKeyLine = true;

                    return;
                case TokenType::Alias:
                case TokenType::Scalar:
                case TokenType::SingleQuotedScalar:
                case TokenType::DoubleQuotedScalar:
                    $scalar = $this->flowScalar();

                    if ($atNextItem || $item->value !== null) {
                        $this->appendItem($map, new CollectionItem($start, $scalar, []));
                        $this->onKeyLine = true;
                    } elseif ($item->separator !== null) {
                        $this->push($scalar);
                    } else {
                        $item->key = $scalar;
                        $item->separator = [];
                        $this->onKeyLine = true;
                    }

                    return;
                default:
                    $value = $this->startBlockValue($map);

                    if ($value !== null) {
                        if ($value->type === TokenType::BlockSequence) {
                            if (! $item->explicitKey && $item->separator !== null && ! $this->includes($item->separator, TokenType::Newline)) {
                                $this->pop(new ErrorToken($this->offset, $this->source, 'Unexpected block-seq-ind on same line with key'));

                                return;
                            }
                        } elseif ($atMapIndent && ($item->separator !== null || $item->explicitKey || $start !== [])) {
                            $this->appendItem($map, new CollectionItem(start: $start));
                        }

                        $this->push($value);

                        return;
                    }
            }
        }

        $this->pop();
        $this->step();
    }

    /**
     * Read a block sequence's items and source properties.
     */
    protected function blockSequence(BlockCollection $sequence): void
    {
        /** @var CollectionItem $item A block collection on the stack has an item. */
        $item = array_last($sequence->items);

        switch ($this->type) {
            case TokenType::Newline:
                if ($item->value !== null) {
                    if (($item->value instanceof FlowScalar || $item->value instanceof FlowCollection)
                        && ($item->value->end[count($item->value->end) - 1] ?? null)?->type === TokenType::Comment) {
                        $item->value->end[] = $this->sourceToken();
                    } else {
                        $sequence->items[] = new CollectionItem(start: [$this->sourceToken()]);
                    }
                } else {
                    $item->start[] = $this->sourceToken();
                }

                return;
            case TokenType::Space:
            case TokenType::Comment:
                if ($item->value !== null) {
                    $sequence->items[] = new CollectionItem(start: [$this->sourceToken()]);
                } elseif (! $this->attachIndentedComment($sequence, $item)) {
                    $item->start[] = $this->sourceToken();
                }

                return;
            case TokenType::Anchor:
            case TokenType::Tag:
                if ($item->value !== null || $this->indent <= $sequence->indent) {
                    break;
                }

                $item->start[] = $this->sourceToken();

                return;
            case TokenType::SequenceItemIndicator:
                if ($this->indent !== $sequence->indent) {
                    break;
                }

                if ($item->value !== null || $this->includes($item->start, TokenType::SequenceItemIndicator)) {
                    $this->appendItem($sequence, new CollectionItem(start: [$this->sourceToken()]));
                } else {
                    $item->start[] = $this->sourceToken();
                }

                return;
        }

        if ($this->indent > $sequence->indent) {
            $value = $this->startBlockValue($sequence);

            if ($value !== null) {
                $this->push($value);

                return;
            }
        }

        $this->pop();
        $this->step();
    }

    /**
     * Read flow items and delimiters or promote a completed collection to a key.
     */
    protected function flowCollection(FlowCollection $collection): void
    {
        $item = $collection->items[count($collection->items) - 1] ?? null;

        if ($collection->end === []) {
            switch ($this->type) {
                case TokenType::Comma:
                case TokenType::ExplicitKeyIndicator:
                    if ($item === null || $item->separator !== null) {
                        $this->appendItem($collection, new CollectionItem(start: [$this->sourceToken()]));
                    } else {
                        $item->start[] = $this->sourceToken();
                    }

                    return;
                case TokenType::MapValueIndicator:
                    if ($item === null || $item->value !== null) {
                        $collection->items[] = new CollectionItem(separator: [$this->sourceToken()]);
                    } elseif ($item->separator !== null) {
                        $item->separator[] = $this->sourceToken();
                    } else {
                        $item->key = null;
                        $item->separator = [$this->sourceToken()];
                    }

                    return;
                case TokenType::Space:
                case TokenType::Comment:
                case TokenType::Newline:
                case TokenType::Anchor:
                case TokenType::Tag:
                    if ($item === null || $item->value !== null) {
                        $collection->items[] = new CollectionItem(start: [$this->sourceToken()]);
                    } elseif ($item->separator !== null) {
                        $item->separator[] = $this->sourceToken();
                    } else {
                        $item->start[] = $this->sourceToken();
                    }

                    return;
                case TokenType::Alias:
                case TokenType::Scalar:
                case TokenType::SingleQuotedScalar:
                case TokenType::DoubleQuotedScalar:
                    $scalar = $this->flowScalar();

                    if ($item === null || $item->value !== null) {
                        $collection->items[] = new CollectionItem(key: $scalar, separator: []);
                    } elseif ($item->separator !== null) {
                        $this->push($scalar);
                    } else {
                        $item->key = $scalar;
                        $item->separator = [];
                    }

                    return;
                case TokenType::FlowMapEnd:
                case TokenType::FlowSequenceEnd:
                    $collection->end[] = $this->sourceToken();

                    return;
            }

            $value = $this->startBlockValue($collection);

            if ($value !== null) {
                $this->push($value);
            } else {
                $this->pop();
                $this->step();
            }
        } else {
            $parent = $this->peek(2);

            if ($parent instanceof BlockCollection && $parent->type === TokenType::BlockMap
                && (($this->type === TokenType::MapValueIndicator && $parent->indent === $collection->indent)
                    // @phpstan-ignore property.nonObject (a block collection on the stack has an item)
                    || ($this->type === TokenType::Newline && array_last($parent->items)->separator === null))) {
                $this->pop();
                $this->step();
            } elseif ($this->type === TokenType::MapValueIndicator && ! $parent instanceof FlowCollection) {
                // @phpstan-ignore argument.type (a scalar or flow collection on the stack has a parent)
                $start = $this->takeKeyProperties($parent);
                $this->normalizeFlowSequenceItems($collection);
                $separator = array_splice($collection->end, 1);
                $separator[] = $this->sourceToken();
                $map = $this->createBlockMap($collection->offset, $collection->indent, [new CollectionItem($start, $collection, $separator)]);
                $this->onKeyLine = true;
                array_pop($this->stack);
                $this->stack[] = $map;
            } else {
                $this->lineEnd($collection);
            }
        }
    }

    /**
     * Create a flow scalar within the value-node limit.
     */
    protected function flowScalar(): FlowScalar
    {
        $this->countNode();

        return new FlowScalar($this->type, $this->offset, $this->indent, $this->source);
    }

    /**
     * Start a scalar or collection from the current value token.
     */
    protected function startBlockValue(Token $parent): ?Token
    {
        switch ($this->type) {
            case TokenType::Alias:
            case TokenType::Scalar:
            case TokenType::SingleQuotedScalar:
            case TokenType::DoubleQuotedScalar:
                return $this->flowScalar();
            case TokenType::BlockScalarHeader:
                $this->countNode();

                return new BlockScalar($this->offset, $this->indent, [$this->sourceToken()]);
            case TokenType::FlowMapStart:
            case TokenType::FlowSequenceStart:
                $this->countNode();

                return new FlowCollection($this->offset, $this->indent, $this->sourceToken());
            case TokenType::SequenceItemIndicator:
                $this->countNode();

                return new BlockCollection(TokenType::BlockSequence, $this->offset, $this->indent, [new CollectionItem(start: [$this->sourceToken()])]);
            case TokenType::ExplicitKeyIndicator:
                $this->onKeyLine = true;
                $start = $this->takeKeyProperties($parent);
                $start[] = $this->sourceToken();

                return $this->createBlockMap($this->offset, $this->indent, [new CollectionItem(start: $start, explicitKey: true)]);
            case TokenType::MapValueIndicator:
                $this->onKeyLine = true;
                $start = $this->takeKeyProperties($parent);

                return $this->createBlockMap($this->offset, $this->indent, [new CollectionItem($start, separator: [$this->sourceToken()])]);
            default:
                return null;
        }
    }

    /**
     * Create a block mapping within the value-node limit.
     *
     * @param list<CollectionItem> $items
     */
    protected function createBlockMap(int $offset, int $indent, array $items): BlockCollection
    {
        $this->countNode();

        return new BlockCollection(TokenType::BlockMap, $offset, $indent, $items);
    }

    /**
     * Attach an indented comment to the preceding value when appropriate.
     */
    protected function attachIndentedComment(BlockCollection $collection, CollectionItem $item): bool
    {
        if ($this->type !== TokenType::Comment || $this->indent <= $collection->indent) {
            return false;
        }

        foreach ($item->start as $property) {
            if ($property->type !== TokenType::Newline && $property->type !== TokenType::Space) {
                return false;
            }
        }

        $previous = $collection->items[count($collection->items) - 2]->value ?? null;

        if (! $previous instanceof FlowScalar && ! $previous instanceof FlowCollection) {
            return false;
        }

        foreach ($item->start as $property) {
            $previous->end[] = $property;
        }

        $previous->end[] = $this->sourceToken();
        array_pop($collection->items);

        return true;
    }

    /**
     * Read source trivia after a document-end marker.
     */
    protected function documentEnd(DocumentEnd $document): void
    {
        if ($this->type !== TokenType::DocumentMode) {
            $document->end[] = $this->sourceToken();

            if ($this->type === TokenType::Newline) {
                $this->pop();
            }
        }
    }

    /**
     * Attach trailing source or reprocess a delimiter in the parent construction.
     */
    protected function lineEnd(Document|FlowCollection|FlowScalar $token): void
    {
        switch ($this->type) {
            case TokenType::Comma:
            case TokenType::DocumentStart:
            case TokenType::DocumentEnd:
            case TokenType::FlowSequenceEnd:
            case TokenType::FlowMapEnd:
            case TokenType::MapValueIndicator:
                $this->pop();
                $this->step();
                break;
            default:
                $token->end[] = $this->sourceToken();

                if ($this->type === TokenType::Newline) {
                    $this->onKeyLine = false;
                    $this->pop();
                }
        }
    }

    /**
     * Record physical line starts before syntax recovery can absorb the lexeme.
     */
    protected function recordLineStarts(): void
    {
        if ($this->onNewLine === null) {
            return;
        }

        $length = strlen($this->source);
        $offset = 0;

        while ($offset < $length) {
            $offset += strcspn($this->source, "\r\n", $offset);

            if ($offset >= $length) {
                break;
            }

            if ($this->source[$offset] === "\r" && ($this->source[$offset + 1] ?? '') === "\n") {
                ++$offset;
            }

            ++$offset;
            ($this->onNewLine)($this->offset + $offset);
        }
    }

    /**
     * Move properties belonging to a newly recognized mapping key.
     *
     * @return list<SourceToken>
     */
    protected function takeKeyProperties(Token $parent): array
    {
        if ($parent instanceof Document) {
            return $this->takeStartProperties($parent->start);
        }

        if ($parent instanceof BlockCollection) {
            /** @var CollectionItem $item A block collection on the stack has an item. */
            $item = array_last($parent->items);

            if ($parent->type === TokenType::BlockMap && $item->separator !== null) {
                return $this->takeStartProperties($item->separator);
            }

            return $this->takeStartProperties($item->start);
        }

        return [];
    }

    /**
     * Remove key properties following the last block boundary.
     *
     * @param list<SourceToken> $properties
     * @return list<SourceToken>
     */
    protected function takeStartProperties(array &$properties): array
    {
        $index = count($properties) - 1;

        for (; $index >= 0; --$index) {
            if (in_array($properties[$index]->type, [TokenType::DocumentStart, TokenType::ExplicitKeyIndicator, TokenType::MapValueIndicator, TokenType::SequenceItemIndicator, TokenType::Newline], true)) {
                break;
            }
        }

        while (($properties[++$index] ?? null)?->type === TokenType::Space);

        return array_splice($properties, $index);
    }

    /**
     * Find the first property that is not whitespace or a comment.
     *
     * @param list<SourceToken> $properties
     */
    protected function firstNonTrivia(array $properties): int
    {
        foreach ($properties as $index => $property) {
            if ($property->type !== TokenType::Space && $property->type !== TokenType::Comment && $property->type !== TokenType::Newline) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * Determine whether a source-property list contains a token kind.
     *
     * @param list<SourceToken> $properties
     */
    protected function includes(array $properties, TokenType $type): bool
    {
        foreach ($properties as $property) {
            if ($property->type === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Convert flow-sequence entries without a separator into ordinary values.
     */
    protected function normalizeFlowSequenceItems(FlowCollection $collection): void
    {
        if ($collection->start->type !== TokenType::FlowSequenceStart) {
            return;
        }

        foreach ($collection->items as $item) {
            if ($item->separator !== null && $item->value === null
                && ! $this->includes($item->start, TokenType::ExplicitKeyIndicator)
                && ! $this->includes($item->separator, TokenType::MapValueIndicator)) {
                if ($item->key !== null) {
                    $item->value = $item->key;
                }

                $item->key = null;

                foreach ($item->separator as $property) {
                    if ($item->value instanceof FlowScalar || $item->value instanceof FlowCollection) {
                        $item->value->end[] = $property;
                    } else {
                        $item->start[] = $property;
                    }
                }

                $item->separator = null;
            }
        }
    }
}
