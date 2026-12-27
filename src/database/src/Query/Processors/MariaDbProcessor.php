<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Processors;

use Override;

use function preg_match;
use function str_starts_with;
use function strtr;

class MariaDbProcessor extends MySqlProcessor
{
    #[Override]
    protected function columnDefaults(?string $default, string $type, string $extra): array
    {
        // MariaDB quotes the string 'NULL' and reports bare NULL for a nullable column without a default.
        if ($default === 'NULL') {
            $default = null;
        }

        return ['default' => $default, 'default_literal' => $this->literalDefault($default)];
    }

    /**
     * Get the text of a column default written as a plain number or a quoted string.
     *
     * MariaDB quotes a string and doubles a quote and a backslash inside it. A default with any
     * other backslash sequence is left as an expression.
     */
    #[Override]
    protected function literalDefault(?string $default): ?string
    {
        if ($default === null || ! str_starts_with($default, "'")) {
            return parent::literalDefault($default);
        }

        return preg_match("/^'((?:[^'\\\\]|''|\\\\\\\\)*)'$/D", $default, $matches) === 1
            ? strtr($matches[1], ["''" => "'", '\\\\' => '\\'])
            : null;
    }
}
