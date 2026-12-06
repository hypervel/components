<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Nodes\Sequence;
use Traversable;

use function array_is_list;
use function is_array;

class SequenceTag extends CollectionTag
{
    /**
     * Return the standard sequence tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:seq';
    }

    /**
     * Represent sequences as densely indexed value nodes.
     *
     * @return class-string<Sequence>
     */
    public function nodeClass(): string
    {
        return Sequence::class;
    }

    /**
     * Identify lists and iterators without consuming their values.
     */
    public function identifies(mixed $value): bool
    {
        return (is_array($value) && array_is_list($value)) || $value instanceof Traversable;
    }
}
