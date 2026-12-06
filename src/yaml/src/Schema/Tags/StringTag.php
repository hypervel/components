<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Parsing\ParseContext;

use function is_string;

class StringTag extends ScalarTag
{
    /**
     * Return the standard string tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:str';
    }

    /**
     * Identify native strings without selecting a domain-specific tag.
     */
    public function identifies(mixed $value): bool
    {
        return is_string($value);
    }

    /**
     * Reject programmatic values that are not strings.
     */
    public function validate(mixed $value): void
    {
        if (! is_string($value)) {
            $this->rejectValue($value);
        }
    }

    /**
     * Preserve decoded string content without coercion.
     */
    public function resolve(string $value, ParseContext $context): string
    {
        return $value;
    }
}
