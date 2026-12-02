<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

class UnknownScalarTag extends StringTag
{
    /**
     * Retain an unresolved tag without discarding its decoded scalar content.
     */
    public function __construct(private readonly string $tagName)
    {
    }

    /**
     * Return the unknown tag's actual identity for document editing and emission.
     */
    public function name(): string
    {
        return $this->tagName;
    }

    /**
     * Require explicit selection rather than assigning unknown meaning to strings.
     */
    public function identifies(mixed $value): bool
    {
        return false;
    }
}
