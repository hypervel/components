<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Rules;

use Hypervel\DomainParser\DomainParser;
use Stringable;

final readonly class Hostname extends DomainRule
{
    /**
     * Determine whether the hostname passes the rule.
     */
    protected function passes(
        DomainParser $parser,
        Stringable|string $value,
    ): bool {
        return $parser->isHostname($value);
    }

    /**
     * Get the validation error message.
     */
    protected function message(): string
    {
        return 'The :attribute must be a valid hostname.';
    }
}
