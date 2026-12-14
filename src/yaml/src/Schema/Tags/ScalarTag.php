<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use DateTimeImmutable;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema\TimestampParser;
use Hypervel\Yaml\Serialization\StringifyContext;
use InvalidArgumentException;
use RuntimeException;

use function get_debug_type;
use function is_bool;
use function is_float;
use function is_int;
use function is_nan;
use function is_string;
use function preg_last_error_msg;
use function preg_match;
use function sprintf;

abstract class ScalarTag
{
    /**
     * Return the decoded tag name used for resolution and equality.
     */
    abstract public function name(): string;

    /**
     * Resolve decoded scalar text and report invalid input through its context.
     */
    abstract public function resolve(string $value, ParseContext $context): mixed;

    /**
     * Determine whether an untagged scalar may select this definition.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return false;
    }

    /**
     * Determine whether the scalar's spelling matches this definition.
     */
    public function matches(string $value): bool
    {
        return false;
    }

    /**
     * Match scalar grammar without treating an engine failure as a different type.
     */
    protected function matchesPattern(string $pattern, string $value): bool
    {
        $matched = preg_match($pattern, $value);

        if ($matched === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        return $matched === 1;
    }

    /**
     * Identify native values for automatic tag and presentation selection.
     */
    public function identifies(mixed $value): bool
    {
        return false;
    }

    /**
     * Validate programmatic values without inferring a tag or transforming them.
     */
    public function validate(mixed $value): void
    {
    }

    /**
     * Create a validated scalar without repeating native type inference.
     */
    public function create(mixed $value, CreateContext $context): Scalar
    {
        $this->validate($value);

        return new Scalar($value, $this, $context->schema);
    }

    /**
     * Format string payloads, allowing custom types to supply their own serializer.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        if (! is_string($node->value)) {
            throw new DumpException(sprintf('Tag "%s" must define stringify() to emit %s values.', $this->name(), get_debug_type($node->value)));
        }

        return $context->string($node->value, $node->style, $node->comment);
    }

    /**
     * Return the presentation variant within this tag, if any.
     */
    public function format(): ?string
    {
        return null;
    }

    /**
     * Return canonical key text, allowing custom tags to define their value semantics.
     */
    public function canonicalKey(mixed $value): string
    {
        return match (true) {
            $value === null => 'n:',
            is_bool($value) => $value ? 'b:1' : 'b:0',
            is_int($value), $value instanceof BigInteger => 'i:' . $value,
            is_string($value) => 's:' . $value,
            is_float($value) => 'f:' . match (true) {
                is_nan($value) => 'nan',
                $value === 0.0 => '0',
                default => sprintf('%.17H', $value),
            },
            $value instanceof DateTimeImmutable => 't:' . TimestampParser::canonicalKey($value),
            default => throw new InvalidArgumentException(sprintf(
                'Tag "%s" must define canonicalKey() to use %s values as mapping keys.',
                $this->name(),
                get_debug_type($value),
            )),
        };
    }

    /**
     * Reject an incompatible programmatic payload without coercing it.
     */
    protected function rejectValue(mixed $value): never
    {
        throw new InvalidArgumentException(sprintf(
            'Tag "%s" does not accept %s values.',
            $this->name(),
            get_debug_type($value),
        ));
    }
}
