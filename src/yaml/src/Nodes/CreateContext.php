<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use BackedEnum;
use Closure;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use ReflectionReference;
use SplObjectStorage;
use stdClass;
use UnitEnum;

use function array_is_list;
use function array_key_first;
use function array_pop;
use function count;
use function get_debug_type;
use function is_array;
use function is_iterable;
use function is_object;
use function spl_object_id;
use function sprintf;

class CreateContext
{
    private int $depth = 0;

    private int $nodeCount = 0;

    /** @var null|SplObjectStorage<object, CreationReference> */
    private ?SplObjectStorage $sources = null;

    /** @var list<CreationReference> */
    private array $pending = [];

    /** @var array<string, true> */
    private array $arrayReferences = [];

    /** @var list<mixed> */
    private array $path = [];

    /** @var null|Closure(Node, string, string): never */
    private ?Closure $onInvalidCollection = null;

    private ?KeyComparator $keyComparator = null;

    /**
     * Own the identity, callbacks and limits for one native construction operation.
     */
    public function __construct(
        public readonly Schema $schema,
        public readonly CreateOptions $options = new CreateOptions,
        private readonly ?Node $root = null,
        int $startDepth = 0,
    ) {
        if ($startDepth < 0) {
            throw new InvalidArgumentException('The starting construction depth cannot be negative.');
        }

        $this->depth = $startDepth;
    }

    /**
     * Transform and construct a root, then name its pending object references.
     */
    public function build(mixed $value): Node
    {
        if ($this->options->replacer !== null) {
            $value = $this->transform($this->options->replacer, null, $value);
            $value = $value === VisitAction::Remove ? null : $value;
        }

        $node = $this->create($value, $this->options->tag);
        $this->finish([$node]);

        return $node;
    }

    /**
     * Create a node within the current graph without finalizing sibling references.
     */
    public function create(mixed $value, ?string $tag = null, ?Scalar $previous = null): Node
    {
        $this->enter();

        try {
            if ($value instanceof Node) {
                return $value;
            }

            if ($value instanceof Pair) {
                $this->reserveNode();

                $mapping = new Mapping($this->schema);
                $mapping->appendParsedPair($value, $this->keys());

                return $mapping;
            }

            if (is_object($value) && isset($this->sources[$value])) {
                if (! $this->options->aliasDuplicateObjects) {
                    throw new InvalidArgumentException('Recursive objects require Document::createNode() or Document::set() with automatic aliases, or explicit YAML nodes.');
                }

                $reference = $this->sources[$value];
                $this->reserveNode();
                $alias = new Alias('');

                if ($reference->aliases === []) {
                    $this->pending[] = $reference;
                }

                $reference->aliases[] = $alias;

                return $alias;
            }

            $source = is_object($value) ? $value : null;
            [$value, $definition, $enumFallback] = $this->select($value, $tag);
            $reference = null;

            if ($source !== null && ! ($source instanceof UnitEnum && $enumFallback)) {
                $this->sources ??= new SplObjectStorage;
                $reference = new CreationReference;
                $this->sources[$source] = $reference;
            }

            try {
                $this->reserveNode();
                $node = $definition->create($value, $this);
                $explicitTag = $tag === null || $tag === '!' ? $tag : $definition->name();

                if ($node instanceof Scalar) {
                    $node = Scalar::fromCreated($node, $explicitTag, $previous);
                } else {
                    $node->tag = $explicitTag ?? $node->tag;
                    $node->flow = $this->options->flow ?? $node->flow;
                    $node->definition->validate($node, $this->onInvalidCollection ??= static function (Node $node, string $message, string $code): never {
                        throw new InvalidArgumentException($message);
                    }, $this->keys());
                }

                if ($reference !== null) {
                    $reference->node = $node;
                }

                return $node;
            } finally {
                if ($source !== null && ! $this->options->aliasDuplicateObjects && $this->sources !== null) {
                    unset($this->sources[$source]);
                }
            }
        } finally {
            --$this->depth;
        }
    }

    /**
     * Infer a replacement while retaining compatible scalar metadata.
     */
    public function replace(?Node $previous, mixed $value): Node
    {
        $node = $this->create($value, previous: $previous instanceof Scalar ? $previous : null);

        if (! $value instanceof Node && ($node instanceof Scalar || $node instanceof Collection)
            && ($previous instanceof Scalar || $previous instanceof Collection) && $previous->anchor !== null) {
            $node->anchor = $previous->anchor;
        }

        return $node;
    }

    /**
     * Assign names only after every explicit anchor in the new graph is visible.
     *
     * @param list<Node> $roots
     */
    public function finish(array $roots, Pair|Sequence|null $replacedIn = null, ?int $replacedIndex = null): void
    {
        if ($this->pending !== []) {
            if ($this->root !== null) {
                $roots[] = $this->root;
            }

            $anchors = new Anchors($roots, $this->options->maxDepth, $replacedIn, $replacedIndex);

            foreach ($this->pending as $reference) {
                if ($reference->node === null) {
                    throw new InvalidArgumentException('An object reference has no completed YAML target.');
                }

                $name = $anchors->nameFor($reference->node, $this->options->anchorPrefix);

                foreach ($reference->aliases as $alias) {
                    $alias->name = $name;
                }
            }
        }

        $this->sources = null;
        $this->pending = [];
        $this->nodeCount = 0;
    }

    /**
     * Share this operation's comparison limit across collection construction and validation.
     */
    public function keys(): KeyComparator
    {
        return $this->keyComparator ??= new KeyComparator(maxDepth: $this->options->maxDepth);
    }

    /**
     * Populate a tag's representation from native entries without rereading iterators.
     */
    public function collection(CollectionTag $definition, mixed $value): Collection
    {
        if (! is_iterable($value) && ! $value instanceof stdClass) {
            throw new InvalidArgumentException(sprintf('Tag "%s" requires iterable values, not %s.', $definition->name(), get_debug_type($value)));
        }

        $node = $definition->newNode($this->schema);

        if ($node instanceof Pairs && is_array($value) && ! array_is_list($value)) {
            throw new InvalidArgumentException('Pairs require a list of two-element tuples or single-entry row arrays.');
        }

        $position = 0;

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($value as $key => $item) {
            // A source reference cannot identify an array returned by a replacer.
            $reference = $this->options->replacer === null && is_array($value) && is_array($item)
                ? ReflectionReference::fromArrayElement($value, $key)?->getId() : null;

            if ($reference !== null) {
                if (isset($this->arrayReferences[$reference])) {
                    throw new InvalidArgumentException('Recursive PHP arrays require explicit YAML nodes.');
                }

                $this->arrayReferences[$reference] = true;
            }

            $entryKey = $node instanceof Mapping || $node instanceof OrderedMap ? $key : $position;

            if ($this->options->replacer !== null) {
                $this->path[] = $entryKey;
            }

            try {
                if ($this->options->replacer !== null) {
                    $item = $this->transform($this->options->replacer, $entryKey, $item);
                }

                if ($this->options->replacer === null || $item !== VisitAction::Remove) {
                    $this->append($node, $key, $item, $position);
                }
            } finally {
                if ($this->options->replacer !== null) {
                    array_pop($this->path);
                }

                if ($reference !== null) {
                    unset($this->arrayReferences[$reference]);
                }
            }

            ++$position;
        }

        return $node;
    }

    /**
     * Append an entry using the native projection of its collection tag.
     */
    private function append(Mapping|Sequence $node, mixed $key, mixed $value, int $position): void
    {
        if ($node instanceof Set) {
            $pair = new Pair($this->create($value), $this->create(null, '!!null'));
        } elseif ($node instanceof Mapping) {
            $pair = new Pair($this->create($key), $this->create($value));
        } elseif ($node instanceof OrderedMap) {
            $node->push($this->row($key, $value));

            return;
        } elseif ($node instanceof Pairs) {
            if (is_array($value) && array_is_list($value) && count($value) === 2) {
                [$key, $value] = $value;
            } elseif (is_array($value) && count($value) === 1) {
                $key = array_key_first($value);
                $value = $value[$key];
            } else {
                throw new InvalidArgumentException(sprintf('Pair at index %d must be a two-element tuple or a single-entry row array.', $position));
            }

            $node->push($this->row($key, $value));

            return;
        } else {
            $node->push($this->create($value));

            return;
        }

        if ($node->appendParsedPair($pair, $this->keys()) !== null) {
            throw new InvalidArgumentException('Mapping keys must be unique.');
        }
    }

    /**
     * Build the mapping wrapper owned by one pairs or ordered-map row.
     */
    private function row(mixed $key, mixed $value): Mapping
    {
        $this->enter();

        try {
            $this->reserveNode();

            $mapping = new Mapping($this->schema);
            $mapping->appendParsedPair(new Pair($this->create($key), $this->create($value)), $this->keys());

            return $mapping;
        } finally {
            --$this->depth;
        }
    }

    /**
     * Select an explicit or inferred tag before applying native object fallbacks.
     *
     * @return array{mixed, CollectionTag|ScalarTag, bool}
     */
    private function select(mixed $value, ?string $tag): array
    {
        if ($tag !== null) {
            foreach ($this->schema->definitions($tag) as $definition) {
                if (! $definition instanceof ScalarTag || $definition->format() === null) {
                    return [$value, $definition, false];
                }
            }

            throw new InvalidArgumentException(sprintf('Tag "%s" is not available in this schema.', $tag));
        }

        $enumFallback = false;
        $serialized = [];

        while (($definition = $this->schema->identify($value)) === null) {
            if ($value instanceof UnitEnum) {
                $value = $value instanceof BackedEnum ? $value->value : $value->name;
                $enumFallback = true;
            } elseif ($value instanceof JsonSerializable) {
                $identity = spl_object_id($value);

                if (isset($serialized[$identity])) {
                    throw new InvalidArgumentException('JsonSerializable must resolve to a YAML value rather than a recursive serialization chain.');
                }

                if (count($serialized) >= $this->options->maxDepth) {
                    throw new DepthLimitException('The maximum YAML serialization chain depth was exceeded.');
                }

                $serialized[$identity] = $value;
                $value = $value->jsonSerialize();
            } else {
                throw new InvalidArgumentException(sprintf('No YAML tag identifies %s. Supply a tag or an explicit YAML node.', get_debug_type($value)));
            }
        }

        return [$value, $definition, $enumFallback];
    }

    /**
     * Apply the configured replacer without confusing null with removal.
     */
    private function transform(Closure $replacer, mixed $key, mixed $value): mixed
    {
        $value = $replacer($key, $value, $this->path);

        if ($value instanceof VisitAction && $value !== VisitAction::Remove) {
            throw new InvalidArgumentException('Replacers support VisitAction::Remove, not traversal controls.');
        }

        return $value;
    }

    /**
     * Enter a representation level before descending into a value.
     */
    private function enter(): void
    {
        if ($this->depth >= $this->options->maxDepth) {
            throw new DepthLimitException('The maximum YAML construction depth was exceeded.');
        }

        ++$this->depth;
    }

    /**
     * Reserve one actual value node before allocating it.
     */
    private function reserveNode(): void
    {
        if ($this->options->maxNodes !== null && $this->nodeCount >= $this->options->maxNodes) {
            throw new OverflowException('The maximum YAML construction node count was exceeded.');
        }

        ++$this->nodeCount;
    }
}
