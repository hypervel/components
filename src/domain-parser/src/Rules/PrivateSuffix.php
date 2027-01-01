<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Rules;

use Hypervel\DomainParser\DomainParser;
use Stringable;

final readonly class PrivateSuffix extends DomainRule
{
    /**
     * Determine whether the domain passes the rule.
     */
    protected function passes(
        DomainParser $parser,
        Stringable|string $value,
    ): bool {
        return $parser->hasPrivateSuffix($value);
    }

    /**
     * Get the validation error message.
     */
    protected function message(): string
    {
        return 'The :attribute must have a private suffix listed in the Public Suffix List.';
    }
}
