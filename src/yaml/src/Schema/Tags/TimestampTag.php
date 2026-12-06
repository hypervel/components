<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use DateTimeImmutable;
use DateTimeInterface;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema\TimestampParser;
use Hypervel\Yaml\Serialization\StringifyContext;
use InvalidArgumentException;

use function is_string;

class TimestampTag extends ScalarTag
{
    /**
     * Return the standard timestamp tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:timestamp';
    }

    /**
     * Allow implicit timestamps when this definition is part of the schema's tag list.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return true;
    }

    /**
     * Match timestamp grammar before resolving calendar and offset fields.
     */
    public function matches(string $value): bool
    {
        return TimestampParser::matches($value);
    }

    /**
     * Identify native dates without reinterpreting ordinary timestamp-looking strings.
     */
    public function identifies(mixed $value): bool
    {
        return $value instanceof DateTimeInterface;
    }

    /**
     * Snapshot mutable native dates before storing the timestamp payload.
     */
    public function create(mixed $value, CreateContext $context): Scalar
    {
        if ($value instanceof DateTimeInterface && ! $value instanceof DateTimeImmutable) {
            $value = DateTimeImmutable::createFromInterface($value);
        }

        return parent::create($value, $context);
    }

    /**
     * Accept immutable dates or the normalized text used for higher precision.
     */
    public function validate(mixed $value): void
    {
        if ($value instanceof DateTimeImmutable) {
            return;
        }

        if (is_string($value)) {
            try {
                $resolved = TimestampParser::parse($value);
            } catch (InvalidArgumentException) {
                $this->rejectValue($value);
            }

            if (is_string($resolved) && $resolved === $value) {
                return;
            }
        }

        $this->rejectValue($value);
    }

    /**
     * Resolve exact timestamp values and report malformed input through the context.
     */
    public function resolve(string $value, ParseContext $context): DateTimeImmutable|string
    {
        try {
            return TimestampParser::parse($value);
        } catch (InvalidArgumentException $exception) {
            $context->error($exception->getMessage());

            return $value;
        }
    }

    /**
     * Emit exact timestamp text without dropping its supported offset or precision.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        try {
            return TimestampParser::format($node->value);
        } catch (InvalidArgumentException $exception) {
            throw new DumpException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Compare native and higher-precision payloads by the same timestamp identity.
     */
    public function canonicalKey(mixed $value): string
    {
        if (! is_string($value) && ! $value instanceof DateTimeImmutable) {
            $this->rejectValue($value);
        }

        return 't:' . TimestampParser::canonicalKey($value);
    }
}
