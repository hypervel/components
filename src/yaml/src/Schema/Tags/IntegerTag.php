<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema\IntegerParser;
use Hypervel\Yaml\Serialization\StringifyContext;
use InvalidArgumentException;

use function is_int;
use function ltrim;
use function str_replace;
use function substr;

class IntegerTag extends ScalarTag
{
    /** @var array<string, array{10|16|2|60|8, int, string}> */
    protected const array FORMATS = [
        '' => [10, 0, '/\A[-+]?[0-9]+\z/'],
        'HEX' => [16, 2, '/\A0x[0-9a-fA-F]+\z/'],
        'OCT' => [8, 2, '/\A0o[0-7]+\z/'],
    ];

    protected const bool SIGNED_RADIX = false;

    /**
     * Select an integer presentation supported by this schema.
     */
    public function __construct(protected readonly ?string $numberFormat = null)
    {
        if ($numberFormat === '' || ! isset(static::FORMATS[$numberFormat ?? ''])) {
            throw new InvalidArgumentException('The integer format is not supported by this schema.');
        }
    }

    /**
     * Return the standard integer tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:int';
    }

    /**
     * Allow untagged integers in keys and values.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return true;
    }

    /**
     * Match the selected schema's integer grammar before conversion.
     */
    public function matches(string $value): bool
    {
        return $this->matchesPattern(static::FORMATS[$this->numberFormat ?? ''][2], $value);
    }

    /**
     * Identify exact integers whose values suit this presentation.
     */
    public function identifies(mixed $value): bool
    {
        if (! is_int($value) && ! $value instanceof BigInteger) {
            return false;
        }

        return $this->numberFormat === null || static::SIGNED_RADIX
            || (is_int($value) ? $value >= 0 : $value->toString()[0] !== '-');
    }

    /**
     * Validate integer semantics independently of presentation restrictions.
     */
    public function validate(mixed $value): void
    {
        if (! is_int($value) && ! $value instanceof BigInteger) {
            $this->rejectValue($value);
        }
    }

    /**
     * Return the selected radix or sexagesimal presentation.
     */
    public function format(): ?string
    {
        return $this->numberFormat;
    }

    /**
     * Emit exact integer digits using a presentation compatible with the payload.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        $format = $this->identifies($node->value) ? $this->numberFormat : null;
        [$base] = static::FORMATS[$format ?? ''];
        $digits = IntegerParser::format($node->value, $base);
        $prefix = match ($format) {
            'BIN' => '0b',
            'OCT' => static::SIGNED_RADIX ? '0' : '0o',
            'HEX' => '0x',
            default => '',
        };

        return $prefix === '' || ($prefix === '0' && $digits === '0') ? $digits
            : ($digits[0] === '-' ? '-' . $prefix . substr($digits, 1) : $prefix . $digits);
    }

    /**
     * Resolve integer digits exactly after validating the complete spelling.
     */
    public function resolve(string $value, ParseContext $context): int|BigInteger|string
    {
        if (! $this->matches($value)) {
            $context->error('The value is not a valid YAML integer.');

            return $value;
        }

        [$base, $prefixLength] = static::FORMATS[$this->numberFormat ?? ''];
        $value = str_replace('_', '', $value);

        if ($base === 60) {
            return IntegerParser::parseSexagesimal($value);
        }

        if ($prefixLength !== 0) {
            $value = ($value[0] === '-' ? '-' : '') . substr(ltrim($value, '+-'), $prefixLength);
        }

        return IntegerParser::parse($value, $base);
    }
}
