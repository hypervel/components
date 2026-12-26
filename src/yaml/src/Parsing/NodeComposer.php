<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Cst\BlockCollection;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Cst\ErrorToken;
use Hypervel\Yaml\Cst\FlowCollection;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Cst\Token;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar as ScalarNode;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use Hypervel\Yaml\Schema\Tags\MappingTag;
use Hypervel\Yaml\Schema\Tags\SequenceTag;
use Hypervel\Yaml\Schema\Tags\UnknownCollectionTag;

use function count;
use function in_array;
use function is_a;
use function is_int;
use function mb_strlen;
use function sprintf;
use function str_ends_with;
use function strcspn;
use function strlen;
use function substr;

class NodeComposer
{
    public private(set) bool $hasAliases = false;

    private readonly ScalarComposer $scalars;

    private readonly KeyComparator $keys;

    /** @var Closure(Diagnostic): void */
    public readonly Closure $onError;

    /**
     * Own one document's composition while carrying the stream's node count forward.
     *
     * @param null|Closure(Diagnostic): void $onError
     */
    public function __construct(
        public readonly Schema $schema,
        private readonly Directives $directives,
        public readonly ParseOptions $options,
        private readonly string $source,
        ?Closure $onError = null,
        public private(set) int $nodeCount = 0,
    ) {
        $this->onError = $onError ?? static function (Diagnostic $diagnostic): void {
            if ($diagnostic->severity === Severity::Error) {
                throw new ParseException($diagnostic);
            }
        };
        $this->scalars = new ScalarComposer($schema, $directives, $options, $this->onError);
        $this->keys = new KeyComparator(maxDepth: $options->maxDepth);
    }

    /**
     * Compose a source node and apply its properties without retaining parser state.
     *
     * @return Node&object{range: array{int, int, int}}
     */
    public function compose(Token $token, NodeProperties $properties, int $depth = 1, bool $atKey = false): Node
    {
        $this->reserve($token->offset, $depth);
        $retainToken = true;

        if ($token instanceof FlowScalar && $token->type === TokenType::Alias) {
            $node = $this->alias($token);

            if ($properties->anchor !== null || $properties->tag !== null) {
                $this->error($token, 'ALIAS_PROPS', 'An alias cannot have an anchor or tag.');
            }
        } elseif ($token instanceof FlowScalar || $token instanceof BlockScalar) {
            $node = $this->scalars->compose($token, $properties->tag, $atKey, $depth === 1);
        } elseif ($token instanceof BlockCollection || $token instanceof FlowCollection) {
            $node = $this->collection($token, $properties, $depth, $atKey);
        } else {
            $this->error($token, 'UNEXPECTED_TOKEN', $token instanceof ErrorToken ? $token->message : "Unexpected {$token->type->value} node.");
            $token = new FlowScalar(TokenType::Scalar, $token->offset, -1, '');
            $node = $this->scalars->compose($token, $properties->tag, $atKey, $depth === 1);
            $retainToken = false;
        }

        if ($atKey && $this->options->stringKeys && ! $node instanceof ScalarNode) {
            $this->error($properties->tag ?? $token, 'NON_STRING_KEY', 'Mapping keys must be scalar strings when stringKeys is enabled.');
        }

        $empty = $token instanceof FlowScalar && $token->type === TokenType::Scalar && $token->source === '';
        $this->decorate($node, $properties, $empty);

        if ($retainToken && $this->options->keepSourceTokens) {
            $node->sourceToken = $token;
        }

        return $node;
    }

    /**
     * Compose an omitted key or value at the useful position before its trailing comment.
     *
     * @param list<SourceToken> $before
     * @return object{range: array{int, int, int}}&ScalarNode
     */
    public function empty(int $offset, array $before, NodeProperties $properties, int $depth, bool $atKey = false): ScalarNode
    {
        $this->reserve($offset, $depth);

        for ($index = count($before) - 1; $index >= 0; --$index) {
            $token = $before[$index];

            if (in_array($token->type, [TokenType::Space, TokenType::Comment, TokenType::Newline], true)) {
                $offset -= strlen($token->source);
                continue;
            }

            while (isset($before[++$index]) && $before[$index]->type === TokenType::Space) {
                $offset += strlen($before[$index]->source);
            }

            break;
        }

        $node = $this->scalars->compose(new FlowScalar(TokenType::Scalar, $offset, -1, ''), $properties->tag, $atKey, $depth === 1);
        $this->decorate($node, $properties, true);

        if ($properties->comment !== '') {
            $node->range[2] = $properties->end;
        }

        return $node;
    }

    /**
     * Enforce semantic depth and node limits before allocating the next value node.
     */
    public function reserve(int $offset, int $depth): void
    {
        if ($depth > $this->options->maxDepth) {
            throw new ParseException(new Diagnostic('DEPTH_LIMIT_EXCEEDED', 'The YAML document exceeds the maximum depth.', [$offset, $offset]));
        }

        if ($this->options->maxNodes !== null && $this->nodeCount >= $this->options->maxNodes) {
            throw new ParseException(new Diagnostic('NODE_LIMIT_EXCEEDED', 'The YAML stream exceeds the maximum node count.', [$offset, $offset]));
        }

        ++$this->nodeCount;
    }

    /**
     * Retain every source entry while reporting duplicate keys at the later occurrence.
     */
    public function appendPair(Mapping $mapping, Node $key, Node $value, CollectionItem $source): void
    {
        $pair = new Pair($key, $value);

        if ($this->options->keepSourceTokens) {
            $pair->sourceToken = $source;
        }

        if ($mapping->appendParsedPair($pair, $this->keys) !== null) {
            $this->error($key, 'DUPLICATE_KEY', 'Mapping keys must be unique.');
        }
    }

    /**
     * Check the character limit without decoding ordinary short keys again.
     */
    public function checkKeyLength(int $start, SourceToken $indicator): void
    {
        $length = $indicator->offset - $start;

        if ($this->options->strict && $length > 1024 && mb_strlen(substr($this->source, $start, $length), 'UTF-8') > 1024) {
            $this->error($indicator, 'KEY_OVER_1024_CHARS', 'The : indicator must be within 1024 characters of the start of an implicit key.');
        }
    }

    /**
     * Detect physical line breaks within a key without reconstructing its source.
     *
     * @phpstan-assert-if-true !=null $token
     */
    public static function containsNewline(?Token $token): bool
    {
        if ($token === null) {
            return false;
        }

        if ($token instanceof FlowScalar) {
            if (strcspn($token->source, "\r\n") !== strlen($token->source)) {
                return true;
            }

            foreach ($token->end as $end) {
                if ($end->type === TokenType::Newline) {
                    return true;
                }
            }

            return false;
        }

        if ($token instanceof FlowCollection) {
            foreach ($token->items as $item) {
                foreach ($item->start as $start) {
                    if ($start->type === TokenType::Newline) {
                        return true;
                    }
                }

                foreach ($item->separator ?? [] as $separator) {
                    if ($separator->type === TokenType::Newline) {
                        return true;
                    }
                }

                if (self::containsNewline($item->key) || self::containsNewline($item->value)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Warn when a multiline flow closing delimiter uses less portable indentation.
     */
    public function checkFlowIndent(int $indent, ?Token $token): void
    {
        if ($this->schema->compatibility === null || ! $token instanceof FlowCollection) {
            return;
        }

        $end = $token->end[0] ?? null;

        if ($end !== null && $end->indent === $indent && ($end->source === ']' || $end->source === '}') && self::containsNewline($token)) {
            $this->error($end, 'BAD_INDENT', 'Indent the flow closing delimiter farther than its parent for compatibility.', Severity::Warning);
        }
    }

    /**
     * Report a diagnostic using the source node's existing range.
     */
    public function error(Token|Node|int $owner, string $code, string $message, Severity $severity = Severity::Error): void
    {
        $range = match (true) {
            is_int($owner) => [$owner, $owner],
            $owner instanceof Node => $owner->range === null ? null : [$owner->range[0], $owner->range[1]],
            $owner instanceof SourceToken, $owner instanceof ErrorToken => [$owner->offset, $owner->offset + strlen($owner->source)],
            default => [$owner->offset, $owner->offset],
        };
        ($this->onError)(new Diagnostic($code, $message, $range, $severity));
    }

    /**
     * Preserve alias spelling and trailing trivia for completed-document resolution.
     *
     * @return Alias&object{range: array{int, int, int}}
     */
    private function alias(FlowScalar $token): Alias
    {
        Input::validateCharacters($token->source, $token->offset, onError: $this->onError);
        $this->hasAliases = true;
        $node = new Alias(substr($token->source, 1));
        $valueEnd = $token->offset + strlen($token->source);

        if ($node->name === '') {
            $this->error($token, 'BAD_ALIAS', 'An alias name cannot be empty.');
        } elseif (str_ends_with($node->name, ':')) {
            $this->error($valueEnd - 1, 'BAD_ALIAS', 'An alias ending in : is ambiguous.', Severity::Warning);
        }

        $end = EndResolver::resolve($token->end, $valueEnd, $this->options->strict, $this->onError);
        $node->range = [$token->offset, $valueEnd, $end['offset']];
        $node->comment = $end['comment'] === '' ? null : $end['comment'];

        // @phpstan-ignore return.type (the range was assigned above)
        return $node;
    }

    /**
     * Select the collection's tag before composing and validating its original children.
     *
     * @return Collection&object{range: array{int, int, int}}
     */
    private function collection(BlockCollection|FlowCollection $token, NodeProperties $properties, int $depth, bool $atKey): Collection
    {
        $mapping = $token->type === TokenType::BlockMap || ($token instanceof FlowCollection && $token->start->source === '{');
        $class = $mapping ? Mapping::class : Sequence::class;
        $tag = $properties->tag;
        $tagName = $tag === null ? null : $this->directives->resolveTag(
            $tag->source,
            fn (string $message) => $this->error($tag, 'TAG_RESOLVE_FAILED', $message),
        );
        $name = $tagName === null || $tagName === '!' ? ($mapping ? 'tag:yaml.org,2002:map' : 'tag:yaml.org,2002:seq') : $tagName;
        $definitions = $this->schema->definitions($name);
        $definition = null;

        foreach ($definitions as $candidate) {
            if ($candidate instanceof CollectionTag && is_a($candidate->nodeClass(), $class, true)) {
                $definition = $candidate;
                break;
            }
        }

        if ($definition === null) {
            if ($tagName !== null && $tagName !== '!') {
                if ($definitions === []) {
                    $this->error($tag, 'TAG_RESOLVE_FAILED', sprintf('Unresolved YAML tag "%s".', $tagName), Severity::Warning);
                    $definition = new UnknownCollectionTag($tagName, $class);
                } else {
                    $this->error($tag, 'BAD_COLLECTION_TYPE', sprintf('Tag "%s" does not support this collection kind.', $tagName));
                }
            }

            $definition ??= $mapping ? new MappingTag : new SequenceTag;
        }

        if ($token->type === TokenType::BlockSequence) {
            $lastProperty = $properties->anchor;

            if ($tag !== null && ($lastProperty === null || $tag->offset > $lastProperty->offset)) {
                $lastProperty = $tag;
            }

            if ($lastProperty !== null && ($properties->newlineAfterProperty === null || $properties->newlineAfterProperty->offset < $lastProperty->offset)) {
                $this->error($lastProperty, 'MISSING_CHAR', 'Block sequence properties must be followed by a newline.');
            }
        }

        $node = $definition->newNode($this->schema);

        $range = $token instanceof FlowCollection
            ? FlowCollectionComposer::compose($this, $token, $node, $depth)
            : BlockCollectionComposer::compose($this, $token, $node, $depth);

        $owner = $tag ?? $token;
        $context = new ParseContext($this->schema, $this->directives->version, $atKey, [$owner->offset, $tag === null ? $range[1] : $tag->offset + strlen($tag->source)], $this->onError);
        $resolved = $definition->resolve($node, $context);
        $resolved->range = $range;
        $resolved->flow = $node->flow;
        $resolved->comment = $node->comment ?? $resolved->comment;
        $resolved->tag = $tagName === '!' ? $resolved->definition->name() : $tagName;
        $resolved->definition->validate($resolved, fn (Node $invalid, string $message, string $code) => $this->error($invalid, $code, $message), $this->keys);

        // @phpstan-ignore return.type (the range was assigned above)
        return $resolved;
    }

    /**
     * Attach node properties after resolution without changing scalar meaning.
     */
    private function decorate(Node $node, NodeProperties $properties, bool $empty): void
    {
        if (($node instanceof ScalarNode || $node instanceof Collection) && $properties->anchor !== null) {
            $node->anchor = substr($properties->anchor->source, 1);

            if ($node->anchor === '') {
                $this->error($properties->anchor, 'BAD_ALIAS', 'An anchor name cannot be empty.');
            }
        }

        if ($properties->spaceBefore) {
            $node->spaceBefore = true;
        }

        if ($properties->comment !== '') {
            if ($empty) {
                $node->comment = $properties->comment;
            } else {
                $node->commentBefore = $properties->comment;
            }
        }
    }
}
