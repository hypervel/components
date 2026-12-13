<?php

declare(strict_types=1);

namespace Hypervel\Testing\Console;

use Override;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * ArgvInput that skips unknown PHPUnit options instead of stopping parsing at the first one.
 */
class TolerantArgvInput extends ArgvInput
{
    /**
     * Parse a single token, skipping unrecognized options and extra arguments.
     */
    #[Override]
    protected function parseToken(string $token, bool $parseOptions): bool
    {
        try {
            return parent::parseToken($token, $parseOptions);
        } catch (RuntimeException) {
            return $parseOptions;
        }
    }
}
