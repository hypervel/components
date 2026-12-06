<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;

use function is_string;

class Scalar extends Node
{
    public private(set) ?string $source = null;

    public ?string $anchor = null;

    public ?ScalarStyle $style = null;

    public ?int $minFractionDigits = null;

    /**
     * Construct a low-level scalar from an already selected definition and payload.
     */
    public function __construct(
        public private(set) mixed $value,
        public private(set) ScalarTag $definition,
        public readonly Schema $schema,
        public private(set) ?string $tag = null,
    ) {
    }

    /**
     * Finalize a resolver result without repeating validation or replacing custom nodes.
     *
     * @internal
     */
    public static function fromResolved(
        mixed $value,
        ScalarTag $definition,
        Schema $schema,
        string $source,
        ?string $tag = null,
    ): self {
        $node = $value instanceof self ? $value : new self($value, $definition, $schema);
        $node->source = $source;
        $node->tag = $tag;

        return $node;
    }

    /**
     * Finalize a newly created scalar with its explicit tag and replacement metadata.
     *
     * @internal
     */
    public static function fromCreated(self $node, ?string $tag = null, ?self $previous = null): self
    {
        if ($previous !== null) {
            $node->comment = $previous->comment;
            $node->commentBefore = $previous->commentBefore;
            $node->spaceBefore = $previous->spaceBefore;
            $node->anchor = $previous->anchor;
            $node->range = $previous->range;
            $node->sourceToken = $previous->sourceToken;

            if (is_string($previous->value) && is_string($node->value)) {
                $node->style = $previous->style;
            }

            if ($previous->definition->name() === $node->definition->name()) {
                $tag ??= $previous->tag;

                if ($previous->definition->format() !== null && $previous->definition->identifies($node->value)) {
                    $node->definition = $previous->definition;
                }
            }
        }

        $node->tag = $tag;

        return $node;
    }

    /**
     * Replace the payload while retaining its tag and compatible presentation.
     */
    public function withValue(mixed $value): static
    {
        $definition = $this->definition;

        if ($definition->format() !== null && ! $definition->identifies($value)) {
            $definition = $this->schema->scalar($definition->name());
        }

        $definition->validate($value);
        $copy = $this->shallowCopy();
        $copy->value = $value;
        $copy->definition = $definition;
        $copy->source = null;
        $copy->minFractionDigits = null;

        return $copy;
    }

    /**
     * Select a tag for the current payload without converting its value.
     */
    public function withTag(string $tag, ?string $format = null): static
    {
        $definition = $this->schema->scalar($tag, $format);
        $definition->validate($this->value);
        $copy = $this->shallowCopy();
        $copy->definition = $definition;
        $copy->tag = $tag === '!' ? '!' : $definition->name();
        $copy->source = null;
        $copy->minFractionDigits = null;

        return $copy;
    }
}
