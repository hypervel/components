<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Serialization\StringifyContext;

use function sprintf;

class NullTag extends ScalarTag
{
    protected const string PATTERN = '/\A(?:~|null|Null|NULL)?\z/';

    /**
     * Return the standard null tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:null';
    }

    /**
     * Allow untagged null spellings in keys and values.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return true;
    }

    /**
     * Match the null spellings supported by this schema.
     */
    public function matches(string $value): bool
    {
        return $this->matchesPattern(static::PATTERN, $value);
    }

    /**
     * Identify native null values.
     */
    public function identifies(mixed $value): bool
    {
        return $value === null;
    }

    /**
     * Reject programmatic values that are not null.
     */
    public function validate(mixed $value): void
    {
        if ($value !== null) {
            $this->rejectValue($value);
        }
    }

    /**
     * Resolve null without treating arbitrary explicit-tag input as null.
     */
    public function resolve(string $value, ParseContext $context): ?string
    {
        if (! $this->matches($value)) {
            $context->error('The value is not a valid YAML null.');

            return $value;
        }

        return null;
    }

    /**
     * Emit a configured null spelling accepted by this tag.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        $text = $context->options->nullString;

        if (! $this->matches($text)) {
            throw new DumpException(sprintf('Null spelling "%s" is not supported by this tag.', $text));
        }

        return $text;
    }
}
