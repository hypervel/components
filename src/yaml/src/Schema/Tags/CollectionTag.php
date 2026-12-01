<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Closure;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Serialization\StringifyContext;

abstract class CollectionTag
{
    /**
     * Return the decoded tag name used for resolution and equality.
     */
    abstract public function name(): string;

    /**
     * Return the mapping or sequence class that represents this tag.
     *
     * @return class-string<Mapping>|class-string<Sequence>
     */
    abstract public function nodeClass(): string;

    /**
     * Create an empty representation before composing its children.
     */
    public function newNode(Schema $schema): Mapping|Sequence
    {
        $class = $this->nodeClass();

        return new $class($schema, [], $this);
    }

    /**
     * Identify native values for automatic collection tag selection.
     */
    public function identifies(mixed $value): bool
    {
        return false;
    }

    /**
     * Create the collection using this operation's callbacks and identity tracking.
     */
    public function create(mixed $value, CreateContext $context): Collection
    {
        return $context->collection($this, $value);
    }

    /**
     * Resolve a composed collection without discarding its representation nodes.
     */
    public function resolve(Collection $node, ParseContext $context): Collection
    {
        return $node;
    }

    /**
     * Emit representation contents using the document's shared formatting context.
     */
    public function stringify(Collection $node, StringifyContext $context): string
    {
        return $context->collection($node);
    }

    /**
     * Validate tag-specific shape after resolution and again after document edits.
     *
     * @param Closure(Node, string, string): void $onError
     */
    public function validate(Collection $node, Closure $onError, KeyComparator $keys): void
    {
    }
}
