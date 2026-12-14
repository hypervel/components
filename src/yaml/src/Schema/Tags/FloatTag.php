<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema\FloatParser;
use Hypervel\Yaml\Serialization\FloatFormatter;
use Hypervel\Yaml\Serialization\StringifyContext;
use InvalidArgumentException;
use OverflowException;

use function in_array;
use function is_finite;
use function is_float;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strpos;
use function strtolower;

class FloatTag extends ScalarTag
{
    /** @var array<string, string> */
    protected const array FORMATS = [
        '' => '/\A[-+]?(?:\.[0-9]+|[0-9]+\.[0-9]*)\z/',
        'EXP' => '/\A[-+]?(?:\.[0-9]+|[0-9]+(?:\.[0-9]*)?)[eE][-+]?[0-9]+\z/',
    ];

    protected const string DECIMAL_INTEGER = '/\A[-+]?[0-9]+\z/';

    protected const bool ALLOW_NONFINITE = true;

    protected const array NONFINITE = [
        '.nan', '.NaN', '.NAN', '.inf', '.Inf', '.INF',
        '+.inf', '+.Inf', '+.INF', '-.inf', '-.Inf', '-.INF',
    ];

    /**
     * Select a float presentation supported by this schema.
     */
    public function __construct(protected readonly ?string $numberFormat = null)
    {
        if ($numberFormat === '' || ! isset(static::FORMATS[$numberFormat ?? ''])) {
            throw new InvalidArgumentException('The float format is not supported by this schema.');
        }
    }

    /**
     * Return the standard float tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:float';
    }

    /**
     * Allow untagged floats in keys and values.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return true;
    }

    /**
     * Match the selected float grammar without using permissive native conversion.
     */
    public function matches(string $value): bool
    {
        if ($this->numberFormat === null && static::ALLOW_NONFINITE && in_array($value, self::NONFINITE, true)) {
            return true;
        }

        return $this->matchesPattern(static::FORMATS[$this->numberFormat ?? ''], $value);
    }

    /**
     * Identify native floats whose values suit the schema and presentation.
     */
    public function identifies(mixed $value): bool
    {
        return is_float($value) && ((static::ALLOW_NONFINITE && $this->numberFormat === null) || is_finite($value));
    }

    /**
     * Validate float payloads without coercing integers or strings.
     */
    public function validate(mixed $value): void
    {
        if (! is_float($value) || (! static::ALLOW_NONFINITE && ! is_finite($value))) {
            $this->rejectValue($value);
        }
    }

    /**
     * Return the selected scientific or sexagesimal presentation.
     */
    public function format(): ?string
    {
        return $this->numberFormat;
    }

    /**
     * Emit the float without ambient precision settings or integer coercion.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        return FloatFormatter::format($node->value, $this->numberFormat, $node->minFractionDigits ?? 0);
    }

    /**
     * Resolve a float and retain meaningful decimal padding on its final node.
     */
    public function resolve(string $value, ParseContext $context): Scalar|string
    {
        if (! $this->matches($value)
            && ! ($this->numberFormat === null && $this->matchesPattern(static::DECIMAL_INTEGER, $value))) {
            $context->error('The value is not a valid YAML float.');

            return $value;
        }

        $numberText = str_replace('_', '', $value);

        try {
            $number = match (strtolower($numberText)) {
                '.nan' => NAN,
                '.inf', '+.inf' => INF,
                '-.inf' => -INF,
                default => $this->numberFormat === 'TIME'
                    ? FloatParser::parseSexagesimal($numberText)
                    : FloatParser::parse($numberText),
            };
        } catch (OverflowException $exception) {
            $context->error($exception->getMessage());

            return $value;
        }

        $node = new Scalar($number, $this, $context->schema);

        if ($this->numberFormat === null && str_ends_with($numberText, '0')
            && ! str_contains(strtolower($numberText), 'e') && ($dot = strpos($numberText, '.')) !== false) {
            $node->minFractionDigits = strlen($numberText) - $dot - 1;
        }

        return $node;
    }
}
