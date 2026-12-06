<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Serialization\StringifyContext;

class MergeTag extends StringTag
{
    /**
     * Return the standard merge tag name independently of its source spelling.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:merge';
    }

    /**
     * Limit implicit merge recognition to mapping keys.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return $atKey;
    }

    /**
     * Recognize the untagged merge-key spelling.
     */
    public function matches(string $value): bool
    {
        return $value === '<<';
    }

    /**
     * Keep ordinary PHP strings separate from explicit merge construction.
     */
    public function identifies(mixed $value): bool
    {
        return false;
    }

    /**
     * Require the canonical payload when constructing or replacing a merge key.
     */
    public function validate(mixed $value): void
    {
        if ($value !== '<<') {
            $this->rejectValue($value);
        }
    }

    /**
     * Resolve an explicitly selected merge tag without a second spelling test.
     */
    public function resolve(string $value, ParseContext $context): string
    {
        return '<<';
    }

    /**
     * Emit the semantic merge key without applying string-ambiguity quoting.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        return '<<';
    }
}
