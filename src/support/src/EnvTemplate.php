<?php

declare(strict_types=1);

namespace Hypervel\Support;

/**
 * Expand ${NAME} references when Dotenv loads the written value.
 */
readonly class EnvTemplate
{
    public function __construct(public string $text)
    {
    }
}
