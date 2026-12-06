<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Closure;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Anchors;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\ConversionContext;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\VisitContext;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Serialization\Stringifier;
use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;

use function array_pop;
use function array_values;
use function count;
use function explode;
use function is_int;
use function is_string;

class Document
{
    public ?string $commentBefore = null;

    public ?string $comment = null;

    /** @var list<Diagnostic> */
    public array $errors = [];

    /** @var list<Diagnostic> */
    public array $warnings = [];

    /** @var null|array{int, int, int} Original UTF-8 byte offsets: start, value end, trailing trivia end. */
    public ?array $range = null;

    /**
     * Own a representation graph and its document metadata.
     */
    public function __construct(
        public Node $value,
        public Schema $schema,
        public Directives $directives = new Directives,
        private readonly ?string $source = null,
        private readonly ?LineCounter $lineCounter = null,
    ) {
    }

    /**
     * Construct a complete document from native values using one creation context.
     */
    public static function from(mixed $value, ?CreateOptions $options = null): static
    {
        $options ??= new CreateOptions;
        $schema = $options->schema ?? ($options->version === Version::Yaml11 ? Schema::yaml11() : Schema::core());
        $node = (new CreateContext($schema, $options))->build($value);

        return new static($node, $schema, new Directives($options->version));
    }

    /**
     * Wrap a value with the current schema and reserve anchors against the document.
     */
    public function createNode(mixed $value, ?CreateOptions $options = null): Node
    {
        return (new CreateContext($this->schema, $options ?? new CreateOptions, $this->value))->build($value);
    }

    /**
     * Create a pair with shared object references across its key and value.
     */
    public function createPair(mixed $key, mixed $value, ?CreateOptions $options = null): Pair
    {
        $context = new CreateContext($this->schema, $options ?? new CreateOptions, $this->value);
        $pair = new Pair($context->create($key), $context->create($value));
        $context->finish([$pair->key, $pair->value]);

        return $pair;
    }

    /**
     * Reference a target, using the requested name or an unused prefixed name.
     */
    public function createAlias(Scalar|Collection $node, ?string $name = null, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): Alias
    {
        $anchors = new Anchors([$this->value, $node], $maxDepth);

        return new Alias($anchors->nameFor($node, name: $name));
    }

    /**
     * Return a node using a dot path or literal string and integer segments.
     *
     * @param list<int|string>|string $path
     */
    public function get(string|array $path = [], int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): ?Node
    {
        return $this->nodeAt($this->segments($path, $maxDepth), is_string($path), $maxDepth);
    }

    /**
     * Determine whether a path exists, including null scalar values.
     *
     * @param list<int|string>|string $path
     */
    public function has(string|array $path = [], int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): bool
    {
        return $this->get($path, $maxDepth) !== null;
    }

    /**
     * Return the mapping entry at a path without flattening its key metadata.
     *
     * @param list<int|string>|string $path
     */
    public function getPair(string|array $path, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): ?Pair
    {
        $segments = $this->segments($path, $maxDepth);

        if ($segments === []) {
            return null;
        }

        $key = array_pop($segments);
        $parent = $this->nodeAt($segments, is_string($path), $maxDepth);

        if ($parent instanceof Mapping) {
            return $parent->getPair($key, $maxDepth - count($segments) - 1);
        }

        if ($parent instanceof Sequence) {
            $this->sequenceIndex($key, is_string($path));
        } elseif ($parent !== null) {
            throw new InvalidArgumentException('A YAML path cannot traverse a scalar or alias.');
        }

        return null;
    }

    /**
     * Set a path, constructing missing containers before installing the new branch.
     *
     * @param list<int|string>|string $path
     */
    public function set(string|array $path, mixed $value, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $segments = $this->segments($path, $maxDepth);
        $context = new CreateContext($this->schema, new CreateOptions(maxDepth: $maxDepth), $segments === [] ? null : $this->value, count($segments));

        if ($segments === []) {
            $value = $context->replace($this->value, $value);
            $context->finish([$value]);
            $this->value = $value;

            return $this;
        }

        $dotPath = is_string($path);
        $parent = $this->value;
        $last = count($segments) - 1;

        foreach ($segments as $position => $segment) {
            $remainingDepth = $maxDepth - $position - 1;

            if ($parent instanceof Mapping) {
                $key = (new CreateContext($parent->schema, new CreateOptions(aliasDuplicateObjects: false, maxDepth: $remainingDepth)))->create($segment);
                $pair = $parent->getPair($key, $remainingDepth);
                $key = $pair->key ?? $key;
                $previous = $pair?->value;
            } elseif ($parent instanceof Sequence) {
                $key = $this->sequenceIndex($segment, $dotPath);
                $index = $key < 0 ? count($parent) + $key : $key;

                if ($index < 0 || $index > count($parent)) {
                    throw new OutOfBoundsException('The sequence index is outside its entries.');
                }

                $previous = $parent->get($key);
            } else {
                throw new InvalidArgumentException('A YAML path cannot traverse a scalar or alias.');
            }

            if ($previous !== null && $position < $last) {
                $parent = $previous;

                continue;
            }

            $branch = $context->replace($position === $last ? $previous : null, $value);

            for ($missing = $last; $missing > $position; --$missing) {
                $segment = $segments[$missing];

                if (is_int($segment) || ($dotPath && (string) (int) $segment === $segment)) {
                    $container = new Sequence($this->schema);
                    $container->set((int) $segment, $branch);
                } else {
                    $container = new Mapping($this->schema);
                    $container->set($segment, $branch, $maxDepth - $missing - 1);
                }

                $branch = $container;
            }

            if ($parent instanceof Mapping) {
                $context->finish([$key, $branch], $pair);
                $parent->set($key, $branch, $remainingDepth);
            } else {
                $context->finish([$branch], $parent, $index);
                $parent->set($key, $branch);
            }

            break;
        }

        return $this;
    }

    /**
     * Remove a path while keeping sequence indexes dense.
     *
     * @param list<int|string>|string $path
     */
    public function forget(string|array $path, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $segments = $this->segments($path, $maxDepth);

        if ($segments === []) {
            $this->value = $this->createNode(null, new CreateOptions(maxDepth: $maxDepth));

            return $this;
        }

        $key = array_pop($segments);
        $parent = $this->nodeAt($segments, is_string($path), $maxDepth);

        if ($parent instanceof Mapping) {
            $parent->forget($key, $maxDepth - count($segments) - 1);
        } elseif ($parent instanceof Sequence) {
            $parent->forget($this->sequenceIndex($key, is_string($path)));
        } elseif ($parent !== null) {
            throw new InvalidArgumentException('A YAML path cannot traverse a scalar or alias.');
        }

        return $this;
    }

    /**
     * Visit and edit nodes in depth-first order without following aliases.
     *
     * Returning the current node continues normally. Different replacements are
     * revisited, so callbacks must eventually stop replacing the same occurrence.
     *
     * @param Closure(null|int|string, Node|Pair, list<Document|Node|Pair>): (null|int|Node|Pair|VisitAction)|Visitor $visitor
     */
    public function visit(Closure|Visitor $visitor, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        (new VisitContext($this, $visitor, $maxDepth))->visit();

        return $this;
    }

    /**
     * Convert the document to native values without silently losing key or tag meaning.
     */
    public function toNative(?ConversionOptions $options = null): mixed
    {
        return (new ConversionContext($this, $options ?? new ConversionOptions))->convert();
    }

    /**
     * Emit the document's representation and presentation without native conversion.
     */
    public function toYaml(?DumpOptions $options = null): string
    {
        return (new Stringifier($this, $options ?? new DumpOptions))->stringify();
    }

    /**
     * Record a diagnostic with source positions without retaining its parse context.
     */
    public function addDiagnostic(Diagnostic $diagnostic): void
    {
        if ($this->source !== null && $this->lineCounter !== null) {
            $diagnostic = $diagnostic->withSource($this->source, $this->lineCounter);
        }

        if ($diagnostic->severity === Severity::Error) {
            $this->errors[] = $diagnostic;
        } else {
            $this->warnings[] = $diagnostic;
        }
    }

    /**
     * Refuse an invalid document while leaving all diagnostics available for inspection.
     */
    public function throwIfInvalid(): static
    {
        if ($this->errors !== []) {
            throw new ParseException($this->errors[0]);
        }

        return $this;
    }

    /**
     * Resolve an original UTF-8 byte offset to line and editor columns.
     */
    public function positionAt(int $offset): Position
    {
        if ($this->source === null || $this->lineCounter === null) {
            throw new LogicException('This document has no parsed source positions.');
        }

        return $this->lineCounter->positionAt($this->source, $offset);
    }

    /**
     * Copy owned nodes and directives while sharing immutable source and diagnostics.
     */
    public function copy(int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $copy = clone $this;
        $copy->value = $this->value->copy($maxDepth);
        $copy->directives = $this->directives->copy();

        return $copy;
    }

    /**
     * Normalize paths and bound traversal before creating any missing containers.
     *
     * @param list<int|string>|string $path
     * @return list<int|string>
     */
    private function segments(string|array $path, int $maxDepth): array
    {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum path depth must be at least one.');
        }

        $segments = is_string($path) ? explode('.', $path) : array_values($path);

        if (count($segments) >= $maxDepth) {
            throw new DepthLimitException('The maximum YAML path depth was exceeded.');
        }

        foreach ($segments as $segment) {
            if (! is_string($segment) && ! is_int($segment)) {
                throw new InvalidArgumentException('YAML path segments must be strings or integers.');
            }
        }

        return $segments;
    }

    /**
     * Traverse existing nodes without following aliases or coercing mapping keys.
     *
     * @param list<int|string> $segments
     */
    private function nodeAt(array $segments, bool $dotPath, int $maxDepth): ?Node
    {
        $node = $this->value;

        foreach ($segments as $position => $segment) {
            if ($node instanceof Mapping) {
                $node = $node->get($segment, $maxDepth - $position - 1);
            } elseif ($node instanceof Sequence) {
                $node = $node->get($this->sequenceIndex($segment, $dotPath));
            } else {
                throw new InvalidArgumentException('A YAML path cannot traverse a scalar or alias.');
            }

            if ($node === null) {
                return null;
            }
        }

        return $node;
    }

    /**
     * Interpret only canonical decimal dot segments as sequence indexes.
     */
    private function sequenceIndex(string|int $segment, bool $dotPath): int
    {
        if (is_int($segment)) {
            return $segment;
        }

        if ($dotPath && (string) (int) $segment === $segment) {
            return (int) $segment;
        }

        throw new InvalidArgumentException('A YAML sequence path requires an integer index.');
    }

    /**
     * Restrict native cloning to the explicit deep-copy path.
     */
    private function __clone(): void
    {
    }
}
