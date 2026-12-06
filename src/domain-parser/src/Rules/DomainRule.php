<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Rules;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\DomainParser\DomainParser;
use Stringable;

use function is_string;

abstract class DomainRule implements ValidationRule
{
    public function __construct(
        protected ?DomainParser $parser = null,
    ) {
    }

    /**
     * Run the validation rule.
     */
    final public function validate(
        string $attribute,
        mixed $value,
        Closure $fail,
    ): void {
        if (
            (! is_string($value) && ! $value instanceof Stringable)
            || ! $this->passes($this->parser(), $value)
        ) {
            $fail($this->message());
        }
    }

    /**
     * Determine whether the domain passes the rule.
     */
    abstract protected function passes(
        DomainParser $parser,
        Stringable|string $value,
    ): bool;

    /**
     * Get the validation error message.
     */
    abstract protected function message(): string;

    /**
     * Resolve the domain parser.
     */
    protected function parser(): DomainParser
    {
        return $this->parser ??= Container::getInstance()
            ->make(DomainParser::class);
    }
}
