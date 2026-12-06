<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Nodes\Mapping;
use stdClass;

use function array_is_list;
use function is_array;

class MappingTag extends CollectionTag
{
    /**
     * Return the standard mapping tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:map';
    }

    /**
     * Represent ordinary mappings as ordered pairs with typed keys.
     *
     * @return class-string<Mapping>
     */
    public function nodeClass(): string
    {
        return Mapping::class;
    }

    /**
     * Identify native records without reflecting arbitrary application objects.
     */
    public function identifies(mixed $value): bool
    {
        return $value instanceof stdClass || (is_array($value) && ! array_is_list($value));
    }
}
