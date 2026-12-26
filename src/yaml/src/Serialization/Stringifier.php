<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Serialization;

use Closure;
use DateTimeImmutable;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Aliases;
use Hypervel\Yaml\Nodes\Anchors;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\ConversionContext;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar as ScalarNode;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Schema\Tags\TimestampTag;
use Hypervel\Yaml\Schema\TimestampParser;
use LogicException;
use RuntimeException;
use SplObjectStorage;

use function array_keys;
use function array_pop;
use function array_shift;
use function array_unshift;
use function count;
use function end;
use function explode;
use function floor;
use function implode;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_string;
use function iterator_to_array;
use function ltrim;
use function mb_strlen;
use function preg_last_error_msg;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strspn;
use function substr;
use function usort;

class Stringifier
{
    private readonly Aliases|ConversionContext $resolver;

    private readonly Directives $directives;

    /** @var SplObjectStorage<Node, string> */
    private SplObjectStorage $names;

    /** @var SplObjectStorage<Node, true> */
    private SplObjectStorage $emitted;

    /** @var array<string, Node> */
    private array $owners = [];

    /** @var array<string, true> */
    private array $tags = [];

    /**
     * Prepare one document emission without changing its representation graph.
     */
    public function __construct(
        private readonly Document $document,
        private readonly DumpOptions $options = new DumpOptions,
        ?ConversionContext $conversion = null,
    ) {
        $document->throwIfInvalid();
        $this->names = new SplObjectStorage;
        $this->emitted = new SplObjectStorage;
        $this->directives = $options->directives === false || $conversion !== null ? new Directives : $document->directives;

        if ($conversion !== null) {
            $this->resolver = $conversion;

            return;
        }

        $this->resolver = $aliases = new Aliases($document->value, $options->maxDepth, static function (Node $node, string $message): never {
            throw new DumpException($message);
        });

        $aliases->validate();

        if (count($aliases->referenceCounts) > 0) {
            $anchors = new Anchors([$document->value], $options->maxDepth);

            foreach ($aliases->referenceCounts as $node) {
                if ($node instanceof ScalarNode || $node instanceof Collection) {
                    $this->names[$node] = $node->anchor ?? $anchors->next();
                }
            }
        }
    }

    /**
     * Emit a complete document with the boundaries required by its stream position.
     */
    public function stringify(?Directives $previous = null, bool $inStream = false): string
    {
        $this->emitted = new SplObjectStorage;
        $this->owners = [];
        $this->tags = [];
        $context = new StringifyContext($this->document->schema, $this->options, $this);
        $directives = $this->document->directives->copy();
        $needsVersion = $directives->version !== ($previous->version ?? Version::Yaml12);

        if ($this->options->directives === false && $needsVersion) {
            throw new DumpException('The YAML version directive cannot be suppressed without changing document resolution.');
        }

        // A directive resets inherited YAML 1.1 tag handles, even at the same version.
        $directives->explicitVersion = $directives->explicitVersion || $needsVersion
            || ($this->options->directives !== false && $previous?->version === Version::Yaml11);
        $root = $this->document->value;
        $body = $this->node($root, $context);
        $header = $this->options->directives === false ? '' : $directives->toYaml(array_keys($this->tags));
        $hasMarker = ($inStream && $body === '') || $previous !== null || $header !== '' || $this->options->directives === true
            || ($this->options->directives !== false && $directives->documentStart);
        $lines = $header === '' ? [] : [$header];

        if ($hasMarker) {
            $lines[] = '---';
        }

        if ($this->document->commentBefore !== null && $this->document->commentBefore !== '') {
            if (count($lines) !== 1) {
                array_unshift($lines, '');
            }

            array_unshift($lines, $context->comment($this->document->commentBefore));
        }

        if ($previous !== null && ! $previous->documentEnd
            && ($header !== '' || ($this->document->commentBefore !== null && $this->document->commentBefore !== ''))) {
            array_unshift($lines, '...');
        }

        if ($root->spaceBefore && $hasMarker) {
            $lines[] = '';
        }

        if ($root->commentBefore !== null && $root->commentBefore !== '') {
            $lines[] = $context->comment($root->commentBefore);
        }

        $contentComment = $context->commentConsumed ? null : $root->comment;

        if ($contentComment !== null && $contentComment !== '') {
            $body .= $this->lineComment($body, '', $context->comment($contentComment));
        }

        if (($body[0] ?? '') !== '' && ($body[0] === '|' || $body[0] === '>') && end($lines) === '---') {
            array_pop($lines);
            $lines[] = '--- ' . $body;
        } else {
            $lines[] = $body;
        }

        $comment = $this->document->comment;

        if ($directives->documentEnd) {
            if ($comment !== null && $comment !== '') {
                $formatted = $context->comment($comment);
                $lines[] = str_contains($formatted, "\n") ? "...\n" . $formatted : '... ' . $formatted;
            } else {
                $lines[] = '...';
            }
        } elseif ($comment !== null && $comment !== '') {
            if ($context->chompKeep) {
                $comment = ltrim($comment, "\n");
            }

            if ($comment !== '') {
                if ((! $context->chompKeep || $contentComment !== null) && end($lines) !== '') {
                    $lines[] = '';
                }

                $lines[] = $context->comment($comment);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Project a collection key using the native operation's already checked graph.
     */
    public function key(Collection $node, int $depth): string
    {
        if (! $this->resolver instanceof ConversionContext) {
            throw new LogicException('Native key formatting requires a conversion context.');
        }

        $context = new StringifyContext($this->document->schema, $this->options, $this);
        $context->nativeKey = $context->inFlow = true;
        $context->depth = $depth;

        return $this->node($node, $context);
    }

    /**
     * Emit a node's tag, anchor and body in the current branch.
     */
    private function node(Node $node, StringifyContext $context): string
    {
        if ($context->depth > $this->options->maxDepth) {
            throw new DepthLimitException('The maximum YAML emission depth was exceeded.');
        }

        $context->commentConsumed = $context->chompKeep = $context->hasProperties = false;

        if ($this->resolver instanceof ConversionContext) {
            $node = $this->resolver->resolve($node);
            $this->resolver->ensureConvertible($node);
        } elseif ($node instanceof Alias) {
            return $this->alias($node->name, $this->resolver->targets[$node], $context);
        }

        if (! $node instanceof ScalarNode && ! $node instanceof Collection) {
            throw new DumpException('Only scalar, collection and alias nodes can be emitted.');
        }

        if (isset($this->emitted[$node])) {
            return $this->alias($this->names[$node], $node, $context);
        }

        $name = $context->nativeKey ? null : ($this->names[$node] ?? $node->anchor);

        $properties = [];

        if ($name !== null) {
            Anchors::validateName($name);
            $this->owners[$name] = $node;
            $properties[] = '&' . $name;
        }

        if (isset($this->names[$node])) {
            $this->emitted[$node] = true;
        }

        $definition = $this->definition($node, $context);
        $tag = $node->tag;

        if ($tag === null) {
            if ($definition instanceof ScalarTag) {
                $implicit = $context->schema->isImplicit($definition, $context->atKey);
            } else {
                $implicit = $definition->name() === ($node instanceof Mapping ? 'tag:yaml.org,2002:map' : 'tag:yaml.org,2002:seq');
            }

            if (! $implicit) {
                $tag = $definition->name();
            }
        }

        if ($tag !== null) {
            $properties[] = $this->directives->formatTag($tag);
            $this->tags[$tag] = true;
        }

        $prefix = implode(' ', $properties);
        $context->hasProperties = $prefix !== '';

        if ($prefix !== '') {
            $context->indentAtStart = ($context->indentAtStart ?? 0) + mb_strlen($prefix, 'UTF-8') + 1;
        }

        if ($node instanceof Collection) {
            $context->inFlow = $context->inFlow || $this->options->collectionStyle === CollectionStyle::Flow
                || ($this->options->collectionStyle === CollectionStyle::Preserve && $node->flow === true);
        }

        $body = $definition->stringify($node, $context);

        return $prefix === '' ? $body : $prefix
            . ($node instanceof Collection && ! $context->inFlow && count($node) > 0 ? "\n" . $context->indent : ' ')
            . $body;
    }

    /**
     * Adapt presentation to the destination schema without changing a node's meaning.
     *
     * @return ($node is ScalarNode ? ScalarTag : CollectionTag)
     */
    private function definition(ScalarNode|Collection $node, StringifyContext $context): ScalarTag|CollectionTag
    {
        if ($node->schema === $context->schema) {
            return $node->definition;
        }

        $selected = $fallback = null;

        foreach ($context->schema->definitions($node->definition->name()) as $candidate) {
            if ($node instanceof ScalarNode) {
                if (! $candidate instanceof ScalarTag) {
                    continue;
                }

                if ($candidate->format() === $node->definition->format()) {
                    $selected = $candidate;
                    break;
                }

                if ($candidate->format() === null) {
                    $fallback ??= $candidate;
                }
            } elseif ($candidate instanceof CollectionTag) {
                $selected = $candidate;
                break;
            }
        }

        $selected ??= $fallback ?? $node->definition;

        if ($selected !== $node->definition) {
            if ($node instanceof ScalarNode) {
                $selected->validate($node->value);
            } else {
                $selected->validate($node, static function (Node $node, string $message): never {
                    throw new DumpException($message);
                }, $this->resolver instanceof ConversionContext ? $this->resolver->keys() : new KeyComparator($this->resolver->targets, $this->options->maxDepth));
            }
        }

        return $selected;
    }

    /**
     * Verify the current anchor owner before emitting an alias.
     */
    private function alias(string $name, ?Node $target, StringifyContext $context): string
    {
        Anchors::validateName($name);

        if ($this->options->verifyAliasOrder && ($target === null || ($this->owners[$name] ?? null) !== $target)) {
            throw new DumpException(sprintf('Alias "%s" does not follow its target anchor in the emitted order.', $name));
        }

        return '*' . $name . ($context->implicitKey ? ' ' : '');
    }

    /**
     * Emit collection contents for built-in and custom tag serializers.
     */
    public function collection(Collection $node, StringifyContext $context): string
    {
        if (! $node instanceof Mapping && ! $node instanceof Sequence) {
            throw new DumpException('A collection must use a mapping or sequence representation.');
        }

        $items = $node instanceof Mapping ? $node->pairs() : $node;

        if ($node instanceof Mapping && $this->options->sortMapEntries !== false) {
            $items = iterator_to_array($items, false);

            if ($this->options->sortMapEntries === true) {
                foreach ($items as $pair) {
                    if (! $pair->key instanceof ScalarNode) {
                        throw new DumpException('Sorting complex or alias keys requires a mapping sort callback.');
                    }
                }
            }

            usort($items, $this->options->sortMapEntries instanceof Closure ? $this->options->sortMapEntries : $this->comparePairs(...));
        }

        return $context->inFlow
            ? $this->flowCollection($node, $items, $context)
            : $this->blockCollection($node, $items, $context);
    }

    /**
     * Format block entries while preserving comments and scalar chomping.
     *
     * @param iterable<Node|Pair> $items
     */
    private function blockCollection(Mapping|Sequence $node, iterable $items, StringifyContext $context): string
    {
        $lines = [];
        $keep = false;

        foreach ($items as $item) {
            $metadata = $item instanceof Pair ? $item->key : $item;
            $this->before($metadata, $lines, $context, $keep);
            $child = clone $context;
            $child->indentAtStart = null;

            if ($item instanceof Pair) {
                $body = $this->pair($item, $child, $node instanceof Set);
            } else {
                $child->indent .= '  ';
                $child->blockIndentStep = 2;
                ++$child->depth;
                $body = $this->node($item, $child);

                if (! $child->commentConsumed && $item->comment !== null && $item->comment !== '') {
                    $body .= $this->lineComment($body, $child->indent, $context->comment($item->comment));
                    $child->chompKeep = false;
                }

                $body = '- ' . $body;
            }

            $keep = $child->chompKeep;
            $lines[] = $body;
        }

        $body = $lines === [] ? ($node instanceof Mapping ? '{}' : '[]') : array_shift($lines);

        foreach ($lines as $line) {
            $body .= $line === '' ? "\n" : "\n" . $context->indent . $line;
        }

        if ($node->comment !== null && $node->comment !== '') {
            $body .= "\n" . $this->indentComment($context->comment($node->comment), $context->indent);
            $context->commentConsumed = true;
        } else {
            $context->chompKeep = $keep;
        }

        return $body;
    }

    /**
     * Format flow entries with commas before comments and a shared width decision.
     *
     * @param iterable<Node|Pair> $items
     */
    private function flowCollection(Mapping|Sequence $node, iterable $items, StringifyContext $context): string
    {
        $lines = [];
        $multiline = false;
        $width = 2;
        $remaining = count($node);
        $step = str_repeat(' ', $this->options->indent);
        $childIndent = $context->indent . $step;

        foreach ($items as $item) {
            --$remaining;
            $metadata = $item instanceof Pair ? $item->key : $item;
            $before = count($lines);
            $this->before($metadata, $lines, $context, false);
            $child = clone $context;
            $child->indent = $childIndent;
            $child->indentAtStart = null;

            if ($item instanceof Pair) {
                $body = $this->pair($item, $child, $node instanceof Set);
                $trailing = $node instanceof Set && $this->canOmitSetValue($item->value, $context->nativeKey) ? $item->key : $item->value;
                $comment = $context->nativeKey || $child->commentConsumed ? null : $trailing->comment;
                $multiline = $multiline || (! $context->nativeKey && ($item->key->comment !== null || $item->value->commentBefore !== null));
            } else {
                ++$child->depth;
                $body = $this->node($item, $child);

                if ($body === '' && $item instanceof ScalarNode) {
                    // An empty flow entry needs its tag or the sequence loses the item.
                    $tag = $item->definition->name();
                    $body = $this->directives->formatTag($tag);
                    $this->tags[$tag] = true;
                }

                $comment = $context->nativeKey || $child->commentConsumed ? null : $item->comment;
            }

            $multiline = $multiline || count($lines) !== $before || str_contains($body, "\n") || ($comment !== null && $comment !== '');
            $width += mb_strlen($body, 'UTF-8') + 2;

            if ($remaining > 0 || ($this->options->trailingComma
                && ($multiline || ($this->options->lineWidth > 0 && $width > $this->options->lineWidth)))) {
                $body .= ',';
            }

            if ($comment !== null && $comment !== '') {
                $body .= $this->lineComment($body, $childIndent, $context->comment($comment));
            }

            $lines[] = $body;
        }

        [$open, $close] = $node instanceof Mapping ? ['{', '}'] : ['[', ']'];

        if ($lines === []) {
            return $open . $close;
        }

        if ($multiline || ($this->options->lineWidth > 0 && $width > $this->options->lineWidth)) {
            $body = $open;

            foreach ($lines as $line) {
                $body .= $line === '' ? "\n" : "\n" . $childIndent . $line;
            }

            return $body . "\n" . $context->indent . $close;
        }

        $padding = $this->options->flowCollectionPadding ? ' ' : '';

        return $open . $padding . implode(' ', $lines) . $padding . $close;
    }

    /**
     * Format a mapping pair without losing key comments or collection indentation.
     */
    private function pair(Pair $pair, StringifyContext $context, bool $set): string
    {
        $key = $this->resolver instanceof ConversionContext ? $this->resolver->resolve($pair->key) : $pair->key;
        $value = $this->resolver instanceof ConversionContext ? $this->resolver->resolve($pair->value) : $pair->value;

        if ($this->options->simpleKeys && ($key instanceof Collection || (! $context->nativeKey && $key->comment !== null && $key->comment !== ''))) {
            throw new DumpException('Simple keys cannot be collections or have trailing comments.');
        }

        $explicit = ! $this->options->simpleKeys && (! $key instanceof ScalarNode
            || $key->style === ScalarStyle::Literal || $key->style === ScalarStyle::Folded);
        $child = clone $context;
        $child->indent .= str_repeat(' ', $this->options->indent);
        $child->blockIndentStep = $this->options->indent;
        $child->implicitKey = ! $explicit;
        $child->atKey = true;
        ++$child->depth;
        $body = $this->node($key, $child);
        $keyComment = $context->nativeKey || $child->commentConsumed ? null : $key->comment;

        if (! $explicit && ! $context->inFlow && strlen($body) > 1024 && mb_strlen($body, 'UTF-8') > 1024) {
            if ($this->options->simpleKeys) {
                throw new DumpException('A simple key cannot exceed 1024 characters.');
            }

            $explicit = true;
        }

        $keySpace = $this->startsOnNextLine($key, $body, $child) ? "\n" . $child->indent : ' ';
        $short = $set && $this->canOmitSetValue($value, $context->nativeKey);

        if ($short) {
            if (! $context->inFlow && $keyComment !== null && $keyComment !== '') {
                $body .= $this->lineComment($body, $child->indent, $context->comment($keyComment));
                $child->chompKeep = false;
            }

            $context->commentConsumed = $child->commentConsumed;
            $context->chompKeep = $child->chompKeep;

            return $context->inFlow && ! $key instanceof Collection ? ($body === '' ? '?' : $body) : '?' . $keySpace . $body;
        }

        if ($explicit) {
            if ($keyComment !== null && $keyComment !== '') {
                $body .= $this->lineComment($body, $child->indent, $context->comment($keyComment));
            }

            $body = '?' . $keySpace . $body . "\n" . $context->indent . ':';
        } else {
            $body .= ':';

            if ($keyComment !== null && $keyComment !== '') {
                $body .= $this->lineComment($body, $child->indent, $context->comment($keyComment));
            }
        }

        $child->implicitKey = $child->atKey = false;
        $child->inFlow = $context->inFlow;
        $child->indentAtStart = ! $explicit && $keyComment === null && $value instanceof ScalarNode ? mb_strlen($body, 'UTF-8') + 1 : null;

        if (! $this->options->indentSequences && $this->options->indent >= 2 && ! $context->inFlow && ! $explicit
            && $value instanceof Sequence && $value->flow !== true && $value->tag === null && $value->anchor === null
            && ! isset($this->names[$value]) && $this->options->collectionStyle !== CollectionStyle::Flow) {
            $child->indent = substr($child->indent, 2);
        }

        $valueBody = $this->node($value, $child);
        $space = ' ';

        if (($keyComment !== null && $keyComment !== '') || (! $context->nativeKey && ($value->spaceBefore || ($value->commentBefore !== null && $value->commentBefore !== '')))) {
            $space = $value->spaceBefore ? "\n" : '';

            if ($value->commentBefore !== null && $value->commentBefore !== '') {
                $space .= "\n" . $this->indentComment($context->comment($value->commentBefore), $child->indent);
            }

            $space .= "\n" . $child->indent;
        } elseif ($this->startsOnNextLine($value, $valueBody, $child)) {
            $space = "\n" . $child->indent;
        } elseif ($valueBody === '' || str_starts_with($valueBody, "\n")) {
            $space = '';
        }

        $body .= $space . $valueBody;
        $context->commentConsumed = $child->commentConsumed;

        if (! $context->inFlow && ! $child->commentConsumed && $value->comment !== null && $value->comment !== '') {
            $body .= $this->lineComment($body, $child->indent, $context->comment($value->comment));
            $context->commentConsumed = true;
        } else {
            $context->chompKeep = $child->chompKeep;
        }

        return $body;
    }

    /**
     * Keep a collection's first entry aligned with its subsequent entries.
     */
    private function startsOnNextLine(Node $node, string $body, StringifyContext $context): bool
    {
        return $node instanceof Collection
            && (str_contains($body, "\n") || (! $context->inFlow && count($node) > 0))
            && ! $context->hasProperties;
    }

    /**
     * Shorten set entries only when their null value owns no retained metadata or anchor.
     */
    private function canOmitSetValue(Node $value, bool $nativeKey): bool
    {
        return $value instanceof ScalarNode && $value->value === null
            && $value->definition->name() === 'tag:yaml.org,2002:null'
            && $value->tag === null
            && ($nativeKey || ($value->anchor === null && ! isset($this->names[$value])
                && $value->comment === null && $value->commentBefore === null && ! $value->spaceBefore));
    }

    /**
     * Add entry-leading whitespace without duplicating a preceding keep-chomp gap.
     *
     * @param list<string> $lines
     */
    private function before(Node $node, array &$lines, StringifyContext $context, bool $keep): void
    {
        if ($context->nativeKey) {
            return;
        }

        if ($node->spaceBefore && ! $keep) {
            $lines[] = '';
        }

        $comment = $keep ? ltrim($node->commentBefore ?? '', "\n") : $node->commentBefore;

        if ($comment !== null && $comment !== '') {
            $lines[] = ltrim($this->indentComment($context->comment($comment), $context->indent), " \t");
        }
    }

    /**
     * Indent nonempty comment lines without adding trailing whitespace.
     */
    private function indentComment(string $comment, string $indent): string
    {
        if ($comment !== '' && strspn($comment, "\n") === strlen($comment)) {
            return substr($comment, 1);
        }

        return $indent === '' ? $comment : preg_replace('/^(?! *$)/m', $indent, $comment) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Attach a comment without hiding following YAML on the same line.
     */
    private function lineComment(string $body, string $indent, string $comment): string
    {
        return match (true) {
            str_ends_with($body, "\n") => $this->indentComment($comment, $indent),
            str_contains($comment, "\n") => "\n" . $this->indentComment($comment, $indent),
            default => (str_ends_with($body, ' ') ? '' : ' ') . $comment,
        };
    }

    /**
     * Compare scalar keys naturally without using their equality encoding as an order.
     */
    private function comparePairs(Pair $left, Pair $right): int
    {
        /** @var ScalarNode $left */
        $left = $left->key;
        /** @var ScalarNode $right */
        $right = $right->key;
        $leftKind = $this->sortKind($left);
        $rightKind = $this->sortKind($right);

        if ($leftKind !== $rightKind) {
            return $leftKind <=> $rightKind;
        }

        return match ($leftKind) {
            0 => 0,
            1 => $left->value <=> $right->value,
            2 => $this->compareNumbers($left->value, $right->value),
            3 => strcmp($left->value, $right->value),
            4 => $this->compareTimestamps($left->value, $right->value),
            default => strcmp($left->definition->canonicalKey($left->value), $right->definition->canonicalKey($right->value)),
        };
    }

    /**
     * Group scalar payloads while keeping exact timestamp text with native dates.
     */
    private function sortKind(ScalarNode $node): int
    {
        return match (true) {
            $node->value === null => 0,
            is_bool($node->value) => 1,
            is_int($node->value), is_float($node->value), $node->value instanceof BigInteger => 2,
            $node->value instanceof DateTimeImmutable, $node->definition instanceof TimestampTag => 4,
            is_string($node->value) => 3,
            default => 5,
        };
    }

    /**
     * Compare numbers exactly across native and arbitrary integer ranges.
     */
    private function compareNumbers(int|float|BigInteger $left, int|float|BigInteger $right): int
    {
        if (is_float($left) && is_nan($left)) {
            return is_float($right) && is_nan($right) ? 0 : 1;
        }

        if (is_float($right) && is_nan($right)) {
            return -1;
        }

        if ((is_int($left) && is_int($right)) || (is_float($left) && is_float($right))) {
            return $left <=> $right;
        }

        if (! is_float($left) && ! is_float($right)) {
            return $this->compareIntegerDigits((string) $left, (string) $right);
        }

        $float = is_float($left) ? $left : $right;
        $integer = is_float($left) ? $right : $left;

        if (is_infinite($float)) {
            $order = $float > 0 ? -1 : 1;
        } else {
            $integral = floor($float);
            $order = $this->compareIntegerDigits((string) $integer, sprintf('%.0F', $integral));
            $order = $order !== 0 ? $order : ($float === $integral ? 0 : -1);
        }

        return is_float($left) ? -$order : $order;
    }

    /**
     * Compare canonical signed decimal digits without converting through a float.
     */
    private function compareIntegerDigits(string $left, string $right): int
    {
        $negativeLeft = $left[0] === '-';
        $negativeRight = $right[0] === '-';

        if ($negativeLeft !== $negativeRight) {
            return $negativeLeft ? -1 : 1;
        }

        $order = (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);

        return $negativeLeft ? -$order : $order;
    }

    /**
     * Order timestamp instants without truncating fractional precision.
     */
    private function compareTimestamps(DateTimeImmutable|string $left, DateTimeImmutable|string $right): int
    {
        [$leftSeconds, $leftFraction] = explode(':', TimestampParser::canonicalKey($left), 2);
        [$rightSeconds, $rightFraction] = explode(':', TimestampParser::canonicalKey($right), 2);

        return ($leftSeconds <=> $rightSeconds) ?: strcmp($leftFraction, $rightFraction);
    }
}
