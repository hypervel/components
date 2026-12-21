<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\DatabaseManager;
use InvalidArgumentException;
use UnitEnum;

/**
 * @mixin Connection
 */
class ClickHouseManager
{
    /**
     * Create a manager over the framework's existing connection resolver.
     */
    public function __construct(
        protected readonly DatabaseManager $database,
        protected readonly Repository $config,
    ) {
    }

    /**
     * Get a ClickHouse connection from the framework pool.
     */
    public function connection(UnitEnum|string|null $name = null): Connection
    {
        $connection = $this->database->connection(
            $name === null || $name === '' ? $this->config->string('clickhouse.default') : $name,
        );

        if (! $connection instanceof Connection) {
            throw new InvalidArgumentException('The selected database connection does not use the ClickHouse driver.');
        }

        return $connection;
    }

    /**
     * Forward calls to the default ClickHouse connection.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->connection()->{$method}(...$parameters);
    }
}
