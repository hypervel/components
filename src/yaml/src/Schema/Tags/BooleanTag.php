<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Serialization\StringifyContext;

use function in_array;
use function is_bool;
use function sprintf;
use function strtolower;

class BooleanTag extends ScalarTag
{
    protected const string PATTERN = '/\A(?:true|True|TRUE|false|False|FALSE)\z/';

    /**
     * Return the standard boolean tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:bool';
    }

    /**
     * Allow untagged booleans in keys and values.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return true;
    }

    /**
     * Match the boolean spellings supported by this schema.
     */
    public function matches(string $value): bool
    {
        return $this->matchesPattern(static::PATTERN, $value);
    }

    /**
     * Identify native booleans without treating integers as booleans.
     */
    public function identifies(mixed $value): bool
    {
        return is_bool($value);
    }

    /**
     * Reject programmatic values that are not booleans.
     */
    public function validate(mixed $value): void
    {
        if (! is_bool($value)) {
            $this->rejectValue($value);
        }
    }

    /**
     * Resolve a matched boolean without case-insensitive grammar expansion.
     */
    public function resolve(string $value, ParseContext $context): bool|string
    {
        if (! $this->matches($value)) {
            $context->error('The value is not a valid YAML boolean.');

            return $value;
        }

        return in_array(strtolower($value), ['true', 'y', 'yes', 'on'], true);
    }

    /**
     * Emit a configured spelling only when it retains the boolean's meaning.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        $text = $node->value ? $context->options->trueString : $context->options->falseString;

        if (! $this->matches($text) || in_array(strtolower($text), ['true', 'y', 'yes', 'on'], true) !== $node->value) {
            throw new DumpException(sprintf('Boolean spelling "%s" does not represent %s under this tag.', $text, $node->value ? 'true' : 'false'));
        }

        return $text;
    }
}
