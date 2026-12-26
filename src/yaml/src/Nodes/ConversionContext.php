<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Closure;
use DateTimeImmutable;
use Generator;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Schema\Tags\MergeTag;
use Hypervel\Yaml\Schema\Tags\TimestampTag;
use Hypervel\Yaml\Schema\Tags\UnknownCollectionTag;
use Hypervel\Yaml\Schema\Tags\UnknownScalarTag;
use Hypervel\Yaml\Schema\TimestampParser;
use Hypervel\Yaml\Serialization\FloatFormatter;
use Hypervel\Yaml\Serialization\Stringifier;
use InvalidArgumentException;
use SplObjectStorage;
use stdClass;

use function array_is_list;
use function array_key_exists;
use function array_pop;
use function count;
use function get_object_vars;
use function intdiv;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function sprintf;
use function str_starts_with;
use function substr;
use function var_export;

class ConversionContext
{
    private readonly Aliases $aliases;

    /** @var null|SplObjectStorage<Node, mixed> */
    private ?SplObjectStorage $values = null;

    private ?KeyComparator $keyComparator = null;

    /**
     * Own native conversion for one document without retaining shared worker state.
     */
    public function __construct(
        public readonly Document $document,
        public readonly ConversionOptions $options = new ConversionOptions,
        private readonly int $byteOffset = 0,
    ) {
        if ($byteOffset < 0) {
            throw new InvalidArgumentException('The starting byte offset cannot be negative.');
        }

        $document->throwIfInvalid();
        $this->aliases = new Aliases(
            $document->value,
            $options->maxDepth,
            static fn (Node $node, string $message): never => self::error($node, $message, $byteOffset),
        );
        $this->aliases->validate();

        if (count($this->aliases->referenceCounts) > 0) {
            /** @var SplObjectStorage<Collection, null|array{height: int, factor: int}> $completed */
            $completed = new SplObjectStorage;
            $this->measure($document->value, $completed, 1);

            // Unlike copy-on-write arrays, objects must be created for each alias occurrence.
            if ($options->associative) {
                $this->values = new SplObjectStorage;
            }
        }
    }

    /**
     * Project native values before applying occurrence-local postorder transformations.
     */
    public function convert(): mixed
    {
        $value = $this->value($this->document->value, 1);

        $reviver = $this->options->reviver;

        if ($reviver === null) {
            return $value;
        }

        $path = [];
        $value = $this->revive($reviver, $value, null, $path, 1);

        return $value === VisitAction::Remove ? null : $value;
    }

    /**
     * Resolve a reference using this operation's completed alias table.
     */
    public function resolve(Node $node): Node
    {
        // @phpstan-ignore return.type (collecting the aliases throws for one without a target)
        return $node instanceof Alias ? $this->aliases->targets[$node] : $node;
    }

    /**
     * Compare effective keys without exposing or rebuilding alias ownership.
     */
    public function keys(): KeyComparator
    {
        return $this->keyComparator ??= new KeyComparator($this->aliases->targets, $this->options->maxDepth);
    }

    /**
     * Convert a node while memoizing only repeated representation targets.
     */
    private function value(Node $node, int $depth): mixed
    {
        $this->ensureDepth($depth);
        $node = $this->resolve($node);
        $this->ensureConvertible($node);

        if ($this->values?->offsetExists($node)) {
            return $this->values[$node];
        }

        if ($node instanceof Scalar) {
            $value = $node->value;

            if (! $this->options->associative && $this->options->reviver !== null && (is_array($value) || $value instanceof stdClass)) {
                $value = $this->copyReviverContainer($value, $depth);
            }
        } elseif ($node instanceof Set) {
            $value = [];

            foreach ($node->pairs() as $pair) {
                $value[] = $this->value($pair->key, $depth + 1);
            }
        } elseif ($node instanceof Pairs || $node instanceof OrderedMap) {
            $value = $origins = [];

            foreach ($node as $row) {
                $row = $this->resolve($row);
                $this->ensureDepth($depth + 1);
                $this->ensureConvertible($row);
                /** @var Mapping $row */
                $pair = $row->pairs()->current();

                if ($node instanceof OrderedMap) {
                    $this->insert($value, $origins, $pair, $node, $depth + 2);
                } else {
                    $value[] = [$this->value($pair->key, $depth + 2), $this->value($pair->value, $depth + 2)];
                }
            }
        } elseif ($node instanceof Mapping) {
            $value = $origins = [];

            foreach ($this->entries($node, $depth) as $entryDepth => $pair) {
                $this->insert($value, $origins, $pair, $node, $entryDepth);
            }

            if (! $this->options->associative) {
                $value = (object) $value;
            }
        } elseif ($node instanceof Sequence) {
            $value = [];

            foreach ($node as $child) {
                $value[] = $this->value($child, $depth + 1);
            }
        } else {
            self::error($node, 'The YAML node has no native representation.', $this->byteOffset);
        }

        if ($this->values !== null && isset($this->aliases->referenceCounts[$node])) {
            $this->values[$node] = $value;
        }

        return $value;
    }

    /**
     * Keep reviver edits to a custom scalar's containers local to this occurrence.
     *
     * @param array<array-key, mixed>|stdClass $value
     * @return array<array-key, mixed>|stdClass
     */
    private function copyReviverContainer(array|stdClass $value, int $depth): array|stdClass
    {
        $this->ensureDepth($depth);
        $copy = is_array($value) ? [] : clone $value;
        $children = is_array($value) ? $value : get_object_vars($value);

        foreach ($children as $key => $child) {
            if (is_array($child) || $child instanceof stdClass) {
                $child = $this->copyReviverContainer($child, $depth + 1);
            }

            if (is_array($copy)) {
                $copy[$key] = $child;
            } else {
                // Cloning preserves PHP references. Detach the copied property before writing it.
                unset($copy->{$key});
                $copy->{$key} = $child;
            }
        }

        return $copy;
    }

    /**
     * Yield original effective pairs with local keys preceding inherited keys in priority.
     *
     * @return Generator<int, Pair> child depths remain those of the source representation
     */
    private function entries(Mapping $mapping, int $depth): Generator
    {
        $this->ensureDepth($depth);
        $hasMerge = false;

        foreach ($mapping->pairs() as $pair) {
            $key = $this->resolve($pair->key);

            if ($key instanceof Scalar && $key->definition instanceof MergeTag) {
                $hasMerge = true;
                break;
            }
        }

        if (! $hasMerge) {
            foreach ($mapping->pairs() as $pair) {
                yield $depth + 1 => $pair;
            }

            return;
        }

        $seen = new KeyIndex;
        $position = 0;
        $keys = $this->keys();

        // Reserve every local key before expanding merges, regardless of source position.
        foreach ($mapping->pairs() as $pair) {
            $key = $this->resolve($pair->key);

            if (! $key instanceof Scalar || ! $key->definition instanceof MergeTag) {
                $seen->add($key, $position++, $keys);
            }
        }

        foreach ($mapping->pairs() as $pair) {
            $key = $this->resolve($pair->key);

            if (! $key instanceof Scalar || ! $key->definition instanceof MergeTag) {
                yield $depth + 1 => $pair;
                continue;
            }

            foreach ($this->mergeSources($pair->value, $depth + 1) as $sourceDepth => $source) {
                foreach ($this->entries($source, $sourceDepth) as $entryDepth => $inherited) {
                    if ($seen->add($inherited->key, $position, $keys) === null) {
                        ++$position;
                        yield $entryDepth => $inherited;
                    }
                }
            }
        }
    }

    /**
     * Resolve merge operands without converting their mapping keys to PHP first.
     *
     * @return Generator<int, Mapping>
     */
    private function mergeSources(Node $node, int $depth): Generator
    {
        $this->ensureDepth($depth);
        $node = $this->resolve($node);
        $this->ensureConvertible($node);

        if ($node instanceof Mapping) {
            yield $depth => $node;
            return;
        }

        if (! $node instanceof Sequence) {
            self::error($node, 'A merge value must be a mapping or a sequence of mappings.', $this->byteOffset);
        }

        foreach ($node as $source) {
            $this->ensureDepth($depth + 1);
            $source = $this->resolve($source);
            $this->ensureConvertible($source);

            if (! $source instanceof Mapping) {
                self::error($source, 'Every merge source must be a mapping.', $this->byteOffset);
            }

            yield $depth + 1 => $source;
        }
    }

    /**
     * Insert native keys through PHP's own coercion rules without overwriting collisions.
     *
     * @param array<int|string, mixed> $result
     * @param array<int|string, Node> $origins
     */
    private function insert(array &$result, array &$origins, Pair $pair, Collection $owner, int $depth): void
    {
        $this->ensureDepth($depth);
        $node = $this->resolve($pair->key);
        $this->ensureConvertible($node);

        if ($node instanceof Scalar) {
            $key = $this->nativeKey($node);
        } elseif ($node instanceof Collection) {
            $formatter = new Stringifier($this->document, new DumpOptions(
                collectionStyle: CollectionStyle::Flow,
                lineWidth: 0,
                maxDepth: $this->options->maxDepth,
            ), $this);
            $key = $formatter->key($node, $depth);
        } else {
            self::error($node, 'The YAML key has no native representation.', $this->byteOffset);
        }

        if (! $this->options->associative && $owner instanceof Mapping && is_string($key) && str_starts_with($key, "\0")) {
            self::error($node, sprintf(
                'YAML key %s cannot become a PHP object property because its name starts with a null byte.',
                $this->describeKey($node),
            ), $this->byteOffset);
        }

        if (array_key_exists($key, $result)) {
            self::error($owner, sprintf(
                'Distinct YAML keys %s and %s convert to the same PHP key %s.',
                $this->describeKey($origins[$key]),
                $this->describeKey($node),
                var_export($key, true),
            ), $this->byteOffset);
        }

        $result[$key] = $this->value($pair->value, $depth);
        $origins[$key] = $node;
    }

    /**
     * Identify colliding source keys without dumping application-owned objects.
     */
    private function describeKey(Node $node): string
    {
        $tag = $node instanceof Scalar || $node instanceof Collection ? $node->definition->name() : 'alias';
        $text = $node instanceof Scalar ? $node->source ?? $node->definition->canonicalKey($node->value) : '';

        return $tag . ' ' . json_encode(substr($text, 0, 100), JSON_INVALID_UTF8_SUBSTITUTE)
            . ($node->range === null ? '' : ' at byte ' . ($node->range[0] + $this->byteOffset));
    }

    /**
     * Apply the reviver once per native occurrence without revisiting returned containers.
     *
     * @param Closure(mixed, mixed, list<int|string>): mixed $reviver
     * @param list<int|string> $path
     */
    private function revive(Closure $reviver, mixed $value, int|string|null $key, array &$path, int $depth): mixed
    {
        $this->ensureDepth($depth);

        if (is_array($value)) {
            $list = array_is_list($value);
            $result = [];

            foreach ($value as $childKey => $childValue) {
                $path[] = $childKey;
                $child = $this->revive($reviver, $childValue, $childKey, $path, $depth + 1);
                array_pop($path);

                if ($child === VisitAction::Remove) {
                    continue;
                }

                if ($list) {
                    $result[] = $child;
                } else {
                    $result[$childKey] = $child;
                }
            }

            $value = $result;
        } elseif (! $this->options->associative && $value instanceof stdClass) {
            /** @var string $childKey */
            foreach ($value as $childKey => $childValue) { // @phpstan-ignore foreach.nonIterable (stdClass yields string property names.)
                $path[] = $childKey;
                $child = $this->revive($reviver, $childValue, $childKey, $path, $depth + 1);
                array_pop($path);

                if ($child === VisitAction::Remove) {
                    unset($value->{$childKey});
                } else {
                    $value->{$childKey} = $child;
                }
            }
        }

        $value = $reviver($key, $value, $path);

        if ($value instanceof VisitAction && $value !== VisitAction::Remove) {
            throw new InvalidArgumentException('Revivers support VisitAction::Remove, not traversal controls.');
        }

        return $value;
    }

    /**
     * Check expanded graph limits before any context-dependent native projection.
     *
     * @param SplObjectStorage<Collection, null|array{height: int, factor: int}> $completed
     * @return array{height: int, factor: int}
     */
    private function measure(Node $node, SplObjectStorage $completed, int $depth): array
    {
        $this->ensureDepth($depth);

        if ($node instanceof Alias) {
            $node = $this->resolve($node);
        }

        $height = $factor = 1;

        if ($node instanceof Mapping || $node instanceof Sequence) {
            if ($completed->offsetExists($node)) {
                $result = $completed[$node];

                if ($result === null) {
                    self::error($node, 'A cyclic YAML graph cannot be converted to native values.', $this->byteOffset);
                }

                // Reusing a cached subtree skips the recursion that would check its deeper occurrence.
                if ($result['height'] > $this->options->maxDepth - $depth + 1) {
                    throw new DepthLimitException('The maximum YAML conversion depth was exceeded.');
                }

                return $result;
            }

            $completed[$node] = null;

            foreach ($node as $item) {
                if ($item instanceof Pair) {
                    $key = $this->measure($item->key, $completed, $depth + 1);
                    $value = $this->measure($item->value, $completed, $depth + 1);
                    $height = max($height, $key['height'] + 1, $value['height'] + 1);
                    $factor = max($factor, $key['factor'], $value['factor']);
                } else {
                    $value = $this->measure($item, $completed, $depth + 1);
                    $height = max($height, $value['height'] + 1);
                    $factor = max($factor, $value['factor']);
                }
            }
        }

        if ($this->options->maxAliasCount >= 0 && isset($this->aliases->referenceCounts[$node])) {
            $references = $this->aliases->referenceCounts[$node];

            if ($references > intdiv($this->options->maxAliasCount, $factor)) {
                self::error($node, 'The maximum YAML alias expansion count was exceeded.', $this->byteOffset);
            }

            $factor *= $references;
        }

        $result = ['height' => $height, 'factor' => $factor];

        if ($node instanceof Collection) {
            $completed[$node] = $result;
        }

        return $result;
    }

    /**
     * Bound native traversal using the document's root-at-one depth convention.
     */
    private function ensureDepth(int $depth): void
    {
        if ($depth > $this->options->maxDepth) {
            throw new DepthLimitException('The maximum YAML conversion depth was exceeded.');
        }
    }

    /**
     * Return a resolved scalar payload without discarding unknown meaning or precision.
     */
    public function scalar(Scalar $node): mixed
    {
        $this->ensureConvertible($node);

        return $node->value;
    }

    /**
     * Refuse unknown meanings and precision that native PHP cannot represent.
     */
    public function ensureConvertible(Node $node): void
    {
        if (($node instanceof Scalar && $node->definition instanceof UnknownScalarTag)
            || ($node instanceof Collection && $node->definition instanceof UnknownCollectionTag)) {
            self::error($node, sprintf('Tag "%s" has no native conversion.', $node->definition->name()), $this->byteOffset);
        }

        if ($node instanceof Scalar && $node->definition instanceof TimestampTag && is_string($node->value)) {
            self::error($node, 'The timestamp has more precision than a native PHP date can represent.', $this->byteOffset);
        }
    }

    /**
     * Project scalar keys without exposing the index's internal equality encodings.
     */
    public function nativeKey(Scalar $node): int|string
    {
        $value = $this->scalar($node);

        if ($value instanceof DateTimeImmutable) {
            try {
                return TimestampParser::format($value);
            } catch (InvalidArgumentException $exception) {
                self::error($node, $exception->getMessage(), $this->byteOffset);
            }
        }

        return match (true) {
            is_int($value), is_string($value) => $value,
            $value instanceof BigInteger => (string) $value,
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => FloatFormatter::format($value === 0.0 ? 0.0 : $value),
            default => $node->definition->canonicalKey($value),
        };
    }

    /**
     * Report a conversion failure at its original source location when available.
     */
    private static function error(Node $node, string $message, int $byteOffset): never
    {
        $range = $node->range === null
            ? null
            : [$node->range[0] + $byteOffset, $node->range[1] + $byteOffset];

        throw new ConversionException(
            $message . ($range === null ? '' : " At byte offset {$range[0]}."),
            range: $range,
        );
    }
}
