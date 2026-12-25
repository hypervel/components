<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

use PDO;
use SensitiveParameter;

interface ConnectorInterface
{
    /**
     * Establish a database connection.
     *
     * @param array<string, mixed> $config
     */
    public function connect(#[SensitiveParameter] array $config): PDO;
}
