<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

use InvalidArgumentException;
use PDO;
use SensitiveParameter;

use function implode;

class MariaDbConnector extends MySqlConnector
{
    /**
     * Get the sql_mode value.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    protected function getSqlMode(PDO $connection, #[SensitiveParameter] array $config): ?string
    {
        if (isset($config['modes'])) {
            return implode(',', $config['modes']);
        }

        if (! isset($config['strict'])) {
            throw new InvalidArgumentException('MariaDB connections must configure [strict] or [modes] so SQL literals can be escaped correctly.');
        }

        if (! $config['strict']) {
            return 'NO_ENGINE_SUBSTITUTION';
        }

        return 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
    }
}
