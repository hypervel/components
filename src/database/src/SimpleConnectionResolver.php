<?php

declare(strict_types=1);

namespace Hypervel\Database;

use InvalidArgumentException;
use UnitEnum;

use function Hypervel\Support\enum_value;

/**
 * A simple, non-pooled connection resolver for testing and Capsule environments.
 *
 * Unlike ConnectionResolver which uses connection pooling for Swoole coroutines,
 * this resolver manages connections directly in memory without pooling. It's
 * intended for:
 * - Unit/integration tests using in-memory SQLite
 * - Capsule standalone database usage
 * - Environments where connection pooling is not needed
 *
 * For production Swoole applications, use ConnectionResolver instead.
 */
class SimpleConnectionResolver implements ConnectionResolverInterface
{
    /**
     * The default connection name.
     */
    protected ?string $default = 'default';

    public function __construct(
        protected DatabaseManager $manager
    ) {
    }

    /**
     * Get a database connection instance.
     *
     * Delegates to DatabaseManager::resolveConnectionDirectly() which manages
     * connections in a simple array without pooling.
     */
    public function connection(UnitEnum|string|null $name = null): Connection
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection() ?? throw new InvalidArgumentException('No default database connection is configured.')
            : $name;

        return $this->manager->resolveConnectionDirectly($name);
    }

    /**
     * Get the default connection name.
     */
    public function getDefaultConnection(): ?string
    {
        return $this->default;
    }

    /**
     * Set the default connection name.
     */
    public function setDefaultConnection(UnitEnum|string|null $name): void
    {
        $this->default = $name instanceof UnitEnum ? (string) enum_value($name) : $name;
    }
}
