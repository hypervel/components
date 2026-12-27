<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Processors;

use Override;

use function str_contains;

class MariaDbProcessor extends MySqlProcessor
{
    #[Override]
    protected function columnDefaults(?string $default, string $typeName, string $extra): array
    {
        // MariaDB quotes the string 'NULL' and reports bare NULL for a nullable column without a default.
        if ($default === 'NULL') {
            $default = null;
        }

        return [
            'default' => $default,
            'default_literal' => $default !== null && ! str_contains($default, '?')
                ? $this->literalDefault($default, $typeName)
                : null,
        ];
    }
}
