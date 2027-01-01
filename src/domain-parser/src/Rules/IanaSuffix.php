<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Rules;

use Hypervel\DomainParser\DomainParser;
use Stringable;

final readonly class IanaSuffix extends DomainRule
{
    /**
     * Determine whether the domain passes the rule.
     */
    protected function passes(
        DomainParser $parser,
        Stringable|string $value,
    ): bool {
        return $parser->hasIanaSuffix($value);
    }

    /**
     * Get the validation error message.
     */
    protected function message(): string
    {
        return 'The :attribute must have an IANA top-level domain.';
    }
}
