<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Sequence;

class UnknownCollectionTag extends CollectionTag
{
    /**
     * Preserve an unresolved tag and the collection kind found in its source.
     *
     * @param class-string<Mapping>|class-string<Sequence> $class
     */
    public function __construct(private readonly string $tagName, private readonly string $class)
    {
    }

    /**
     * Return the decoded unresolved tag name.
     */
    public function name(): string
    {
        return $this->tagName;
    }

    /**
     * Keep the original mapping or sequence representation.
     *
     * @return class-string<Mapping>|class-string<Sequence>
     */
    public function nodeClass(): string
    {
        return $this->class;
    }
}
